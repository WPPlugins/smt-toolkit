<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Newsletter_Mailer {

	/**
	 * Check whether a user is subscribed.
	 * Absence of the meta = subscribed (covers all pre-existing users).
	 */
	public static function is_subscribed( int $user_id ): bool {
		$val = get_user_meta( $user_id, 'smttool_newsletter_subscribed', true );
		return $val !== '0';
	}

	/**
	 * Send newsletter to a single user.
	 *
	 * @param  int    $user_id      Target user ID.
	 * @param  string $subject_tpl  Subject template (may contain placeholders).
	 * @param  string $body_tpl     HTML body template (may contain placeholders).
	 * @param  array  $settings     Newsletter settings (logo_url, from_name, from_address, footer).
	 * @return bool                 true on success.
	 */
	public static function send_to_user(
		int $user_id,
		string $subject_tpl,
		string $body_tpl,
		array $settings
	): bool {

		if ( ! self::is_subscribed( $user_id ) ) {
			return false;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		// Build unsubscribe link once - reused for body, subject, and footer.
		$unsub_url  = add_query_arg(
			[
				'smttool_nl_unsub' => self::get_unsub_token( $user->ID ),
				'uid'              => $user->ID,
			],
			home_url( '/' )
		);
		$unsub_link = '<a href="' . esc_url( $unsub_url ) . '" style="color:#888">'
			. esc_html__( 'Unsubscribe', 'smt-toolkit' )
			. '</a>';

		// Replace common + unsubscribe placeholders in subject and body.
		$subject = str_replace(
			'{{unsubscribe}}',
			$unsub_link,
			SMTTOOL_Mailer::replace_common_placeholders( $user, $subject_tpl, $settings )
		);
		$body    = str_replace(
			'{{unsubscribe}}',
			$unsub_link,
			SMTTOOL_Mailer::replace_common_placeholders( $user, $body_tpl, $settings )
		);

		// Also replace {{unsubscribe}} inside the Email Footer setting so it can
		// be placed in the footer area of the template (e.g. "Unsubscribe | Copyright ...").
		$wrap_settings = $settings;
		if ( isset( $wrap_settings['footer'] ) && str_contains( (string) $wrap_settings['footer'], '{{unsubscribe}}' ) ) {
			$wrap_settings['footer'] = str_replace( '{{unsubscribe}}', $unsub_link, $wrap_settings['footer'] );
		}

		$html = SMTTOOL_Mailer::wrap_in_template( $body, $wrap_settings );

		$from_name    = sanitize_text_field( $settings['from_name']    ?? get_bloginfo( 'name' ) );
		$from_address = sanitize_email(      $settings['from_address'] ?? get_option( 'admin_email' ) );

		// Server-side rate limit - safety net on top of JS batch throttling.
		// Reads emails_per_hour from newsletter settings; defaults to 200/hour.
		$nl_settings = SMTTOOL_Data_Provider::get_newsletter();
		$limit       = max( 1, (int) ( $nl_settings['rate_limit'] ?? 200 ) );
		if ( ! SMTTOOL_Mailer::can_send( 'newsletter', $limit ) ) {
			return false;
		}

		return SMTTOOL_Mailer::send_email( $user->user_email, $subject, $html, $from_name, $from_address, 'newsletter' );
	}

	public static function count_recipients_estimate( array $config ): int {
		if ( ( $config['type'] ?? 'role' ) === 'individual' ) {
			$ids = array_unique( array_filter( array_map( 'absint', $config['user_ids'] ?? [] ) ) );
			if ( ! empty( $config['subscribed_only'] ) ) {
				$ids = array_filter( $ids, [ __CLASS__, 'is_subscribed' ] );
			}
			return count( $ids );
		}

		$roles = array_filter( array_map( 'sanitize_key', $config['roles'] ?? [] ) );
		if ( empty( $roles ) ) {
			return 0;
		}

		$args = [
			'role__in'    => $roles,
			'fields'      => 'ID',
			'number'      => 1,
			'count_total' => true,
		];
		if ( ! empty( $config['subscribed_only'] ) ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = self::subscribed_meta_query();
		}

		$query = new WP_User_Query( $args );

		return (int) $query->get_total();
	}

	public static function get_recipients_after( array $config, int $after, int $limit ): array {
		if ( ( $config['type'] ?? 'role' ) === 'individual' ) {
			$ids = array_unique( array_map( 'absint', $config['user_ids'] ?? [] ) );
			sort( $ids, SORT_NUMERIC );
			$batch = [];
			foreach ( $ids as $id ) {
				if ( $id <= $after || ( ! empty( $config['subscribed_only'] ) && ! self::is_subscribed( $id ) ) ) continue;
				$batch[] = $id;
				if ( count( $batch ) >= $limit ) break;
			}
			return $batch;
		}
		$roles = array_filter( array_map( 'sanitize_key', $config['roles'] ?? [] ) );
		if ( ! $roles ) return [];
		$cursor = static function ( $query ) use ( $after ) {
			global $wpdb;
			if ( ! empty( $query->query_vars['smttool_newsletter_cursor'] ) ) $query->query_where .= $wpdb->prepare( " AND {$wpdb->users}.ID > %d", $after );
		};
		add_action( 'pre_user_query', $cursor );
		try {
			$args = [ 'role__in' => $roles, 'fields' => 'ID', 'number' => $limit, 'orderby' => 'ID', 'order' => 'ASC', 'count_total' => false, 'smttool_newsletter_cursor' => true ];
			if ( ! empty( $config['subscribed_only'] ) ) {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Match the subscription filter used by the count before limiting by cursor.
				$args['meta_query'] = self::subscribed_meta_query();
			}
			return array_map( 'absint', get_users( $args ) );
		} finally {
			remove_action( 'pre_user_query', $cursor );
		}
	}

	private static function subscribed_meta_query(): array {
		return [
			'relation' => 'OR',
			[
				'key'     => 'smttool_newsletter_subscribed',
				'compare' => '!=',
				'value'   => '0',
			],
			[
				'key'     => 'smttool_newsletter_subscribed',
				'compare' => 'NOT EXISTS',
			],
		];
	}

	/**
	 * Generates a secure, per-user unsubscribe token.
	 */
	public static function get_unsub_token( int $user_id ): string {
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return '';
		}

		$token = get_user_meta( $user_id, 'smttool_newsletter_unsub_token', true );
		if ( is_string( $token ) && '' !== $token ) {
			return $token;
		}

		$token = wp_generate_password( 32, false, false );
		update_user_meta( $user_id, 'smttool_newsletter_unsub_token', $token );

		return $token;
	}
}
