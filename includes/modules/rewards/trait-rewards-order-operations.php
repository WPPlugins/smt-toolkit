<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Extracted rewards responsibilities; public hooks and signatures are unchanged. */
trait SMTTOOL_Rewards_Order_Operations {
	public static function validate_checkout_points( int $order_id ): void {
		self::assert_points_funded( wc_get_order( $order_id ) );
	}

	public static function assert_points_funded( $order ): void {
		// Never suppress needs_payment(): Woo treats false as a free order and
		// calls payment_complete(). Reload after the separate redemption save.
		$order = $order ? wc_get_order( $order->get_id() ) : false;
		if ( ! $order ) throw new RuntimeException( 'Order not found.' );
		if ( ! SMTTOOL_Order_Payment::has_funded_points( $order ) ) {
			throw new RuntimeException( esc_html__( 'Points payment is unavailable. Please refresh checkout.', 'smt-toolkit' ) );
		}
	}
	public static function on_order_complete( int $order_id ): void {
		self::order_operation( $order_id, 'on_order_complete_locked' );
	}

	private static function order_operation( int $order_id, string $method ): void {
		$lock = SMTTOOL_Concurrency::acquire( 'rewards-order-' . $order_id );
		try {
			if ( ! $lock ) throw new RuntimeException( esc_html__( 'Points payment is being processed. Please retry.', 'smt-toolkit' ) );
			SMTTOOL_Concurrency::transaction( static function () use ( $order_id, $method ) { self::$method( $order_id ); } );
		} catch ( \Throwable $error ) {
			SMTTOOL_Concurrency::after_transaction( static function () use ( $order_id, $method ) {
				if ( ! wp_next_scheduled( 'smttool_rewards_retry', [ $order_id, $method ] ) ) wp_schedule_single_event( time() + 300, 'smttool_rewards_retry', [ $order_id, $method ] );
			} );
			throw $error;
		} finally {
			SMTTOOL_Concurrency::after_transaction( static function () use ( $order_id ) {
				clean_post_cache( $order_id );
				if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
			} );
			SMTTOOL_Concurrency::release( $lock );
		}
	}

	public static function retry_order_operation( int $order_id, string $method ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) return;
		if ( $method === 'on_order_complete_locked' && $order->has_status( 'completed' ) ) self::on_order_complete( $order_id );
		if ( $method === 'on_order_reverse_locked' && $order->has_status( [ 'cancelled', 'refunded' ] ) ) self::on_order_reverse( $order_id );
	}

	public static function mark_points_fee( $item, $fee_key, $fee, $order ): void {
		if ( $fee_key === 'smttool_points' ) $item->add_meta_data( '_smttool_points', (int) round( abs( $fee->amount ) ), true );
	}

	private static function on_order_complete_locked( int $order_id ): void {

		$order = new SMTTOOL_Transactional_Order( $order_id );
		if ( ! $order ) return;

		$user_id = (int) $order->get_user_id();
		if ( ! SMTTOOL_Rewards_Points::is_eligible( $user_id ) ) return;

		// Idempotency: ORDER_PROCESSED is the canonical flag.
		// '1' = earn already applied → bail.
		// '0' = previously reversed → re-credit allowed.
		// ''  = never processed; for legacy orders pre-this-fix, infer state
		//       from ORDER_EARNED meta existence (it used to act as the flag).
		$processed = $order->get_meta( SMTTOOL_Rewards_Points::ORDER_PROCESSED );
		if ( '' === $processed && '' !== $order->get_meta( SMTTOOL_Rewards_Points::ORDER_EARNED ) ) {
			// Legacy: earn meta exists → already processed.
			$processed = '1';
		}
		if ( '1' === $processed ) return;

		// A reversal restored the redeemed points. Re-completion must fund the
		// discount again before awarding anything; the surrounding transaction
		// rolls back both the debit and the order markers on failure.
		$redeemed = (int) $order->get_meta( SMTTOOL_Rewards_Points::ORDER_REDEEMED );
		if ( '0' === $processed && $redeemed > 0 ) {
			SMTTOOL_Rewards_Points::deduct( $user_id, $redeemed, 'redeem', sprintf( 'Order #%d re-completed.', $order_id ), $order_id, '', true );
		}

		// Points are earned on the amount the customer ACTUALLY pays. The
		// order total already includes every discount and the negative
		// points-redemption fee, so it IS that amount — subtracting redeemed
		// points again here would double-count them and under-credit the
		// customer.
		$net_amount = max( 0, (float) $order->get_total() );

		$earn_rate = SMTTOOL_Rewards_Points::get_earn_rate( $user_id );
		$points    = (int) floor( $net_amount * $earn_rate / 100 );

		// Re-completion (processed === '0'): a prior reverse may have been
		// capped if user balance was already spent. Reduce credit by the
		// recorded shortage so we never end up with net > current net_amount.
		$reverse_short = (int) $order->get_meta( SMTTOOL_Rewards_Points::ORDER_REVERSE_SHORT );
		if ( '0' === $processed && $reverse_short > 0 ) {
			$points = max( 0, $points - $reverse_short );
			$order->delete_meta_data( SMTTOOL_Rewards_Points::ORDER_REVERSE_SHORT );
		}

		$order->update_meta_data( SMTTOOL_Rewards_Points::ORDER_EARNED, $points );
		$order->update_meta_data( SMTTOOL_Rewards_Points::ORDER_PROCESSED, '1' );
		$order->save();

		if ( $points > 0 ) {
			SMTTOOL_Rewards_Points::add(
				$user_id, $points, 'earn',
				/* translators: %s: WooCommerce order number */
				sprintf( __( 'Order #%s completed.', 'smt-toolkit' ), $order->get_order_number() ),
				$order_id
			);

			// Update last order timestamp for expiry tracking
			update_user_meta( $user_id, SMTTOOL_Rewards_Points::META_LAST_ORDER, time() );

			// Level-up check (if Discounts module active)
			self::check_level_up( $user_id );
		}
	}

	protected static function check_level_up( int $user_id ): void {

		if ( ! class_exists( 'SMTTOOL_Discounts_User_Levels' ) ) return;

		$settings  = SMTTOOL_Rewards_Points::get_settings();
		$lu_cfg    = $settings['auto_actions']['level_up'] ?? [];

		if ( empty( $lu_cfg['enabled'] ) ) return;

		$current_level = SMTTOOL_Discounts_User_Levels::get_user_level( $user_id );
		$level_name    = $current_level['name'] ?? '';
		$prev_level    = get_user_meta( $user_id, SMTTOOL_Rewards_Points::META_LEVEL, true );

		if ( $level_name && $level_name !== $prev_level ) {
			update_user_meta( $user_id, SMTTOOL_Rewards_Points::META_LEVEL, $level_name );

			if ( $prev_level ) { // Not first assignment - it's a real level-up
				$points = (int) ( $lu_cfg['points'] ?? 0 );
				if ( $points > 0 ) {
					SMTTOOL_Rewards_Points::add(
						$user_id, $points, 'level_up',
						/* translators: %s: user discount level name */
						sprintf( __( 'Level up! Reached: %s', 'smt-toolkit' ), $level_name )
					);

					$notify = $lu_cfg['notify'] ?? 'popup';
					if ( $notify !== 'none' ) {
						SMTTOOL_Rewards_Emails::notify( $user_id, $points, $notify, '', __( 'Level Up Bonus', 'smt-toolkit' ) );
					}
				}
			}
		}
	}

	public static function on_order_reverse( int $order_id ): void {
		self::order_operation( $order_id, 'on_order_reverse_locked' );
	}

	private static function on_order_reverse_locked( int $order_id ): void {

		$order = new SMTTOOL_Transactional_Order( $order_id );
		if ( ! $order ) return;

		$user_id = (int) $order->get_user_id();
		if ( $user_id <= 0 ) return;

		// Idempotency guard. '1' = currently in earned state → reversible.
		// '0' = already reversed → bail (avoid double-credit on a second
		// refund/cancel event). '' = legacy state; infer from ORDER_EARNED.
		$processed = $order->get_meta( SMTTOOL_Rewards_Points::ORDER_PROCESSED );
		if ( '' === $processed && '' !== $order->get_meta( SMTTOOL_Rewards_Points::ORDER_EARNED ) ) {
			$processed = '1';
		}
		if ( '0' === $processed ) return;
		if ( '1' !== $processed && !(int) $order->get_meta( SMTTOOL_Rewards_Points::ORDER_REDEEMED ) ) return;

		// Restore redeemed points (the meta is kept for audit and so the
		// restore stays idempotent via ORDER_PROCESSED).
		$redeemed = (int) $order->get_meta( SMTTOOL_Rewards_Points::ORDER_REDEEMED );
		if ( $redeemed > 0 ) {
			SMTTOOL_Rewards_Points::add(
				$user_id, $redeemed, 'refund',
				/* translators: %s: WooCommerce order number */
				sprintf( __( 'Order #%s reversed - redeemed points restored.', 'smt-toolkit' ), $order->get_order_number() ),
				$order_id
			);
		}

		// Deduct earned points (keep ORDER_EARNED for audit — recomputed on
		// next completion). deduct() caps silently when balance is short;
		// record the shortage so re-completion does not over-credit.
		$earned = (int) $order->get_meta( SMTTOOL_Rewards_Points::ORDER_EARNED );
		if ( $earned > 0 ) {
			$deducted = SMTTOOL_Rewards_Points::deduct(
				$user_id, $earned, 'refund',
				/* translators: %s: WooCommerce order number */
				sprintf( __( 'Order #%s reversed - earned points deducted.', 'smt-toolkit' ), $order->get_order_number() ),
				$order_id
			);
			$shortage = max( 0, $earned - (int) $deducted );
			if ( $shortage > 0 ) {
				$order->update_meta_data( SMTTOOL_Rewards_Points::ORDER_REVERSE_SHORT, $shortage );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf(
					'[SMTTOOL Rewards] Order #%d reverse capped: shortage=%d (user=%d).',
					$order_id, $shortage, $user_id
				) );
			}
		}

		// Mark un-processed so a subsequent completed-status hook will earn again.
		$order->update_meta_data( SMTTOOL_Rewards_Points::ORDER_PROCESSED, '0' );
		$order->save();
	}

	public static function apply_redemption_fee(): void {

		if ( ! is_user_logged_in() || ! function_exists( 'WC' ) || ! WC()->session ) return;

		$user_id = get_current_user_id();
		if ( ! SMTTOOL_Rewards_Points::is_eligible( $user_id ) ) return;

		$points_to_use = (int) WC()->session->get( self::SESSION_REDEEM, 0 );
		if ( $points_to_use <= 0 ) return;

		$balance  = SMTTOOL_Rewards_Points::get_balance( $user_id );
		$max_disc = self::get_current_redeem_cap();
		$actual   = min( $points_to_use, $balance, $max_disc );
		$discount = (float) $actual;

		if ( $discount > 0 ) {
			$label = sprintf(
				'%s (%d %s)',
				__( 'Points payment', 'smt-toolkit' ),
				$actual,
				SMTTOOL_Rewards_Points::point_name( $actual )
			);
			WC()->cart->fees_api()->add_fee( [ 'id' => 'smttool_points', 'name' => $label, 'amount' => -$discount, 'taxable' => false ] );
		}
	}

	public static function add_remove_button_to_points_fee( string $html, $fee ): string {

		$name = is_object( $fee ) && isset( $fee->name ) ? wp_strip_all_tags( (string) $fee->name ) : '';
		if ( $name === '' || ! str_starts_with( $name, __( 'Points payment', 'smt-toolkit' ) ) ) {
			return $html;
		}

		return $html . ' <span class="smt-rewards-fee-marker" aria-hidden="true"></span>';
	}

	public static function get_current_redeem_cap(): int {

		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			return 0;
		}

		$settings = SMTTOOL_Rewards_Points::get_settings();
		$max_pct  = (float) ( $settings['max_pay_percentage'] ?? 30 ) / 100;
		$ul_fee   = (float) WC()->session->get( 'smttool_ul_fee', 0 );
		$subtotal = max(
			0,
			WC()->cart->get_subtotal()
			+ WC()->cart->get_subtotal_tax()
			- WC()->cart->get_discount_total()
			- WC()->cart->get_discount_tax()
			- $ul_fee
		);

		return max( 0, (int) floor( $subtotal * $max_pct ) );
	}

	public static function save_redeemed_on_order( int $order_id, array $posted_data, \WC_Order $order ): void {
		$required = 0;
		foreach ( $order->get_fees() as $fee ) $required += (int) $fee->get_meta( '_smttool_points' );
		if ( ! $required ) return;
		$lock = SMTTOOL_Concurrency::acquire( 'rewards-order-' . $order_id );
		if ( ! $lock ) throw new RuntimeException( esc_html__( 'Points payment is being processed. Please retry.', 'smt-toolkit' ) );
		try {
			SMTTOOL_Concurrency::transaction( static function () use ( $order_id, $required ) {
				$order = new SMTTOOL_Transactional_Order( $order_id );
				$funded = SMTTOOL_Order_Payment::funded_redemption( $order );
				if ( $funded === $required ) return;
				$user_id = (int) $order->get_user_id();
				if ( ! SMTTOOL_Rewards_Points::is_eligible( $user_id ) ) throw new RuntimeException( esc_html__( 'Points payment is unavailable. Please refresh checkout.', 'smt-toolkit' ) );
				$deducted = SMTTOOL_Rewards_Points::deduct( $user_id, $required, 'redeem', sprintf( 'Order #%d', $order_id ), $order_id, 'redeem:' . $order_id, true );
				if ( $deducted !== $required ) throw new RuntimeException( esc_html__( 'Not enough points. Please refresh checkout.', 'smt-toolkit' ) );
				$order->update_meta_data( SMTTOOL_Rewards_Points::ORDER_REDEEMED, $deducted );
				$order->save();
			} );
			if ( WC()->session ) WC()->session->set( self::SESSION_REDEEM, 0 );
		} catch ( \Throwable $error ) {
			// An already-created discounted order must not remain payable after a failed debit.
			SMTTOOL_Concurrency::release( $lock );
			$lock = null;
			$failed = new SMTTOOL_Transactional_Order( $order_id );
			if ( ! $failed->is_paid() ) $failed->update_status( 'cancelled', 'Points payment was not reserved.' );
			throw $error;
		} finally {
			SMTTOOL_Concurrency::release( $lock );
		}
	}
}
