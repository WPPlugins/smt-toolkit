<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WP-Cron handler: finds abandoned carts and dispatches reminder emails.
 *
 * Timing model:
 *   Cart is abandoned when: now >= last_activity + abandon_minutes
 *   Reminder i is due when: now >= last_activity + abandon_minutes + reminder[i].delay_minutes
 *   Reminder i is skipped if: already present in reminders_sent JSON array
 *
 * Rate limit: max reminder emails per hour, tracked via SMTTOOL_Mailer transient.
 */
class SMTTOOL_Abandon_Cart_Scheduler {

	public static function run(): void {
		$lock = SMTTOOL_Concurrency::acquire( 'abandon-cart-scheduler', 900 );
		if ( ! $lock ) return;
		try { self::run_locked(); } finally { SMTTOOL_Concurrency::release( $lock ); }
	}
	private static function run_locked(): void {

		$settings = SMTTOOL_Data_Provider::get_abandon_cart();

		$reminders       = array_values( $settings['reminders']       ?? [] );
		$abandon_minutes = max( 1, absint( $settings['abandon_minutes'] ?? 30 ) );
		$rate_limit      = max( 1, absint( $settings['rate_limit']      ?? 10 ) );

		global $wpdb;
		$table = $wpdb->prefix . 'smttool_abandoned_carts';

		// Purge records older than 30 days to keep the table lean.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE last_activity < %s",
				gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $reminders ) ) {
			return;
		}

		if ( ! SMTTOOL_Mailer::can_send( 'abandon_cart', $rate_limit ) ) {
			return;
		}

		$cursor = (int) get_option( 'smttool_abandon_scan_cursor', 0 );
		$started = microtime( true );
		$abandon_seconds = $abandon_minutes * MINUTE_IN_SECONDS;
		$cutoff          = gmdate( 'Y-m-d H:i:s', time() - $abandon_seconds );

		// Fetch active logged-in carts abandoned at or before the cutoff.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$carts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE status = 'active'
				   AND user_id > 0
				   AND last_activity <= %s AND id > %d
				 ORDER BY id ASC
				 LIMIT 500",
				$cutoff, $cursor
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( empty( $carts ) ) {
			update_option( 'smttool_abandon_scan_cursor', 0, false );
			return;
		}

		$user_ids = array_unique( array_filter( wp_list_pluck( $carts, 'user_id' ) ) );
		if ( $user_ids ) {
			cache_users( $user_ids );
		}

		$from_name    = sanitize_text_field( $settings['from_name']    ?? get_bloginfo( 'name' ) );
		$from_address = sanitize_email(      $settings['from_address'] ?? get_option( 'admin_email' ) );

		$checkpoint = $cursor;
		foreach ( $carts as $index => $cart ) {

			if ( microtime( true ) - $started > 30 ) {
				break;
			}

			if ($index && $index % 50 === 0) {
				update_option('smttool_abandon_scan_cursor', $cursor, false);
				$checkpoint = $cursor;
			}
			$previous = $cursor;
			$cursor = (int) $cart->id;
			$user = get_userdata( (int) $cart->user_id );
			if ( ! $user ) {
				continue;
			}

			$sent_indices = json_decode( $cart->reminders_sent ?: '[]', true );
			if ( ! is_array( $sent_indices ) ) {
				$sent_indices = [];
			}

			$last_activity_ts = strtotime( $cart->last_activity );

			$reminder_to_send = null;
			$reminder_index   = null;

			foreach ( $reminders as $idx => $reminder ) {
				if ( in_array( $idx, $sent_indices, true ) ) {
					continue;
				}

				$delay_minutes = max( 1, absint( $reminder['delay_minutes'] ?? 60 ) );
				$send_after    = $last_activity_ts + $abandon_seconds + ( $delay_minutes * MINUTE_IN_SECONDS );

				if ( time() >= $send_after ) {
					$reminder_to_send = $reminder;
					$reminder_index   = $idx;
					break;
				}
			}

			if ( null === $reminder_to_send ) {
				continue;
			}

			$subject_tpl = $reminder_to_send['subject'] ?? '';
			$body_tpl    = $reminder_to_send['body']    ?? '';

			if ( ! $subject_tpl || ! $body_tpl ) {
				$sent_indices[] = $reminder_index;
				self::update_reminders_sent( $table, $cart->id, $sent_indices );
				continue;
			}

			if (!SMTTOOL_Mailer::can_send('abandon_cart', $rate_limit)) {
				$cursor = $previous;
				break;
			}

			$cart_items = json_decode( $cart->cart_contents ?: '[]', true );
			$items_html = is_array( $cart_items )
				? SMTTOOL_Abandon_Cart_Tracker::build_cart_items_html( $cart_items )
				: '';

			$restore_url = add_query_arg(
				'smttool_cart_restore',
				$cart->restore_token,
				home_url( '/' )
			);

			$cart_total_label = esc_html__( 'Total:', 'smt-toolkit' );
			$cart_total       = esc_html( $cart->cart_total );

			$extra_map = [
				'{{cart_items}}'   => $items_html,
				'{{cart_total}}'   => '<strong>' . $cart_total_label . '</strong> ' . $cart_total,
				'{{cart_url}}'     => esc_url( wc_get_cart_url() ),
				'{{checkout_url}}' => esc_url( wc_get_checkout_url() ),
				'{{restore_url}}'  => esc_url( $restore_url ),
			];
			$subject_map = array_merge( $extra_map, [
				'{{cart_items}}' => '',
				'{{cart_total}}' => $cart_total_label . ' ' . $cart_total,
			] );

			$subject = SMTTOOL_Mailer::replace_common_placeholders( $user, $subject_tpl, $settings );
			$subject = str_replace( array_keys( $subject_map ), array_values( $subject_map ), $subject );

			$body = SMTTOOL_Mailer::replace_common_placeholders( $user, $body_tpl, $settings );
			$body = str_replace( array_keys( $extra_map ), array_values( $extra_map ), $body );
			$html = SMTTOOL_Mailer::wrap_in_template( $body, $settings );

			// Send to the user's CURRENT address, not the snapshot stored when
			// the cart record was created — the account email may have changed.
			// Claim before SMTP; a crash after acceptance must not send this reminder twice.
			$claimed = array_merge( $sent_indices, [ $reminder_index ] );
			if ( ! self::update_reminders_sent( $table, $cart->id, $claimed ) ) continue;
			$sent = SMTTOOL_Mailer::send_email(
				$user->user_email ?: $cart->user_email,
				$subject,
				$html,
				$from_name,
				$from_address,
				'abandon_cart'
			);

			if ( ! $sent ) self::update_reminders_sent( $table, $cart->id, $sent_indices );
		}
		if ($checkpoint !== $cursor) update_option('smttool_abandon_scan_cursor', $cursor, false);
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function update_reminders_sent( string $table, int $cart_id, array $sent ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->update(
			$table,
			[ 'reminders_sent' => wp_json_encode( array_values( $sent ) ) ],
			[ 'id' => $cart_id ],
			[ '%s' ],
			[ '%d' ]
		);
	}
}
