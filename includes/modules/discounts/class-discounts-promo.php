<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/trait-discounts-promo-presentation.php';

class SMTTOOL_Discounts_Promo {
    use SMTTOOL_Discounts_Promo_Presentation;

	const PROMO_PROFILES_TABLE   = 'smttool_promo_profiles';
	const PROMO_CONDITIONS_TABLE = 'smttool_promo_conditions';
	const PROMO_REWARDS_TABLE    = 'smttool_promo_rewards';
	const BADGE_OPTION           = 'smttool_promo_badge';
	const CART_ITEM_PROMO_KEY    = 'smttool_promo_reward'; // value = profile_id

	public static function init(): void {
		// Price-setting hook: before Discount (20) and User Level fee (5 on cart_calculate_fees)
		add_action( 'woocommerce_before_calculate_totals', [ __CLASS__, 'process_cart_promos' ], 5 );

		// Remove stale promo-added items when conditions no longer met (page load safety net)
		add_action( 'woocommerce_cart_loaded_from_session', [ __CLASS__, 'sync_promo_cart_items' ] );

		// Cap reward item qty when user manually changes quantity in cart
		add_action( 'woocommerce_after_cart_item_quantity_update', [ __CLASS__, 'handle_reward_qty_cap' ], 10, 3 );

		// Update promo notices block via WC AJAX fragments (cart remove / qty update / add)
		add_filter( 'woocommerce_add_to_cart_fragments', [ __CLASS__, 'add_promo_notice_fragment' ] );

		// Notices in cart & checkout
		add_action( 'woocommerce_before_cart_table',    [ __CLASS__, 'render_cart_promo_info' ] );
		add_action( 'woocommerce_before_checkout_form', [ __CLASS__, 'render_cart_promo_info' ], 5 );

		// Product page/theme placement
		add_action( 'smttool_product_promo_info', [ __CLASS__, 'render_product_promo_info' ], 10, 1 );

		// Badge on ALL products - contributed to the unified badge wrapper via filter.
		add_filter( 'smttool_product_badges', [ __CLASS__, 'collect_promo_badge' ], 20, 2 );

		// Frontend assets + AJAX nonce
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_frontend' ] );

		// AJAX: add reward product to cart
		add_action( 'wp_ajax_smttool_promo_add_reward',        [ __CLASS__, 'ajax_add_reward_product' ] );
		add_action( 'wp_ajax_nopriv_smttool_promo_add_reward', [ __CLASS__, 'ajax_add_reward_product' ] );
	}

	/* ------------------------------------------------------------------
	 * Frontend scripts
	 * ------------------------------------------------------------------ */

	public static function enqueue_frontend(): void {
		if ( ! is_cart() && ! is_checkout() && ! is_product() && ! is_shop() && ! is_product_category() && ! is_account_page() ) return;

		if ( ! SMTTOOL_Data_Provider::get_option( 'smttool_discounts_no_frontend_css' ) ) {
			// CSS also styles discount savings rows / badges, so it stays
			// even when no promo profile is active.
			wp_enqueue_style(
				'smttool-discounts-frontend',
				SMTTOOL_URL . 'includes/modules/discounts/assets/css/discounts-frontend.css',
				[],
				SMTTOOL_VERSION
			);
		}

		// The JS only powers the promo "Add reward" buttons — skip it (and the
		// localized payload) entirely when no promo profile is active today.
		// get_all_profiles() is request-cached, so this is a single small query.
		if ( empty( self::get_all_profiles() ) ) {
			return;
		}

		wp_register_script(
			'smttool-promo-frontend',
			SMTTOOL_URL . 'includes/modules/discounts/assets/js/discounts-frontend.js',
			[],
			SMTTOOL_VERSION . '-2',
			true
		);

		// NOTE on full-page caching: this nonce is baked into the page HTML and
		// goes stale after the nonce lifetime (12-24h). That is acceptable here
		// because the "Add reward" buttons render ONLY on cart/checkout notices,
		// and those pages are excluded from page caches. If a reward button is
		// ever added to product/catalog pages, reuse the fresh-nonce-endpoint
		// pattern from the AI Search module (smt/v1/ai-search-nonce).
		wp_localize_script( 'smttool-promo-frontend', 'SMTTOOL_PROMO', [
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'smttool_promo_nonce' ),
			'i18n'    => [
				'adding' => __( 'Adding...', 'smt-toolkit' ),
				'added'  => __( 'Added!', 'smt-toolkit' ),
				'error'  => __( 'Error. Please try again.', 'smt-toolkit' ),
			],
		] );

		wp_enqueue_script( 'smttool-promo-frontend' );
	}

	/* ------------------------------------------------------------------
	 * DB helpers
	 * ------------------------------------------------------------------ */

	protected static function tbl( string $const ): string {
		global $wpdb;
		return $wpdb->prefix . $const;
	}

	protected static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/** Request-scope caches — profile data is read-only within one request. */
	protected static array $cached_profiles   = [];
	protected static array $cached_conditions = [];
	protected static array $cached_rewards    = [];

	public static function get_all_profiles( bool $enabled_only = true ): array {

		$cache_key = $enabled_only ? 'enabled' : 'all';
		if ( isset( self::$cached_profiles[ $cache_key ] ) ) {
			return self::$cached_profiles[ $cache_key ];
		}

		global $wpdb;
		$t = self::tbl( self::PROMO_PROFILES_TABLE );
		if ( ! self::table_exists( $t ) ) return self::$cached_profiles[ $cache_key ] = [];

		if ( $enabled_only ) {
			$today = current_time( 'Y-m-d' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$t}
					WHERE enabled = 1
					  AND ( date_start IS NULL OR date_start <= %s )
					  AND ( date_end   IS NULL OR date_end   >= %s )
					ORDER BY priority DESC, id ASC",
					$today,
					$today
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return self::$cached_profiles[ $cache_key ] = $rows;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = (array) $wpdb->get_results( "SELECT * FROM {$t} ORDER BY priority DESC, id ASC", ARRAY_A );
		return self::$cached_profiles[ $cache_key ] = $rows;
	}

	/** Bust request-scope caches (call after a profile/condition/reward write). */
	public static function flush_request_cache(): void {
		self::$cached_profiles   = [];
		self::$cached_conditions = [];
		self::$cached_rewards    = [];
	}

	public static function get_profile( int $id ): ?array {
		global $wpdb;
		$t = self::tbl( self::PROMO_PROFILES_TABLE );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A );
		return $row ?: null;
	}

	public static function get_profile_conditions( int $profile_id ): array {
		if ( isset( self::$cached_conditions[ $profile_id ] ) ) {
			return self::$cached_conditions[ $profile_id ];
		}
		global $wpdb;
		$t = self::tbl( self::PROMO_CONDITIONS_TABLE );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE profile_id = %d ORDER BY sort_order ASC, id ASC", $profile_id ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return self::$cached_conditions[ $profile_id ] = $rows;
	}

	public static function get_profile_rewards( int $profile_id ): array {
		if ( isset( self::$cached_rewards[ $profile_id ] ) ) {
			return self::$cached_rewards[ $profile_id ];
		}
		global $wpdb;
		$t = self::tbl( self::PROMO_REWARDS_TABLE );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE profile_id = %d ORDER BY sort_order ASC, id ASC", $profile_id ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return self::$cached_rewards[ $profile_id ] = $rows;
	}

	public static function get_badge(): array {
		$raw      = SMTTOOL_Data_Provider::get_option( self::BADGE_OPTION, '' );
		$defaults = [ 'text' => '', 'text_color' => '#ffffff', 'bg_color' => '#e63946', 'use_svg' => false ];
		if ( ! $raw ) return $defaults;
		$d = json_decode( $raw, true );
		return is_array( $d ) ? array_merge( $defaults, $d ) : $defaults;
	}

	/* ------------------------------------------------------------------
	 * Cart processing (priority 5)
	 *
	 * Runs on EVERY woocommerce_before_calculate_totals call (page load,
	 * AJAX cart update, checkout). This is what closes the security hole:
	 * reward items are removed HERE (not just on cart_loaded_from_session)
	 * so mid-request changes (remove condition item, qty update) are caught
	 * immediately.
	 * ------------------------------------------------------------------ */

	public static function process_cart_promos( \WC_Cart $cart ): void {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) return;

		$profiles = self::get_all_profiles();
		if ( empty( $profiles ) ) return;

		// Always re-read after potential removals from previous profile iterations
		$cart_items = $cart->get_cart();
		if ( empty( $cart_items ) ) return;

		foreach ( $profiles as $profile ) {
			$pid        = (int) $profile['id'];
			$conditions = self::get_profile_conditions( $pid );
			$rewards    = self::get_profile_rewards( $pid );
			if ( empty( $conditions ) || empty( $rewards ) ) continue;

			// Evaluate conditions using only non-reward cart items for this profile
			$non_reward_items = array_filter(
				$cart_items,
				static fn( $ci ) => empty( $ci[ self::CART_ITEM_PROMO_KEY ] ) || (int) $ci[ self::CART_ITEM_PROMO_KEY ] !== $pid
			);

			$multiplier = self::get_profile_multiplier( $profile, $conditions, $non_reward_items );

			if ( $multiplier > 0 ) {
				self::apply_rewards( $cart, $pid, $rewards, $multiplier, (string) ( $profile['reward_logic'] ?? 'and' ) );
				// "Promo has priority" - if rewards are actually in the cart, lock condition
				// items to their regular price so the discount profile is suspended for them.
				// The customer effectively trades their discount on condition items for the
				// reward. When the reward is removed, conditions are unlocked automatically.
				if ( self::profile_has_rewards_in_cart( $cart, $pid ) ) {
					self::lock_condition_items_to_regular_price( $cart, $conditions, $non_reward_items );
				}
			} else {
				// Conditions not met: immediately remove ALL reward items for this profile.
				// This is the security fix - no reward item survives a missing condition.
				self::remove_profile_rewards_from_cart( $cart, $pid );
			}

			// Re-read cart after possible removals so the next profile sees the updated cart
			$cart_items = $cart->get_cart();
		}
	}

	/* ------------------------------------------------------------------
	 * Condition matching — INTERSECTION model
	 *
	 * A cart item QUALIFIES for a promo only when it matches EVERY condition
	 * (logical AND across conditions). Example: condition 1 = attribute "Фарба",
	 * condition 2 = category "Nook" → only products that are BOTH a Фарба AND in
	 * the Nook category count. Each condition's own match_type (any/all) controls
	 * how its multiple values combine.
	 *
	 * The qualifying threshold lives on the PROFILE (one shared value): either a
	 * quantity of qualifying items or their total price (condition_value_type).
	 * ------------------------------------------------------------------ */

	/** Profile threshold: [ 'type' => 'qty'|'sum', 'value' => float ]. */
	protected static function profile_threshold( array $profile ): array {
		$type  = ( ( $profile['condition_value_type'] ?? 'qty' ) === 'sum' ) ? 'sum' : 'qty';
		$value = (float) ( $profile['condition_threshold'] ?? 1 );
		$value = 'sum' === $type ? max( 0.01, $value ) : max( 1.0, (float) (int) round( $value ) );
		return [ 'type' => $type, 'value' => $value ];
	}

	/** Does ONE product match ONE condition facet (respecting its match_type)? */
	protected static function product_matches_condition( int $product_id, int $variation_id, array $condition ): bool {
		$type   = $condition['condition_type'] ?? 'product';
		$match  = $condition['match_type']     ?? 'any';
		$values = json_decode( $condition['values_json'] ?? '[]', true );
		if ( ! is_array( $values ) || empty( $values ) ) return false;

		if ( $type === 'product' ) {
			$ids = array_map( static fn( $v ) => (int) ( $v['id'] ?? 0 ), $values );
			return in_array( $product_id, $ids, true ) || ( $variation_id && in_array( $variation_id, $ids, true ) );
		}

		if ( $type === 'category' ) {
			$cat_ids = array_values( array_filter( array_map( static fn( $v ) => (int) ( $v['id'] ?? 0 ), $values ) ) );
			if ( empty( $cat_ids ) ) return false;
			if ( $match === 'all' ) {
				$product_cats = self::product_category_ids_with_ancestors( $product_id );
				foreach ( $cat_ids as $cid ) {
					if ( ! in_array( $cid, $product_cats, true ) ) return false;
				}
				return true;
			}
			return self::product_in_categories( $product_id, $cat_ids );
		}

		if ( $type === 'attribute' ) {
			$attr_ids = array_values( array_filter( array_column( $values, 'id' ) ) );
			if ( empty( $attr_ids ) ) return false;
			if ( $match === 'all' ) {
				foreach ( $attr_ids as $aid ) {
					if ( ! self::product_has_attribute_values( $product_id, [ $aid ] ) ) return false;
				}
				return true;
			}
			return self::product_has_attribute_values( $product_id, $attr_ids );
		}

		return false;
	}

	/** Does a cart item satisfy ALL conditions (intersection)? */
	protected static function cart_item_qualifies( array $ci, array $conditions ): bool {
		if ( empty( $conditions ) ) return false;
		$pid = (int) ( $ci['product_id']  ?? 0 );
		$vid = (int) ( $ci['variation_id'] ?? 0 );
		foreach ( $conditions as $condition ) {
			if ( ! self::product_matches_condition( $pid, $vid, $condition ) ) return false;
		}
		return true;
	}

	/** Sum the qualifying quantity (qty) or total price (sum) of intersection items. */
	protected static function qualifying_total( array $profile, array $conditions, array $items ): float {
		$is_sum = ( self::profile_threshold( $profile )['type'] === 'sum' );
		$total  = 0.0;
		foreach ( $items as $ci ) {
			if ( ! self::cart_item_qualifies( $ci, $conditions ) ) continue;
			$qty = max( 1, (int) ( $ci['quantity'] ?? 1 ) );
			if ( $is_sum ) {
				$product = $ci['data'] ?? null;
				if ( $product instanceof WC_Product ) {
					$total += (float) $product->get_price() * $qty;
				}
			} else {
				$total += $qty;
			}
		}
		return $total;
	}

	/** Earned reward sets = floor( qualifying total / threshold ). 0 = not met. */
	protected static function get_profile_multiplier( array $profile, array $conditions, array $items ): int {
		if ( empty( $conditions ) ) return 0;
		$threshold = self::profile_threshold( $profile )['value'];
		if ( $threshold <= 0 ) return 0;
		return (int) floor( self::qualifying_total( $profile, $conditions, $items ) / $threshold );
	}

	/**
	 * All conditions met for at least one reward set?
	 * When $profile is omitted (legacy callers) falls back to "any qualifying item".
	 */
	public static function evaluate_conditions( array $conditions, array $cart_items, array $profile = [] ): bool {
		if ( empty( $conditions ) ) return false;
		if ( ! empty( $profile ) ) {
			return self::get_profile_multiplier( $profile, $conditions, $cart_items ) > 0;
		}
		foreach ( $cart_items as $ci ) {
			if ( self::cart_item_qualifies( $ci, $conditions ) ) return true;
		}
		return false;
	}

	/**
	 * Progress of a profile toward its first reward set.
	 *
	 * @return array{multiplier:int,remaining:float,have:float,type:string,threshold:float,started:bool}
	 *   - multiplier: complete sets earned (>=1 means fully met).
	 *   - remaining : qty (int) or money (float) still needed to reach one set.
	 *   - type      : 'qty' | 'sum'.
	 */
	protected static function get_promo_progress( array $profile, array $conditions, array $items ): array {
		$threshold  = self::profile_threshold( $profile );
		$have       = self::qualifying_total( $profile, $conditions, $items );
		$multiplier = $threshold['value'] > 0 ? (int) floor( $have / $threshold['value'] ) : 0;
		$remaining  = ( $have > 0 && $multiplier < 1 ) ? max( 0, $threshold['value'] - $have ) : 0;

		return [
			'multiplier' => $multiplier,
			'remaining'  => $remaining,
			'have'       => $have,
			'type'       => $threshold['type'],
			'threshold'  => $threshold['value'],
			'started'    => $have > 0,
		];
	}

	/* ------------------------------------------------------------------
	 * Remove all reward items for a specific profile from the cart.
	 * Called when conditions are no longer met.
	 * ------------------------------------------------------------------ */

	/**
	 * Mark a cart-item product instance as priced by the promo engine so other
	 * pricing modules (e.g. Role Pricing's woocommerce_product_get_price filter)
	 * leave its price alone — otherwise a free gift would be re-priced to the
	 * user's role price at read time. In-memory only: cart item product objects
	 * are never save()d, so this meta never reaches the database.
	 */
	protected static function mark_promo_priced( \WC_Product $product ): void {
		$product->update_meta_data( '_smttool_promo_priced', 1 );
	}

	protected static function remove_profile_rewards_from_cart( \WC_Cart $cart, int $profile_id ): void {
		foreach ( $cart->get_cart() as $key => $ci ) {
			if ( empty( $ci[ self::CART_ITEM_PROMO_KEY ] ) || (int) $ci[ self::CART_ITEM_PROMO_KEY ] !== $profile_id ) {
				continue;
			}
			if ( ! empty( $ci['smttool_promo_reward_explicit'] ) ) {
				// Added explicitly via "Add for free" button -> remove from cart entirely
				$cart->remove_cart_item( $key );
			} else {
				// Was already in cart before the promo adopted it -> just unmark, keep in cart.
				// On the next calculation the discount profile will apply normally.
				unset( $cart->cart_contents[ $key ][ self::CART_ITEM_PROMO_KEY ] );
			}
		}
	}

	/**
	 * Returns true if any item in the cart is currently marked as a reward for the given profile.
	 */
	protected static function profile_has_rewards_in_cart( \WC_Cart $cart, int $profile_id ): bool {
		foreach ( $cart->get_cart() as $ci ) {
			if ( ! empty( $ci[ self::CART_ITEM_PROMO_KEY ] ) && (int) $ci[ self::CART_ITEM_PROMO_KEY ] === $profile_id ) {
				return true;
			}
		}
		return false;
	}

	protected static function cart_item_matches_product_id( array $ci, int $product_id ): bool {
		if ( ! $product_id ) {
			return false;
		}

		return (int) ( $ci['product_id'] ?? 0 ) === $product_id
			|| (int) ( $ci['variation_id'] ?? 0 ) === $product_id;
	}

	/**
	 * When a promo is active AND its reward items are in the cart, set all matching
	 * condition items to their regular (undiscounted) price in memory.
	 *
	 * This causes SMTTOOL_Discounts_Cart::prepare_cart_discounts() (priority 20) to
	 * see $price >= $regular_price and skip the discount for those items, effectively
	 * giving the promo priority over any active discount profile.
	 *
	 * The effect is request-scoped: if the reward is removed on the next request,
	 * this method is not called and the discount profile applies normally again.
	 */
	protected static function lock_condition_items_to_regular_price(
		\WC_Cart $cart,
		array $conditions,
		array $non_reward_items
	): void {
		foreach ( $non_reward_items as $key => $ci ) {
			// Lock only the items that actually qualify for the promo (intersection).
			if ( ! self::cart_item_qualifies( $ci, $conditions ) ) continue;

			$product = $ci['data'] ?? null;
			if ( ! $product || ! is_a( $product, 'WC_Product' ) ) continue;

			$regular = (float) $product->get_regular_price();
			if ( $regular <= 0 ) continue;

			// Lock in-memory price to regular -> discount profile will skip this item
			$product->set_price( $regular );
			self::mark_promo_priced( $product );
		}
	}

	/* ------------------------------------------------------------------
	 * Reward application
	 *
	 * $multiplier controls the maximum qty of product-type reward items
	 * the user is entitled to. 1 reward per earned "set" of conditions.
	 * ------------------------------------------------------------------ */

	protected static function apply_rewards( \WC_Cart $cart, int $profile_id, array $rewards, int $multiplier = 1, string $logic = 'and' ): void {
		if ( 'or' === $logic ) {
			self::apply_rewards_or( $cart, $profile_id, $rewards, $multiplier );
			return;
		}

		foreach ( $rewards as $reward ) {
			$reward_type  = $reward['reward_type']      ?? 'product';
			$discount_pct = max( 0.0, min( 100.0, (float) ( $reward['discount_percent'] ?? 100 ) ) );
			$values       = json_decode( $reward['values_json'] ?? '[]', true );
			if ( ! is_array( $values ) ) $values = [];

			$product_ids = $reward_type === 'product'
				? array_map( static fn( $v ) => (int) $v['id'], $values )
				: [];
			$cat_ids     = $reward_type === 'category_discount'
				? array_map( static fn( $v ) => (int) $v['id'], $values )
				: [];
			$attr_ids    = $reward_type === 'attribute_discount'
				? array_column( $values, 'id' )
				: [];

			foreach ( $cart->get_cart() as $key => $ci ) {
				$existing_promo = $ci[ self::CART_ITEM_PROMO_KEY ] ?? null;

				// Skip items marked for a DIFFERENT profile
				if ( $existing_promo !== null && (int) $existing_promo !== $profile_id ) continue;

				$pid = (int) ( $ci['product_id']  ?? 0 );
				$vid = (int) ( $ci['variation_id'] ?? 0 );

				// Check if this item matches reward criteria
				$matches = false;
				if ( $reward_type === 'product' && ( in_array( $pid, $product_ids, true ) || ( $vid && in_array( $vid, $product_ids, true ) ) ) ) {
					$matches = true;
				} elseif ( $reward_type === 'category_discount' && self::product_in_categories( $pid, $cat_ids ) ) {
					$matches = true;
				} elseif ( $reward_type === 'attribute_discount' && self::product_has_attribute_values( $pid, $attr_ids ) ) {
					$matches = true;
				}

				// Also price items that were explicitly added with this profile's promo key
				$already_this_profile = ( $existing_promo !== null && (int) $existing_promo === $profile_id );

				if ( ! $matches && ! $already_this_profile ) continue;

				$product = $ci['data'] ?? null;
				if ( ! $product || ! is_a( $product, 'WC_Product' ) ) continue;

				// For product-type rewards: enforce qty cap = multiplier (1 reward per earned set).
				// This prevents the exploit of increasing reward qty beyond what conditions allow.
				if ( $reward_type === 'product' ) {
					$max_qty     = max( 1, $multiplier );
					$current_qty = (int) ( $ci['quantity'] ?? 1 );
					if ( $current_qty > $max_qty ) {
						$cart->set_quantity( $key, $max_qty, false );
					}
				}

				$regular   = (float) $product->get_regular_price() ?: (float) $product->get_price();
				$new_price = max( 0, round( $regular * ( 1 - $discount_pct / 100 ), wc_get_price_decimals() ) );
				$product->set_price( $new_price );
				self::mark_promo_priced( $product );

				if ( ! $already_this_profile ) {
					$cart->cart_contents[ $key ][ self::CART_ITEM_PROMO_KEY ] = $profile_id;
				}
			}
		}
	}

	/**
	 * OR rewards: the customer receives exactly ONE reward.
	 *
	 *   - If they explicitly added a reward product (via the "Add" button), only
	 *     that product is discounted; every other reward is ignored and any
	 *     auto-marked items are reverted.
	 *   - Otherwise the first DISCOUNT reward (category/attribute) whose items are
	 *     in the cart is auto-applied. Product rewards stay as selectable choices.
	 */
	protected static function apply_rewards_or( \WC_Cart $cart, int $profile_id, array $rewards, int $multiplier ): void {
		$max_qty = max( 1, $multiplier );

		// 1. Customer's explicit choice, if any.
		$chosen_key = '';
		foreach ( $cart->get_cart() as $key => $ci ) {
			if ( (int) ( $ci[ self::CART_ITEM_PROMO_KEY ] ?? 0 ) === $profile_id && ! empty( $ci['smttool_promo_reward_explicit'] ) ) {
				$chosen_key = $key;
				break;
			}
		}

		// Revert any non-explicit (auto-marked) items for this profile so only one
		// reward is ever live at a time.
		foreach ( $cart->get_cart() as $key => $ci ) {
			if ( $key === $chosen_key ) continue;
			if ( (int) ( $ci[ self::CART_ITEM_PROMO_KEY ] ?? 0 ) === $profile_id && empty( $ci['smttool_promo_reward_explicit'] ) ) {
				unset( $cart->cart_contents[ $key ][ self::CART_ITEM_PROMO_KEY ] );
			}
		}

		if ( '' !== $chosen_key ) {
			$ci  = $cart->get_cart_item( $chosen_key );
			$pid = (int) ( $ci['product_id']  ?? 0 );
			$vid = (int) ( $ci['variation_id'] ?? 0 );

			$discount_pct = 100.0;
			foreach ( $rewards as $reward ) {
				if ( ( $reward['reward_type'] ?? 'product' ) !== 'product' ) continue;
				$values = json_decode( $reward['values_json'] ?? '[]', true );
				$ids    = is_array( $values ) ? array_map( static fn( $v ) => (int) ( $v['id'] ?? 0 ), $values ) : [];
				if ( in_array( $pid, $ids, true ) || ( $vid && in_array( $vid, $ids, true ) ) ) {
					$discount_pct = max( 0.0, min( 100.0, (float) ( $reward['discount_percent'] ?? 100 ) ) );
					break;
				}
			}

			if ( (int) ( $ci['quantity'] ?? 1 ) > $max_qty ) {
				$cart->set_quantity( $chosen_key, $max_qty, false );
			}

			$product = $ci['data'] ?? null;
			if ( $product instanceof WC_Product ) {
				$regular = (float) $product->get_regular_price() ?: (float) $product->get_price();
				$product->set_price( max( 0, round( $regular * ( 1 - $discount_pct / 100 ), wc_get_price_decimals() ) ) );
				self::mark_promo_priced( $product );
			}
			return;
		}

		// 2. No explicit choice → auto-apply the first matching discount reward.
		foreach ( $rewards as $reward ) {
			$type = $reward['reward_type'] ?? 'product';
			if ( 'product' === $type ) continue; // product rewards require a click

			$discount_pct = max( 0.0, min( 100.0, (float) ( $reward['discount_percent'] ?? 100 ) ) );
			$values       = json_decode( $reward['values_json'] ?? '[]', true );
			$values       = is_array( $values ) ? $values : [];
			$applied      = false;

			foreach ( $cart->get_cart() as $key => $ci ) {
				$cpid  = (int) ( $ci['product_id'] ?? 0 );
				$match = 'category_discount' === $type
					? self::product_in_categories( $cpid, array_map( static fn( $v ) => (int) ( $v['id'] ?? 0 ), $values ) )
					: self::product_has_attribute_values( $cpid, array_column( $values, 'id' ) );
				if ( ! $match ) continue;

				$product = $ci['data'] ?? null;
				if ( ! $product instanceof WC_Product ) continue;

				$regular = (float) $product->get_regular_price() ?: (float) $product->get_price();
				$product->set_price( max( 0, round( $regular * ( 1 - $discount_pct / 100 ), wc_get_price_decimals() ) ) );
				self::mark_promo_priced( $product );
				$cart->cart_contents[ $key ][ self::CART_ITEM_PROMO_KEY ] = $profile_id;
				$applied = true;
			}

			if ( $applied ) return; // only one reward under OR
		}
	}

	/* ------------------------------------------------------------------
	 * Hook: cap reward qty when user manually changes quantity in cart
	 *
	 * woocommerce_after_cart_item_quantity_update fires AFTER WC has already
	 * applied the new qty to the cart. We reduce it back if it exceeds the
	 * multiplier-based cap.
	 * ------------------------------------------------------------------ */

	public static function handle_reward_qty_cap( string $cart_item_key, int $quantity, int $old_quantity ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) return;

		$cart      = WC()->cart;
		$cart_item = $cart->get_cart_item( $cart_item_key );

		if ( ! $cart_item || empty( $cart_item[ self::CART_ITEM_PROMO_KEY ] ) ) return;

		$profile_id = (int) $cart_item[ self::CART_ITEM_PROMO_KEY ];
		$profile    = self::get_profile( $profile_id );
		if ( ! $profile ) return;
		$conditions = self::get_profile_conditions( $profile_id );

		// Non-reward items for this profile
		$non_reward_items = array_filter(
			$cart->get_cart(),
			static fn( $ci ) => empty( $ci[ self::CART_ITEM_PROMO_KEY ] ) || (int) $ci[ self::CART_ITEM_PROMO_KEY ] !== $profile_id
		);

		$multiplier = self::get_profile_multiplier( $profile, $conditions, $non_reward_items );
		$max_qty    = max( 1, $multiplier );

		if ( (int) $quantity > $max_qty ) {
			$cart->set_quantity( $cart_item_key, $max_qty, false );
		}
	}

	/* ------------------------------------------------------------------
	 * Remove stale promo-added items from session (page-load safety net)
	 * ------------------------------------------------------------------ */

	public static function sync_promo_cart_items( \WC_Cart $cart ): void {
		$profile_condition_cache = [];
		$mutated                 = false;

		foreach ( $cart->get_cart() as $key => $ci ) {
			if ( empty( $ci[ self::CART_ITEM_PROMO_KEY ] ) ) continue;
			$profile_id = (int) $ci[ self::CART_ITEM_PROMO_KEY ];

			if ( ! isset( $profile_condition_cache[ $profile_id ] ) ) {
				$profile     = self::get_profile( $profile_id );
				$conditions  = self::get_profile_conditions( $profile_id );
				// Evaluate conditions excluding ALL reward items of this profile —
				// same filtering as process_cart_promos(). Excluding only the
				// current item would let a second reward item of the same profile
				// satisfy its own condition and keep the promo alive.
				$other_items = array_filter(
					$cart->get_cart(),
					static fn( $item ) => empty( $item[ self::CART_ITEM_PROMO_KEY ] )
						|| (int) $item[ self::CART_ITEM_PROMO_KEY ] !== $profile_id
				);
				$profile_condition_cache[ $profile_id ] = $profile
					? self::evaluate_conditions( $conditions, $other_items, $profile )
					: false;
			}

			if ( ! $profile_condition_cache[ $profile_id ] ) {
				if ( ! empty( $ci['smttool_promo_reward_explicit'] ) ) {
					$cart->remove_cart_item( $key );
				} else {
					unset( $cart->cart_contents[ $key ][ self::CART_ITEM_PROMO_KEY ] );
				}
				$mutated = true;
			}
		}

		// Persist mutations made during cart_loaded_from_session — without this
		// the cart session is read back unchanged on the next request.
		if ( $mutated && method_exists( $cart, 'set_session' ) ) {
			$cart->set_session();
		}
	}

	/* ------------------------------------------------------------------
	 * Cart / Checkout promo notices
	 * ------------------------------------------------------------------ */

	/**
	 * Build the inner HTML for all promo notice blocks (without the wrapper).
	 * Extracted so both render_cart_promo_info() and add_promo_notice_fragment()
	 * can reuse the same logic.
	 */
    // build_notices_html() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/**
	 * Render the promo notices wrapper (always present so WC fragments can replace it).
	 */
    // render_cart_promo_info() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/**
	 * WC cart fragment: replaces .smt-promo-notices-wrapper on every cart AJAX update.
	 */
    // add_promo_notice_fragment() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/* ------------------------------------------------------------------
	 * Single product promo info
	 * ------------------------------------------------------------------ */

    // render_product_promo_info() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/**
	 * Get all relevant product IDs for a product (parent + variations for variable).
	 */
	protected static function get_product_id_family( int $pid ): array {
		$ids     = [ $pid ];
		$product = wc_get_product( $pid );
		if ( ! $product ) return $ids;

		$has_enum      = class_exists( 'Automattic\\WooCommerce\\Enums\\ProductType' );
		$variable_type = $has_enum ? Automattic\WooCommerce\Enums\ProductType::VARIABLE  : 'variable';
		$variation_t   = $has_enum ? Automattic\WooCommerce\Enums\ProductType::VARIATION : 'variation';

		if ( $product->is_type( $variable_type ) ) {
			$variation_ids = $product->get_children();
			foreach ( $variation_ids as $vid ) {
				$ids[] = (int) $vid;
			}
		} elseif ( $product->is_type( $variation_t ) ) {
			$parent_id = $product->get_parent_id();
			if ( $parent_id ) $ids[] = (int) $parent_id;
		}

		return array_unique( $ids );
	}

	protected static function product_in_any_condition( int $pid, array $conditions ): bool {
		// Intersection model: a product participates only when it matches EVERY
		// condition (e.g. both attribute "Фарба" AND category "Nook").
		if ( empty( $conditions ) ) return false;
		foreach ( $conditions as $condition ) {
			if ( ! self::product_matches_condition( $pid, 0, $condition ) ) return false;
		}
		return true;
	}

	protected static function product_in_any_reward( int $pid, array $rewards ): bool {
		foreach ( $rewards as $reward ) {
			$rtype  = $reward['reward_type'] ?? 'product';
			$values = json_decode( $reward['values_json'] ?? '[]', true );
			if ( ! is_array( $values ) ) continue;

			if ( $rtype === 'product' ) {
				$ids = array_map( static fn( $v ) => (int) $v['id'], $values );
				if ( in_array( $pid, $ids, true ) ) return true;
			} elseif ( $rtype === 'category_discount' ) {
				$cat_ids = array_map( static fn( $v ) => (int) $v['id'], $values );
				if ( self::product_in_categories( $pid, $cat_ids ) ) return true;
			} elseif ( $rtype === 'attribute_discount' ) {
				$attr_ids = array_column( $values, 'id' );
				if ( self::product_has_attribute_values( $pid, $attr_ids ) ) return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------
	 * Build promo HTML block
	 *
	 * $multiplier - how many reward sets the user has earned (0 = conditions not met).
	 * When $conditions_met && context === 'cart' and all product rewards are already
	 * in cart, returns '' so the notice block disappears cleanly.
	 * ------------------------------------------------------------------ */

	protected static function build_promo_block(
		array $profile,
		array $conditions,
		array $rewards,
		bool $conditions_met,
		string $context,
		int $multiplier = 1
	): string {
		$cart_items = ( $context === 'cart' && WC()->cart ) ? WC()->cart->get_cart() : [];
		$profile_id = (int) $profile['id'];

		// Cart context: hide when conditions are met and no product reward still needs adding
		if ( $conditions_met && $context === 'cart' ) {
			$has_product_rewards       = false;
			$all_product_rewards_added = true;

			foreach ( $rewards as $reward ) {
				if ( $reward['reward_type'] !== 'product' ) continue;
				$has_product_rewards = true;
				$rw_values           = json_decode( $reward['values_json'] ?? '[]', true );
				if ( ! is_array( $rw_values ) ) continue;

				foreach ( $rw_values as $rv ) {
					$reward_pid = (int) $rv['id'];
					$found      = false;
					foreach ( $cart_items as $ci ) {
						if ( self::cart_item_matches_product_id( $ci, $reward_pid )
							&& ! empty( $ci[ self::CART_ITEM_PROMO_KEY ] )
							&& (int) $ci[ self::CART_ITEM_PROMO_KEY ] === $profile_id
						) {
							$found = true;
							break;
						}
					}
					if ( ! $found ) {
						$all_product_rewards_added = false;
						break 2;
					}
				}
			}

			// No product rewards (only category/attribute discounts) - applied automatically, hide block
			// All product rewards already in cart - hide block
			if ( ! $has_product_rewards || $all_product_rewards_added ) {
				return '';
			}
		}

		ob_start();
		$icon = $conditions_met ? '🎉' : '🎁';
		?>
		<div class="smt-promo-block<?php echo $conditions_met ? ' smt-promo-active' : ''; ?>">
			<div class="smt-promo-header">
				<span class="smt-promo-icon"><?php echo esc_html( $icon ); ?></span>
				<span class="smt-promo-title"><?php echo esc_html( $profile['title'] ); ?></span>
			</div>

			<?php if ( ! empty( $conditions ) && ( ! $conditions_met || $context === 'product' ) ) : ?>
				<div class="smt-promo-conditions-row">
					<span class="smt-promo-label"><?php esc_html_e( 'Buy:', 'smt-toolkit' ); ?></span>
					<span class="smt-promo-desc">
						<?php
						if ( $context === 'product' ) {
							echo self::describe_product_buy_requirements_html( $profile, $conditions ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						} else {
							echo self::describe_conditions_intersection_html( $conditions ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						}
						?>
					</span>
				</div>
			<?php endif; ?>

			<div class="smt-promo-rewards-row">
				<span class="smt-promo-label"><?php esc_html_e( 'Get:', 'smt-toolkit' ); ?></span>
				<span class="smt-promo-desc">
					<?php
					$reward_descs = array_map( [ __CLASS__, 'describe_reward_html' ], $rewards );
					echo implode( ', ', $reward_descs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
				</span>
			</div>

			<?php if ( $conditions_met && $context === 'cart' ) : ?>
				<div class="smt-promo-actions">
					<?php foreach ( $rewards as $reward ) :
						if ( $reward['reward_type'] !== 'product' ) continue;
						$rw_values    = json_decode( $reward['values_json'] ?? '[]', true );
						if ( ! is_array( $rw_values ) ) continue;
						$discount_pct = max( 0.0, min( 100.0, (float) ( $reward['discount_percent'] ?? 100 ) ) );

						foreach ( $rw_values as $rv ) :
							$reward_pid = (int) $rv['id'];

							// Count how many of this reward product are already in cart for this profile
							$cart_reward_qty = 0;
							foreach ( $cart_items as $ci ) {
								if ( self::cart_item_matches_product_id( $ci, $reward_pid )
									&& ! empty( $ci[ self::CART_ITEM_PROMO_KEY ] )
									&& (int) $ci[ self::CART_ITEM_PROMO_KEY ] === $profile_id
								) {
									$cart_reward_qty += (int) ( $ci['quantity'] ?? 1 );
								}
							}

							$max_reward_qty = max( 1, $multiplier );

							if ( $cart_reward_qty >= $max_reward_qty ) : ?>
								<span class="smt-promo-reward-added">✓ <?php echo esc_html( $rv['label'] ?? '' ); ?> <?php esc_html_e( 'added', 'smt-toolkit' ); ?></span>
							<?php else :
									if ( $discount_pct >= 100 ) {
									$label = esc_html__( 'Add for free', 'smt-toolkit' );
								} else {
									/* translators: %s: discount percentage value */
									$label = sprintf( esc_html__( 'Add at %s%% off', 'smt-toolkit' ), number_format_i18n( $discount_pct ) );
								}
								?>
								<button class="button smt-promo-add-reward"
									data-product-id="<?php echo esc_attr( $reward_pid ); ?>"
									data-profile-id="<?php echo esc_attr( $profile_id ); ?>">
									<?php echo esc_html( $label ); ?>
								</button>
							<?php endif;
						endforeach;
					endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ------------------------------------------------------------------
	 * Cart/checkout promo blocks (progress-aware, low-noise)
	 * ------------------------------------------------------------------ */

	/**
	 * Case 1 — conditions fully met. Prompts the customer to add each product
	 * reward that is not yet in the cart. Returns '' when nothing is pending
	 * (all rewards already added, or the promo only grants auto-applied
	 * category/attribute discounts) so the block disappears cleanly.
	 */
	protected static function build_promo_cart_complete_block( array $profile, array $rewards, int $multiplier ): string {
		$profile_id     = (int) $profile['id'];
		$cart_items     = WC()->cart ? WC()->cart->get_cart() : [];
		$max_reward_qty = max( 1, $multiplier );
		$is_or          = ( ( $profile['reward_logic'] ?? 'and' ) === 'or' );

		// OR: exactly one reward. Once the customer has chosen one, there is
		// nothing more to prompt — hide the block entirely.
		if ( $is_or && WC()->cart && self::profile_has_rewards_in_cart( WC()->cart, $profile_id ) ) {
			return '';
		}

		$buttons = [];
		foreach ( $rewards as $reward ) {
			if ( ( $reward['reward_type'] ?? 'product' ) !== 'product' ) {
				continue;
			}
			$rw_values = json_decode( $reward['values_json'] ?? '[]', true );
			if ( ! is_array( $rw_values ) ) {
				continue;
			}
			$discount_pct = max( 0.0, min( 100.0, (float) ( $reward['discount_percent'] ?? 100 ) ) );

			foreach ( $rw_values as $rv ) {
				$reward_pid = (int) ( $rv['id'] ?? 0 );
				if ( ! $reward_pid ) {
					continue;
				}

				$cart_reward_qty = 0;
				foreach ( $cart_items as $ci ) {
					if ( self::cart_item_matches_product_id( $ci, $reward_pid )
						&& ! empty( $ci[ self::CART_ITEM_PROMO_KEY ] )
						&& (int) $ci[ self::CART_ITEM_PROMO_KEY ] === $profile_id
					) {
						$cart_reward_qty += (int) ( $ci['quantity'] ?? 1 );
					}
				}
				if ( $cart_reward_qty >= $max_reward_qty ) {
					continue; // already in cart — nothing to prompt.
				}

				$buttons[] = [
					'pid'   => $reward_pid,
					'label' => $discount_pct >= 100
						? __( 'Add for free', 'smt-toolkit' )
						/* translators: %s: discount percentage value */
						: sprintf( __( 'Add at %s%% off', 'smt-toolkit' ), number_format_i18n( $discount_pct ) ),
				];
			}
		}

		if ( empty( $buttons ) ) {
			return '';
		}

		ob_start();
		?>
		<div class="smt-promo-block smt-promo-active">
			<div class="smt-promo-header">
				<span class="smt-promo-icon">🎉</span>
				<span class="smt-promo-title"><?php echo esc_html( $profile['title'] ); ?></span>
			</div>
			<p class="smt-promo-status">
				<?php
				echo $is_or && count( $buttons ) > 1
					? esc_html__( 'Promo conditions met — choose one reward to add to the cart.', 'smt-toolkit' )
					: esc_html__( 'Promo conditions met — add your reward to the cart.', 'smt-toolkit' );
				?>
			</p>
			<div class="smt-promo-actions">
				<?php foreach ( $buttons as $btn ) : ?>
					<button class="button smt-promo-add-reward"
						data-product-id="<?php echo esc_attr( $btn['pid'] ); ?>"
						data-profile-id="<?php echo esc_attr( $profile_id ); ?>">
						<?php echo esc_html( $btn['label'] ); ?>
					</button>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Case 2 — conditions partially met. Tells the customer how many more
	 * qualifying items unlock the reward, and what they will get.
	 */
	protected static function build_promo_cart_partial_block( array $profile, array $conditions, array $rewards, array $progress ): string {
		$remaining = (float) ( $progress['remaining'] ?? 0 );
		if ( $remaining <= 0 ) {
			return '';
		}

		if ( ( $progress['type'] ?? 'qty' ) === 'sum' ) {
			$money   = function_exists( 'wc_price' ) ? wp_strip_all_tags( wc_price( $remaining ) ) : (string) $remaining;
			/* translators: %s: remaining cart amount (e.g. "150,00 ₴") to unlock the promo. */
			$status  = sprintf( __( 'Add %s more to unlock this promo.', 'smt-toolkit' ), $money );
		} else {
			$count   = max( 1, (int) ceil( $remaining ) );
			/* translators: %d: number of additional qualifying items still needed. */
			$template = _n(
				'Add %d more item to unlock this promo.',
				'Add %d more items to unlock this promo.',
				$count,
				'smt-toolkit'
			);
			$status  = sprintf( $template, $count );
		}

		ob_start();
		?>
		<div class="smt-promo-block">
			<div class="smt-promo-header">
				<span class="smt-promo-icon">🎁</span>
				<span class="smt-promo-title"><?php echo esc_html( $profile['title'] ); ?></span>
			</div>
			<p class="smt-promo-status"><?php echo esc_html( $status ); ?></p>
			<div class="smt-promo-conditions-row">
				<span class="smt-promo-label"><?php esc_html_e( 'Buy:', 'smt-toolkit' ); ?></span>
				<span class="smt-promo-desc">
					<?php
					echo self::describe_conditions_intersection_html( $conditions ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
				</span>
			</div>
			<div class="smt-promo-rewards-row">
				<span class="smt-promo-label"><?php esc_html_e( 'Get:', 'smt-toolkit' ); ?></span>
				<span class="smt-promo-desc">
					<?php
					$reward_descs = array_map( [ __CLASS__, 'describe_reward_html' ], $rewards );
					echo implode( ', ', $reward_descs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					?>
				</span>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ------------------------------------------------------------------
	 * Human-readable descriptions
	 * ------------------------------------------------------------------ */

	/**
	 * Profile-level quantity or amount required to unlock one reward set.
	 */
    // describe_profile_requirement_html() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/**
	 * Natural-language Buy description shown on single product pages.
	 */
    // describe_product_buy_requirements_html() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/**
	 * Conditions are AND-combined by the promo engine. Present multiple facets
	 * as one refined set ("Any of A with B") instead of two loose choices.
	 */
    // describe_conditions_intersection_html() is provided by SMTTOOL_Discounts_Promo_Presentation.

    // describe_condition() is provided by SMTTOOL_Discounts_Promo_Presentation.

    // describe_reward() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/**
	 * Return the clean display name from a value object.
	 * Stored `name` field is preferred (set when admin selects a product).
	 * Falls back to stripping "(#ID)" and "[SKU]" patterns from `label`.
	 */
    // clean_item_name() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/**
	 * HTML version of describe_condition - product names are linked to their shop pages.
	 * Safe to output without esc_html(); all values are escaped internally.
	 */
    // describe_condition_html() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/**
	 * HTML version of describe_reward - product names are linked to their shop pages.
	 * Safe to output without esc_html(); all values are escaped internally.
	 */
    // describe_reward_html() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/* ------------------------------------------------------------------
	 * Badge rendering (action hooks - works for ALL products, not just sale)
	 * ------------------------------------------------------------------ */

	/**
	 * Contributes the promo badge to the unified smttool_product_badges filter.
	 * On single product pages checks the parent + all variation IDs; in loops
	 * checks only the current product ID.
	 *
	 * @param string[]   $badges  Accumulating badge HTML strings.
	 * @param WC_Product $product Current product.
	 * @return string[]
	 */
    // collect_promo_badge() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/** Request-scope memo: badge HTML per product id (catalog loops call this once per card). */
	protected static array $badge_html_by_pid = [];

    // build_promo_badge_html() is provided by SMTTOOL_Discounts_Promo_Presentation.

    // render_badge_span() is provided by SMTTOOL_Discounts_Promo_Presentation.

	/* ------------------------------------------------------------------
	 * AJAX: add reward product to cart
	 * ------------------------------------------------------------------ */

	public static function ajax_add_reward_product(): void {
		check_ajax_referer( 'smttool_promo_nonce', 'nonce' );

		$product_id = absint( $_POST['product_id'] ?? 0 );
		$profile_id = absint( $_POST['profile_id'] ?? 0 );

		if ( ! $product_id || ! $profile_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid parameters.', 'smt-toolkit' ) ] );
			return;
		}

		$profile = self::get_profile( $profile_id );
		$today = current_time( 'Y-m-d' );
		if ( ! $profile || ! $profile['enabled']
			|| ( ! empty( $profile['date_start'] ) && $profile['date_start'] > $today )
			|| ( ! empty( $profile['date_end'] ) && $profile['date_end'] < $today ) ) {
			wp_send_json_error( [ 'message' => __( 'Promo not found.', 'smt-toolkit' ) ] );
			return;
		}

		$allowed_reward_ids = [];
		foreach ( self::get_profile_rewards( $profile_id ) as $reward ) {
			if ( ( $reward['reward_type'] ?? 'product' ) !== 'product' ) {
				continue;
			}

			$values = json_decode( $reward['values_json'] ?? '[]', true );
			if ( ! is_array( $values ) ) {
				continue;
			}

			foreach ( $values as $value ) {
				$reward_product_id = absint( $value['id'] ?? 0 );
				if ( $reward_product_id ) {
					$allowed_reward_ids[ $reward_product_id ] = true;
				}
			}
		}

		if ( empty( $allowed_reward_ids[ $product_id ] ) ) {
			wp_send_json_error( [ 'message' => __( 'This product is not available as a promo reward.', 'smt-toolkit' ) ] );
			return;
		}

		// --- Security: verify conditions are still met right now ---
		$conditions = self::get_profile_conditions( $profile_id );

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			wp_send_json_error( [ 'message' => __( 'Cart not available.', 'smt-toolkit' ) ] );
			return;
		}
		$cart_items = WC()->cart->get_cart();

		$non_reward_items = array_filter(
			$cart_items,
			static fn( $ci ) => empty( $ci[ self::CART_ITEM_PROMO_KEY ] ) || (int) $ci[ self::CART_ITEM_PROMO_KEY ] !== $profile_id
		);

		$multiplier = self::get_profile_multiplier( $profile, $conditions, $non_reward_items );

		if ( $multiplier <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Promo conditions are no longer met.', 'smt-toolkit' ) ] );
			return;
		}

		// --- OR rewards: only one reward allowed. Refuse a second, different one. ---
		if ( ( $profile['reward_logic'] ?? 'and' ) === 'or' ) {
			foreach ( $cart_items as $ci ) {
				if ( ! empty( $ci['smttool_promo_reward_explicit'] )
					&& (int) ( $ci[ self::CART_ITEM_PROMO_KEY ] ?? 0 ) === $profile_id
					&& ! self::cart_item_matches_product_id( $ci, $product_id )
				) {
					wp_send_json_error( [ 'message' => __( 'This promo grants only one reward. Remove the current one first.', 'smt-toolkit' ) ] );
					return;
				}
			}
		}

		// --- Security: check how many reward items are already in cart for this profile ---
		$current_reward_qty = 0;
		foreach ( $cart_items as $ci ) {
			if ( self::cart_item_matches_product_id( $ci, $product_id )
				&& ! empty( $ci[ self::CART_ITEM_PROMO_KEY ] )
				&& (int) $ci[ self::CART_ITEM_PROMO_KEY ] === $profile_id
			) {
				$current_reward_qty += (int) ( $ci['quantity'] ?? 1 );
			}
		}

		if ( $current_reward_qty >= $multiplier ) {
			wp_send_json_error( [ 'message' => __( 'Maximum reward quantity already in cart.', 'smt-toolkit' ) ] );
			return;
		}

		// Stock / purchasability gate — UI hides unavailable rewards, but a
		// crafted POST could bypass it.
		$reward_product = wc_get_product( $product_id );
		if ( ! $reward_product || ! $reward_product->is_purchasable() || ! $reward_product->is_in_stock() ) {
			wp_send_json_error( [ 'message' => __( 'Reward product is currently unavailable.', 'smt-toolkit' ) ] );
			return;
		}

		$add_product_id = $product_id;
		$variation_id   = 0;
		$variation      = [];

		if ( $reward_product->is_type( 'variation' ) ) {
			$variation_id   = $product_id;
			$add_product_id = (int) $reward_product->get_parent_id();
			$variation      = $reward_product->get_variation_attributes();
		}

		$cart_item_key = WC()->cart->add_to_cart( $add_product_id, 1, $variation_id, $variation, [
			self::CART_ITEM_PROMO_KEY       => $profile_id,
			'smttool_promo_reward_explicit' => true,  // marks this as "added via button" -> remove when promo ends
		] );

		if ( ! $cart_item_key ) {
			wp_send_json_error( [ 'message' => __( 'Could not add product to cart.', 'smt-toolkit' ) ] );
			return;
		}

		WC()->cart->calculate_totals();
		wp_send_json_success( [ 'cart_count' => WC()->cart->get_cart_contents_count() ] );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	protected static function product_in_categories( int $product_id, array $cat_ids ): bool {
		if ( ! $product_id || empty( $cat_ids ) ) return false;
		$cat_ids      = array_values( array_filter( array_map( 'absint', $cat_ids ) ) );
		$product_cats = self::product_category_ids_with_ancestors( $product_id );
		return ! empty( array_intersect( $product_cats, $cat_ids ) );
	}

	protected static function product_category_ids_with_ancestors( int $product_id ): array {
		static $cache = [];

		$product_id = absint( $product_id );
		if ( ! $product_id ) {
			return [];
		}

		if ( array_key_exists( $product_id, $cache ) ) {
			return $cache[ $product_id ];
		}

		$term_source_id = $product_id;
		$product        = wc_get_product( $product_id );
		if ( $product instanceof WC_Product && $product->is_type( 'variation' ) && $product->get_parent_id() ) {
			$term_source_id = (int) $product->get_parent_id();
		}

		$direct_terms = wc_get_product_term_ids( $term_source_id, 'product_cat' );
		$direct_terms = is_array( $direct_terms ) ? array_filter( array_map( 'absint', $direct_terms ) ) : [];
		$all_terms    = $direct_terms;

		foreach ( $direct_terms as $term_id ) {
			$ancestors = get_ancestors( $term_id, 'product_cat' );
			if ( is_array( $ancestors ) && ! empty( $ancestors ) ) {
				$all_terms = array_merge( $all_terms, array_map( 'absint', $ancestors ) );
			}
		}

		$cache[ $product_id ] = array_values( array_unique( array_filter( $all_terms ) ) );
		return $cache[ $product_id ];
	}

	protected static function product_has_attribute_values( int $product_id, array $attr_ids ): bool {
		if ( ! $product_id || empty( $attr_ids ) ) return false;
		$grouped = [];
		foreach ( $attr_ids as $attr_id ) {
			if ( strpos( (string) $attr_id, ':' ) !== false ) {
				[ $tax, $term_id ] = explode( ':', (string) $attr_id, 2 );
				$grouped[ $tax ][] = (int) $term_id;
			}
		}
		foreach ( $grouped as $taxonomy => $term_ids ) {
			$product_terms = array_map( 'intval', wc_get_product_term_ids( $product_id, $taxonomy ) );
			if ( ! empty( array_intersect( $product_terms, $term_ids ) ) ) return true;
		}
		return false;
	}
}
