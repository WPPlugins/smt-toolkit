<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Hooks into WooCommerce to track, update and clear abandoned cart records.
 *
 * Tracking lifecycle:
 *  - Logged-in user: cart updated -> upsert active record
 *  - Cart emptied -> remove active record
 *  - Order created -> mark active record as recovered
 *  - Restore link -> restore cart from stored JSON
 */
class SMTTOOL_Abandon_Cart_Tracker {

	public static function init(): void {

		// Logged-in tracking.
		add_action( 'woocommerce_cart_updated',           [ __CLASS__, 'track_cart' ] );
		add_action( 'woocommerce_cart_emptied',           [ __CLASS__, 'cancel_cart' ] );
		add_action( 'woocommerce_checkout_order_created', [ __CLASS__, 'recover_cart' ] );

		// Cart restore from email link.
		add_action( 'template_redirect', [ __CLASS__, 'handle_restore' ] );
	}

	/* ------------------------------------------------------------------
	 * Logged-in: Track / upsert
	 * ------------------------------------------------------------------ */

	public static function track_cart(): void {

		if ( ! is_user_logged_in() ) {
			return;
		}

		$settings    = SMTTOOL_Data_Provider::get_abandon_cart();
		$track_roles = array_filter( array_map( 'sanitize_key', $settings['track_roles'] ?? [] ) );

		if ( empty( $track_roles ) ) {
			return;
		}

		$user       = wp_get_current_user();
		$user_roles = (array) $user->roles;

		if ( ! array_intersect( $user_roles, $track_roles ) ) {
			return;
		}

		$cart = WC()->cart;
		if ( ! $cart || $cart->is_empty() ) {
			self::cancel_cart();
			return;
		}

		$items = self::serialize_cart( $cart );
		$total = html_entity_decode( wp_strip_all_tags( $cart->get_cart_subtotal() ), ENT_QUOTES | ENT_HTML5 );

		// Write throttle: woocommerce_cart_updated fires on virtually every
		// page view of a logged-in user with a cart, and each call used to be
		// a SELECT + UPDATE. Skip the write when the cart content is unchanged
		// AND last_activity was bumped within the last 5 minutes — the
		// abandonment timer (abandon_minutes >= 30 by default) easily absorbs
		// that granularity, while DB writes drop from per-pageview to ~12/hour
		// per active shopper.
		$hash  = md5( wp_json_encode( $items ) . '|' . $total );
		$state = get_user_meta( $user->ID, '_smttool_ac_state', true );
		if (
			is_array( $state )
			&& ( $state['hash'] ?? '' ) === $hash
			&& ( time() - (int) ( $state['time'] ?? 0 ) ) < 5 * MINUTE_IN_SECONDS
		) {
			return;
		}

		if ( self::upsert_cart( $user->ID, $user->user_email, $items, $total ) ) {
			update_user_meta( $user->ID, '_smttool_ac_state', [ 'hash' => $hash, 'time' => time() ] );
		}
	}

	/* ------------------------------------------------------------------
	 * Logged-in: Cancel / Recover
	 * ------------------------------------------------------------------ */

	public static function cancel_cart(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			$wpdb->prefix . 'smttool_abandoned_carts',
			[ 'user_id' => get_current_user_id(), 'status' => 'active' ],
			[ '%d', '%s' ]
		);

		// Clear the write-throttle state: without this, re-adding the same
		// items within the throttle window would match the stored hash and
		// skip the upsert, leaving NO active record for the new cart.
		delete_user_meta( get_current_user_id(), '_smttool_ac_state' );
	}

	public static function recover_cart( \WC_Order $order ): void {
		$user_id = $order->get_user_id();

		if ( ! $user_id ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'smttool_abandoned_carts';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $table, [ 'status' => 'recovered' ], [ 'user_id' => $user_id, 'status' => 'active' ], [ '%s' ], [ '%d', '%s' ] );

		// Reset the write-throttle state so the next cart starts a fresh record
		// even if woocommerce_cart_emptied doesn't fire for this checkout flow.
		delete_user_meta( $user_id, '_smttool_ac_state' );
	}

	/* ------------------------------------------------------------------
	 * Cart restore from email link
	 * ------------------------------------------------------------------ */

	public static function handle_restore(): void {
		$token = sanitize_text_field( wp_unslash( $_GET['smttool_cart_restore'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $token ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'smttool_abandoned_carts';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE restore_token = %s AND status = 'active' LIMIT 1",
				$token
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! $row || ! function_exists( 'WC' ) || ! WC()->cart ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		$items = json_decode( $row->cart_contents, true );

		if ( is_array( $items ) ) {
			WC()->cart->empty_cart();
			foreach ( $items as $item ) {
				WC()->cart->add_to_cart(
					(int) $item['product_id'],
					(int) ( $item['quantity'] ?? 1 ),
					(int) ( $item['variation_id'] ?? 0 ),
					(array) ( $item['variation'] ?? [] )
				);
			}
		}

		// Mark the record as recovered so the scheduler stops sending further
		// reminders for a cart the customer has already restored.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$table,
			[ 'status' => 'recovered' ],
			[ 'id' => $row->id ],
			[ '%s' ],
			[ '%d' ]
		);

		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Shared helpers
	 * ------------------------------------------------------------------ */

	/** Serialize WC cart to minimal JSON-safe array. */
	private static function serialize_cart( \WC_Cart $cart ): array {
		$items = [];
		foreach ( $cart->get_cart() as $item ) {
			$items[] = [
				'product_id'   => (int) $item['product_id'],
				'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
				'quantity'     => (int) $item['quantity'],
				'variation'    => $item['variation'] ?? [],
			];
		}
		return $items;
	}

	/**
	 * Upsert an active cart record.
	 * Logged-in users are matched by user_id.
	 */
	private static function upsert_cart( int $user_id, string $email, array $items, string $cart_total ): bool {
		if ( ! $user_id ) {
			return false;
		}

		// Advisory lock: SELECT-then-INSERT below is racy — two concurrent
		// requests (page render + WC fragments AJAX is the typical pair) could
		// both miss the SELECT and insert duplicate active rows, producing
		// duplicate reminder emails. add_option() is atomic; the loser simply
		// skips this write — the next cart update lands it.
		$lock_key = 'smttool_ac_upsert_' . $user_id;
		if ( ! add_option( $lock_key, time(), '', 'no' ) ) {
			$started = (int) get_option( $lock_key, 0 );
			if ( ! $started || ( time() - $started ) < MINUTE_IN_SECONDS ) {
				return false;
			}
			delete_option( $lock_key ); // stale lock (request died mid-write)
			if ( ! add_option( $lock_key, time(), '', 'no' ) ) {
				return false;
			}
		}

		try {
			self::upsert_cart_locked( $user_id, $email, $items, $cart_total );
			return true;
		} finally {
			delete_option( $lock_key );
		}
	}

	private static function upsert_cart_locked( int $user_id, string $email, array $items, string $cart_total ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'smttool_abandoned_carts';
		$now   = current_time( 'mysql', true );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE user_id = %d AND status = 'active' LIMIT 1",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$table,
				[ 'cart_contents' => wp_json_encode( $items ), 'cart_total' => $cart_total, 'last_activity' => $now ],
				[ 'id' => $existing->id ],
				[ '%s', '%s', '%s' ],
				[ '%d' ]
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				$table,
				[
					'user_id'        => $user_id,
					'user_email'     => $email,
					'cart_contents'  => wp_json_encode( $items ),
					'cart_total'     => $cart_total,
					'restore_token'  => wp_generate_password( 32, false ),
					'last_activity'  => $now,
					'status'         => 'active',
					'reminders_sent' => wp_json_encode( [] ),
					'created_at'     => $now,
				],
				[ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
			);

			self::maybe_schedule_cron();
		}
	}

	/** Schedule the hourly cron if not already running. */
	private static function maybe_schedule_cron(): void {
		if ( ! wp_next_scheduled( 'smttool_abandon_cart_check' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', 'smttool_abandon_cart_check' );
		}
	}

	/* ------------------------------------------------------------------
	 * Build cart items HTML table for reminder emails
	 * ------------------------------------------------------------------ */

	public static function build_cart_items_html( array $items ): string {
		if ( empty( $items ) ) {
			return '';
		}

		$rows = '';
		foreach ( $items as $item ) {
			$product_id   = (int) ( $item['product_id'] ?? 0 );
			$variation_id = (int) ( $item['variation_id'] ?? 0 );
			$product      = wc_get_product( $variation_id ?: $product_id );
			if ( ! $product ) {
				continue;
			}

			$image_id  = $product->get_image_id();
			$image_url = $image_id
				? wp_get_attachment_image_url( $image_id, 'thumbnail' )
				: wc_placeholder_img_src( 'thumbnail' );

			$name       = esc_html( $product->get_name() );
			$url        = esc_url( get_permalink( $product_id ) );
			$qty        = (int) ( $item['quantity'] ?? 1 );
			$brand      = self::get_product_brand( $product_id );
			$brand_html = $brand
				? '<p style="margin:0 0 2px 0;color:#8a6f64;font-size:12px;line-height:1.4">' . esc_html( $brand ) . '</p>'
				: '';
			$price      = self::get_product_price_html( $product );

			$img_html = $image_url
				? '<a href="' . $url . '"><img src="' . esc_url( $image_url ) . '" width="60" height="60" border="0" alt="' . $name . '" style="display:block;border-radius:4px"></a>'
				: '';

			$rows .= '<tr>
<td width="76" style="padding:8px 8px 8px 0;vertical-align:top">' . $img_html . '</td>
<td style="padding:8px 0;vertical-align:top;font-size:14px;line-height:1.5">
' . $brand_html . '
<p style="margin:0 0 4px 0;font-weight:600"><a href="' . $url . '" style="color:#333333;text-decoration:none">' . $name . '</a></p>
<p style="margin:0;color:#666666">' . esc_html__( 'Qty:', 'smt-toolkit' ) . ' ' . $qty . ' &bull; ' . $price . '</p>
</td></tr>';
		}

		if ( ! $rows ) {
			return '';
		}

		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '
			. 'style="margin:16px 0;border-top:1px solid #e5e5e5;border-bottom:1px solid #e5e5e5">'
			. $rows . '</table>';
	}

	private static function get_product_brand( int $product_id ): string {
		foreach ( [ 'product_brand', 'pa_brand', 'pwb-brand' ] as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$brands = wc_get_product_terms( $product_id, $taxonomy, [ 'fields' => 'names' ] );
			if ( ! is_wp_error( $brands ) && ! empty( $brands ) ) {
				return (string) reset( $brands );
			}
		}

		return '';
	}

	private static function get_product_price_html( \WC_Product $product ): string {
		$price_html = $product->get_price_html();

		// WooCommerce adds verbose screen-reader labels around sale prices.
		// Keep the visible del/ins price markup, but do not expose those labels
		// as duplicate plain text in email clients.
		$price_html = preg_replace(
			'/<(?:span|p)[^>]*class=["\'][^"\']*screen-reader-text[^"\']*["\'][^>]*>.*?<\/(?:span|p)>/is',
			'',
			$price_html
		) ?? $price_html;

		return wp_kses_post( $price_html );
	}
}
