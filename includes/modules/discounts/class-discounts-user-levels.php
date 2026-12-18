<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * User Level Discounts
 *
 * Config stored as JSON in WP option smttool_user_levels:
 * {
 *   "enabled": true,
 *   "period_days": 365,
 *   "levels": [
 *     {"id":1,"name":"Newcomer","threshold":0,"discount_percent":0,"bonus_percent":5},
 *     {"id":2,"name":"Silver","threshold":5000,"discount_percent":5,"bonus_percent":10},
 *     {"id":3,"name":"Gold","threshold":15000,"discount_percent":10,"bonus_percent":15}
 *   ]
 * }
 */
class SMTTOOL_Discounts_User_Levels {

	const OPTION_KEY     = 'smttool_user_levels';
	const OPTION_VERSION = 'smttool_user_levels_version';
	const META_LEVEL_ID = '_smttool_ul_level_id';
	const META_AMOUNT   = '_smttool_ul_amount';
	const META_UPDATED  = '_smttool_ul_updated';
	const META_VERSION  = '_smttool_ul_version';
	const CACHE_TTL     = 3600; // Recalculate at most every hour

	public static function init(): void {
		// Apply level discount as a cart fee AFTER Promo (prio 5) and Discount (prio 20) have set prices.
		// Priority 5 ensures it runs before the Rewards points-redemption fee (default priority 10).
		add_action( 'woocommerce_cart_calculate_fees', [ __CLASS__, 'apply_level_fee' ], 5 );

		// Persist the UL fee amount to order meta before save_redeemed_on_order (priority 10).
		add_action( 'woocommerce_checkout_order_processed', [ __CLASS__, 'store_ul_discount_on_order' ], 5, 3 );

		// Invalidate cache only on completed orders (level threshold is based on completed orders only).
		add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'invalidate_user_level_cache' ] );

		add_shortcode( 'smttool_user_level', [ __CLASS__, 'render_account_level_shortcode' ] );
	}

	/* ------------------------------------------------------------------
	 * Config
	 * ------------------------------------------------------------------ */

	public static function get_config(): array {
		$raw = SMTTOOL_Data_Provider::get_option( self::OPTION_KEY, '' );
		if ( ! $raw ) {
			return [ 'enabled' => false, 'period_days' => 365, 'levels' => [] ];
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : [ 'enabled' => false, 'period_days' => 365, 'levels' => [] ];
	}

	public static function save_config( array $config ): bool {
		$saved = SMTTOOL_Data_Provider::update_option( self::OPTION_KEY, wp_json_encode( $config ) );
		if ( $saved ) {
			self::bump_cache_version();
		}
		return $saved;
	}

	/* ------------------------------------------------------------------
	 * Level calculation
	 * ------------------------------------------------------------------ */

	public static function get_user_order_amount( int $user_id, int $period_days ): float {

		// Use wc_get_orders() for full HPOS (High-Performance Order Storage) compatibility.
		// The legacy wp_posts query does not work on stores with HPOS enabled (WC 8.2+).
		$args = [
			'customer_id' => $user_id,
			'status'      => [ 'wc-completed' ],
			'limit'       => 100,
			'paginate'    => true,
		];

		if ( $period_days > 0 ) {
			// date_created accepts '>YYYY-MM-DD' to filter orders created after the date.
			$args['date_created'] = '>' . gmdate( 'Y-m-d', strtotime( "-{$period_days} days" ) );
		}

		$total = 0.0;
		$page  = 1;

		do {
			$paged_args = $args;
			$paged_args['page'] = $page;

			$result = wc_get_orders( $paged_args );
			$orders = $result->orders ?? [];

			foreach ( $orders as $order ) {
				$total += (float) $order->get_total();
			}

			$page++;
			$has_more = ! empty( $result->max_num_pages ) && $page <= (int) $result->max_num_pages;
		} while ( $has_more );

		return $total;
	}

	public static function get_user_level( int $user_id ): ?array {
		if ( ! $user_id ) return null;

		$config = self::get_config();
		if ( empty( $config['enabled'] ) || empty( $config['levels'] ) ) return null;

		// Serve from cache if fresh
		$current_version = self::get_cache_version();
		$updated         = (int) get_user_meta( $user_id, self::META_UPDATED, true );
		$cached_version  = (string) get_user_meta( $user_id, self::META_VERSION, true );
		if ( $updated && ( time() - $updated ) < self::CACHE_TTL && hash_equals( $current_version, $cached_version ) ) {
			$level_id = (int) get_user_meta( $user_id, self::META_LEVEL_ID, true );
			foreach ( $config['levels'] as $lvl ) {
				if ( (int) ( $lvl['id'] ?? 0 ) === $level_id ) {
					return $lvl;
				}
			}
		}

		// Recalculate
		$period_days = (int) ( $config['period_days'] ?? 365 );
		$amount      = self::get_user_order_amount( $user_id, $period_days );

		// Find highest level whose threshold <= user's total (respect role restriction)
		$levels = $config['levels'];
		usort( $levels, static fn( $a, $b ) => (float) ( $b['threshold'] ?? 0 ) <=> (float) ( $a['threshold'] ?? 0 ) );

		$user_roles = null; // lazy-load
		$matched    = null;
		foreach ( $levels as $lvl ) {
			if ( $amount >= (float) ( $lvl['threshold'] ?? 0 ) ) {
				$lvl_role = $lvl['role'] ?? '';
				if ( $lvl_role ) {
					if ( $user_roles === null ) {
						$user_data  = get_userdata( $user_id );
						$user_roles = $user_data ? (array) $user_data->roles : [];
					}
					if ( ! in_array( $lvl_role, $user_roles, true ) ) {
						continue;
					}
				}
				$matched = $lvl;
				break;
			}
		}

		// Fallback: lowest eligible level
		if ( ! $matched ) {
			usort( $levels, static fn( $a, $b ) => (float) ( $a['threshold'] ?? 0 ) <=> (float) ( $b['threshold'] ?? 0 ) );
			foreach ( $levels as $lvl ) {
				$lvl_role = $lvl['role'] ?? '';
				if ( $lvl_role ) {
					if ( $user_roles === null ) {
						$user_data  = get_userdata( $user_id );
						$user_roles = $user_data ? (array) $user_data->roles : [];
					}
					if ( ! in_array( $lvl_role, $user_roles, true ) ) {
						continue;
					}
				}
				$matched = $lvl;
				break;
			}
		}

		if ( $matched ) {
			update_user_meta( $user_id, self::META_LEVEL_ID, (int) ( $matched['id'] ?? 0 ) );
			update_user_meta( $user_id, self::META_AMOUNT,   wc_format_decimal( $amount, 2 ) );
			update_user_meta( $user_id, self::META_UPDATED,  time() );
			update_user_meta( $user_id, self::META_VERSION,  $current_version );
		} else {
			delete_user_meta( $user_id, self::META_LEVEL_ID );
			update_user_meta( $user_id, self::META_AMOUNT,   wc_format_decimal( $amount, 2 ) );
			update_user_meta( $user_id, self::META_UPDATED,  time() );
			update_user_meta( $user_id, self::META_VERSION,  $current_version );
		}

		return $matched;
	}

	public static function get_next_level( array $current_level, array $config ): ?array {
		$levels = $config['levels'];
		usort( $levels, static fn( $a, $b ) => (float) ( $a['threshold'] ?? 0 ) <=> (float) ( $b['threshold'] ?? 0 ) );
		$current_threshold = (float) ( $current_level['threshold'] ?? 0 );
		foreach ( $levels as $lvl ) {
			if ( (float) ( $lvl['threshold'] ?? 0 ) > $current_threshold ) {
				return $lvl;
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------
	 * Cart hook - apply level discount as a negative fee (priority 5)
	 *
	 * Replaces the old set_price() approach so that:
	 *   - Cart Subtotal  = prices after discount-profile / promo only
	 *   - UL discount    = its own named fee row in cart totals
	 *   - Rewards module reads 'smttool_ul_fee' from session for its max-cap calculation
	 * ------------------------------------------------------------------ */

	public static function apply_level_fee(): void {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) return;
		if ( ! is_user_logged_in() || ! function_exists( 'WC' ) || ! WC()->cart ) return;

		$user_id = get_current_user_id();
		$level   = self::get_user_level( $user_id );

		if ( ! $level ) {
			if ( WC()->session ) WC()->session->set( 'smttool_ul_fee', 0 );
			return;
		}

		$discount_pct = (float) ( $level['discount_percent'] ?? 0 );
		if ( $discount_pct <= 0 ) {
			if ( WC()->session ) WC()->session->set( 'smttool_ul_fee', 0 );
			return;
		}

		// Calculate fee base: sum of item prices after discount-profile / promo,
		// but excluding 100%-off promo reward items (their price is 0 anyway).
		$fee_base = 0.0;
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$product = $cart_item['data'] ?? null;
			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) continue;
			$price = (float) $product->get_price();
			if ( $price <= 0 ) continue;
			$fee_base += $price * (int) ( $cart_item['quantity'] ?? 1 );
		}

		if ( $fee_base <= 0.0 ) {
			if ( WC()->session ) WC()->session->set( 'smttool_ul_fee', 0 );
			return;
		}

		$fee_amount = round( $fee_base * $discount_pct / 100, wc_get_price_decimals() );
		if ( $fee_amount <= 0.0 ) {
			// Reset like every other early-exit branch — otherwise a stale fee
			// from a previous calculation would leak into the points-cap math.
			if ( WC()->session ) WC()->session->set( 'smttool_ul_fee', 0 );
			return;
		}

		$label = sprintf(
			/* translators: 1: level name, 2: discount percentage */
			__( 'Level discount - %1$s (%2$s%%)', 'smt-toolkit' ),
			$level['name'] ?? '',
			$discount_pct
		);

		WC()->cart->add_fee( $label, -$fee_amount, false );

		if ( WC()->session ) {
			WC()->session->set( 'smttool_ul_fee', $fee_amount );
		}
	}

	/* ------------------------------------------------------------------
	 * Persist UL discount amount to order meta (priority 5, before
	 * Rewards save_redeemed_on_order at priority 10)
	 * ------------------------------------------------------------------ */

	public static function store_ul_discount_on_order( int $order_id, array $posted_data, \WC_Order $order ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) return;

		$fee = (float) WC()->session->get( 'smttool_ul_fee', 0 );
		if ( $fee > 0 ) {
			$order->update_meta_data( '_smttool_ul_discount_total', wc_format_decimal( $fee, wc_get_price_decimals() ) );
			$order->save();
		}

		WC()->session->set( 'smttool_ul_fee', 0 );
	}

	/* ------------------------------------------------------------------
	 * Cache invalidation
	 * ------------------------------------------------------------------ */

	public static function invalidate_user_level_cache( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) return;
		$user_id = (int) $order->get_customer_id();
		if ( $user_id ) {
			delete_user_meta( $user_id, self::META_UPDATED );
			delete_user_meta( $user_id, self::META_VERSION );
		}
	}

	public static function bump_cache_version(): void {
		SMTTOOL_Data_Provider::update_option( self::OPTION_VERSION, wp_generate_uuid4(), false );
	}

	private static function get_cache_version(): string {
		$version = (string) SMTTOOL_Data_Provider::get_option( self::OPTION_VERSION, '' );
		if ( $version !== '' ) {
			return $version;
		}

		$version = wp_generate_uuid4();
		SMTTOOL_Data_Provider::update_option( self::OPTION_VERSION, $version, false );

		return $version;
	}

	/* ------------------------------------------------------------------
	 * My Account - loyalty level info
	 * ------------------------------------------------------------------ */

	public static function render_account_level(): void {
		if ( ! is_user_logged_in() ) return;

		$config = self::get_config();
		if ( empty( $config['enabled'] ) || empty( $config['levels'] ) ) return;

		$user_id = get_current_user_id();
		$level   = self::get_user_level( $user_id );
		if ( ! $level ) return;

		$amount      = (float) get_user_meta( $user_id, self::META_AMOUNT, true );
		$next        = self::get_next_level( $level, $config );
		$period_days = (int) ( $config['period_days'] ?? 365 );

		$all_levels = $config['levels'];
		usort( $all_levels, static fn( $a, $b ) => (float) ( $a['threshold'] ?? 0 ) <=> (float) ( $b['threshold'] ?? 0 ) );

		// Progress to next level
		$progress = 100;
		$needed   = 0;
		if ( $next ) {
			$next_thr = (float) ( $next['threshold'] ?? 0 );
			$needed   = max( 0, $next_thr - $amount );
			$progress = $next_thr > 0 ? min( 100, round( ( $amount / $next_thr ) * 100 ) ) : 100;
		}

		// Count total levels to determine current index
		$total_levels  = count( $all_levels );
		$current_index = 0;
		foreach ( $all_levels as $i => $lvl ) {
			if ( (int) ( $lvl['id'] ?? 0 ) === (int) ( $level['id'] ?? 0 ) ) {
				$current_index = $i;
				break;
			}
		}
		$is_max = ! $next;
		?>
		<div class="smt-ul-account-block">

			<!-- HERO: current level -->
			<div class="smt-ul-hero">
				<div class="smt-ul-hero-icon">
					<?php if ( $is_max ) : ?>
						<span class="smt-ul-hero-trophy">🏆</span>
					<?php else : ?>
						<span class="smt-ul-hero-star">⭐</span>
					<?php endif; ?>
				</div>
				<div class="smt-ul-hero-info">
					<div class="smt-ul-hero-label"><?php esc_html_e( 'Your level', 'smt-toolkit' ); ?></div>
					<div class="smt-ul-hero-name"><?php echo esc_html( $level['name'] ); ?></div>
				</div>
				<div class="smt-ul-hero-perks">
					<?php if ( (float) ( $level['discount_percent'] ?? 0 ) > 0 ) : ?>
						<span class="smt-ul-chip smt-ul-chip-disc">
							<?php echo esc_html( $level['discount_percent'] ); ?>%&nbsp;<?php esc_html_e( 'discount', 'smt-toolkit' ); ?>
						</span>
					<?php endif; ?>
					<?php if ( (float) ( $level['bonus_percent'] ?? 0 ) > 0 ) : ?>
						<span class="smt-ul-chip smt-ul-chip-bonus">
							<?php echo esc_html( $level['bonus_percent'] ); ?>%&nbsp;<?php esc_html_e( 'bonus points', 'smt-toolkit' ); ?>
						</span>
					<?php endif; ?>
					<?php if ( ! (float) ( $level['discount_percent'] ?? 0 ) && ! (float) ( $level['bonus_percent'] ?? 0 ) ) : ?>
						<span class="smt-ul-chip smt-ul-chip-start"><?php esc_html_e( 'Start earning!', 'smt-toolkit' ); ?></span>
					<?php endif; ?>
				</div>
			</div>

			<!-- STATS ROW -->
			<div class="smt-ul-stats-row">
				<div class="smt-ul-stat">
					<span class="smt-ul-stat-value"><?php echo wp_kses_post( wc_price( $amount ) ); ?></span>
					<span class="smt-ul-stat-label">
						<?php $period_days > 0
							? printf( /* translators: %d: number of days in the spending period */ esc_html__( 'spent in %d days', 'smt-toolkit' ), absint( $period_days ) )
							: esc_html_e( 'spent all time', 'smt-toolkit' );
						?>
					</span>
				</div>
				<?php if ( (float) ( $level['discount_percent'] ?? 0 ) > 0 ) : ?>
				<div class="smt-ul-stat smt-ul-stat-disc">
					<span class="smt-ul-stat-value"><?php echo esc_html( $level['discount_percent'] ); ?>%</span>
					<span class="smt-ul-stat-label"><?php esc_html_e( 'discount on orders', 'smt-toolkit' ); ?></span>
				</div>
				<?php endif; ?>
				<?php if ( (float) ( $level['bonus_percent'] ?? 0 ) > 0 ) : ?>
				<div class="smt-ul-stat smt-ul-stat-bonus">
					<span class="smt-ul-stat-value"><?php echo esc_html( $level['bonus_percent'] ); ?>%</span>
					<span class="smt-ul-stat-label"><?php esc_html_e( 'bonus points', 'smt-toolkit' ); ?></span>
				</div>
				<?php endif; ?>
			</div>

			<!-- PROGRESS TO NEXT LEVEL -->
			<?php if ( $next ) : ?>
			<div class="smt-ul-progress-wrap">
				<div class="smt-ul-progress-header">
					<span class="smt-ul-progress-current"><?php echo esc_html( $level['name'] ); ?></span>
					<span class="smt-ul-progress-pct"><?php echo esc_html( $progress ); ?>%</span>
					<span class="smt-ul-progress-next"><?php echo esc_html( $next['name'] ); ?></span>
				</div>
				<div class="smt-ul-progress-bar">
					<div class="smt-ul-progress-fill" style="width:<?php echo esc_attr( $progress ); ?>%"></div>
				</div>
				<p class="smt-ul-progress-label">
					<?php
					printf(
						/* translators: 1: price, 2: level name */
						esc_html__( 'Spend %1$s more to reach %2$s', 'smt-toolkit' ),
						wp_kses_post( wc_price( $needed ) ),
						'<strong>' . esc_html( $next['name'] ) . '</strong>'
					);
					if ( (float) ( $next['discount_percent'] ?? 0 ) > 0 || (float) ( $next['bonus_percent'] ?? 0 ) > 0 ) {
						echo ' ' . esc_html__( 'and unlock:', 'smt-toolkit' ) . ' ';
						$perks = [];
						if ( (float) ( $next['discount_percent'] ?? 0 ) > 0 ) {
							$perks[] = esc_html( $next['discount_percent'] ) . '% ' . esc_html__( 'discount', 'smt-toolkit' );
						}
						if ( (float) ( $next['bonus_percent'] ?? 0 ) > 0 ) {
							$perks[] = esc_html( $next['bonus_percent'] ) . '% ' . esc_html__( 'bonus points', 'smt-toolkit' );
						}
						echo implode( ', ', $perks ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}
					?>
				</p>
			</div>
			<?php else : ?>
			<div class="smt-ul-max-level">
				🏆 <?php esc_html_e( 'Congratulations! You have reached the highest loyalty level!', 'smt-toolkit' ); ?>
			</div>
			<?php endif; ?>

			<!-- LEVELS LADDER -->
			<div class="smt-ul-levels-ladder">
				<div class="smt-ul-ladder-title"><?php esc_html_e( 'Loyalty Levels', 'smt-toolkit' ); ?></div>
				<div class="smt-ul-ladder-steps">
				<?php foreach ( $all_levels as $i => $lvl ) :
					$is_current  = (int) ( $lvl['id'] ?? 0 ) === (int) ( $level['id'] ?? 0 );
					$is_achieved = $i <= $current_index;
					$cls = 'smt-ul-step';
					if ( $is_current ) $cls .= ' smt-ul-step-current';
					elseif ( $is_achieved ) $cls .= ' smt-ul-step-done';
				?>
					<div class="<?php echo esc_attr( $cls ); ?>">
						<div class="smt-ul-step-dot">
							<?php if ( $is_current ) : ?>
								<span class="smt-ul-step-icon">★</span>
							<?php elseif ( $is_achieved ) : ?>
								<span class="smt-ul-step-icon">✓</span>
							<?php else : ?>
								<span class="smt-ul-step-icon">○</span>
							<?php endif; ?>
						</div>
						<div class="smt-ul-step-body">
							<span class="smt-ul-step-name"><?php echo esc_html( $lvl['name'] ); ?></span>
							<span class="smt-ul-step-threshold">
								<?php echo (float) ( $lvl['threshold'] ?? 0 ) > 0
									? wp_kses_post( wc_price( $lvl['threshold'] ) ) . '+'
									: esc_html__( 'Starting level', 'smt-toolkit' );
								?>
							</span>
							<?php if ( (float) ( $lvl['discount_percent'] ?? 0 ) > 0 || (float) ( $lvl['bonus_percent'] ?? 0 ) > 0 ) : ?>
							<span class="smt-ul-step-perks">
								<?php
								$p = [];
								if ( (float) ( $lvl['discount_percent'] ?? 0 ) > 0 ) {
									$p[] = esc_html( $lvl['discount_percent'] ) . '% ' . esc_html__( 'off', 'smt-toolkit' );
								}
								if ( (float) ( $lvl['bonus_percent'] ?? 0 ) > 0 ) {
									$p[] = esc_html( $lvl['bonus_percent'] ) . '% ' . esc_html__( 'pts', 'smt-toolkit' );
								}
								echo implode( ' · ', $p ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								?>
							</span>
							<?php endif; ?>
						</div>
					</div>
					<?php if ( $i < $total_levels - 1 ) : ?>
					<div class="smt-ul-step-connector<?php echo $is_achieved && $i < $current_index ? ' smt-ul-step-connector-done' : ''; ?>"></div>
					<?php endif; ?>
				<?php endforeach; ?>
				</div>
			</div>

		</div>
		<?php
	}

	public static function render_account_level_shortcode(): string {
		ob_start();
		self::render_account_level();
		return (string) ob_get_clean();
	}
}
