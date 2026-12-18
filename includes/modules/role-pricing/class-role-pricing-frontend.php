<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * SMTTOOL_Role_Pricing_Frontend
 *
 * Hooks:
 *  - woocommerce_product_get_price            -> simple product price
 *  - woocommerce_product_get_sale_price       -> sets the "sale" price slot
 *  - woocommerce_variation_prices             -> variable product price range cache
 *  - woocommerce_product_variation_get_price  -> single variation price
 *  - woocommerce_cart_item_price              -> cart line display
 *  - woocommerce_before_calculate_totals      -> apply role price to cart items
 *  - woocommerce_coupon_is_valid              -> disable coupons for role
 */
class SMTTOOL_Role_Pricing_Frontend {

	/** Cached active config for current request */
	private static $config_cache = null;
	private static $config_loaded = false;
	private static $variation_role_price_cache = [];

	public static function init(): void {

		// Only for logged-in users (checked lazily inside each hook)
		add_filter( 'woocommerce_product_get_price',             [ __CLASS__, 'filter_price' ], 20, 2 );
		add_filter( 'woocommerce_product_get_sale_price',        [ __CLASS__, 'filter_sale_price' ], 20, 2 );
		add_filter( 'woocommerce_product_variation_get_price',   [ __CLASS__, 'filter_price' ], 20, 2 );
		add_filter( 'woocommerce_product_variation_get_sale_price', [ __CLASS__, 'filter_sale_price' ], 20, 2 );

		// Variable product price range (needed for "From: X" display)
		add_filter( 'woocommerce_variation_prices',              [ __CLASS__, 'filter_variation_prices' ], 20, 3 );

		// Cart: apply role price to cart totals
		add_action( 'woocommerce_before_calculate_totals',       [ __CLASS__, 'apply_cart_prices' ], 20 );

		// Coupons
		add_filter( 'woocommerce_coupon_is_valid',               [ __CLASS__, 'maybe_disable_coupon' ], 20, 2 );

		// Hide sale badge for users with role price
		add_filter( 'woocommerce_product_is_on_sale',            [ __CLASS__, 'filter_is_on_sale' ], 20, 2 );

		// The active config depends on the current user — drop the request
		// memo if the user changes mid-request (e.g. social login sets the
		// session in the same request that renders the redirect target).
		add_action( 'set_current_user', [ __CLASS__, 'reset_config_cache' ] );
	}

	public static function reset_config_cache(): void {
		self::$config_loaded              = false;
		self::$config_cache               = null;
		self::$variation_role_price_cache = [];
	}

	/**
	 * Promo pricing may bypass role pricing only in "use lower price" mode.
	 * In "role price always wins" mode, promo and discount prices must not
	 * override the configured role price.
	 */
	private static function promo_price_wins( $product, array $config ): bool {
		return ( $config['priority'] ?? 'role' ) !== 'role'
			&& $product instanceof WC_Product
			&& (bool) $product->get_meta( '_smttool_promo_priced' );
	}

	/* ---------------------------------------------------------------
	 * CONFIG ACCESSOR
	 * ------------------------------------------------------------- */

	private static function get_config(): ?array {

		if ( ! self::$config_loaded ) {
			self::$config_loaded = true;
			self::$config_cache  = SMTTOOL_Role_Pricing_Engine::get_active_role_config();
		}

		return self::$config_cache;
	}

	/* ---------------------------------------------------------------
	 * SIMPLE / VARIATION PRICE FILTER
	 * ------------------------------------------------------------- */

	public static function filter_price( $price, $product ) {

		$config = self::get_config();
		if ( ! $config ) {
			return $price;
		}

		if ( self::promo_price_wins( $product, $config ) ) {
			return $price;
		}

		$id         = $product->get_id();
		$role_price = SMTTOOL_Role_Pricing_Engine::calculate( $id, $config );

		if ( $role_price === null ) {
			return $price;
		}

		// Role price exists - resolve against current price (which may include discount)
		$current = (float) $price;

		return (string) SMTTOOL_Role_Pricing_Engine::resolve_priority( $role_price, $current > 0 ? $current : $role_price, $config );
	}

	/**
	 * Sale price: mirrors the filtered price so WC shows the strikethrough display.
	 */
	public static function filter_sale_price( $sale_price, $product ) {

		$config = self::get_config();
		if ( ! $config ) {
			return $sale_price;
		}

		if ( self::promo_price_wins( $product, $config ) ) {
			return $sale_price;
		}

		$id         = $product->get_id();
		$role_price = SMTTOOL_Role_Pricing_Engine::calculate( $id, $config );

		if ( $role_price === null ) {
			return $sale_price;
		}

		$regular = (float) $product->get_regular_price();
		$current = (float) $sale_price;

		if ( $current <= 0 ) {
			$current = $regular > 0 ? $regular : $role_price;
		}

		$final = SMTTOOL_Role_Pricing_Engine::resolve_priority( $role_price, $current, $config );

		// Only show as sale (strikethrough) if the final winning price is lower than regular.
		if ( $regular > 0 && $final < $regular ) {
			return (string) $final;
		}

		return $sale_price;
	}

	/* ---------------------------------------------------------------
	 * VARIABLE PRODUCT PRICE RANGE
	 * ------------------------------------------------------------- */

	public static function filter_variation_prices( array $prices, $product, bool $for_display ): array {

		$config = self::get_config();
		if ( ! $config ) {
			return $prices;
		}

		foreach ( $prices['price'] ?? [] as $variation_id => $price ) {

			$variation_id = (int) $variation_id;
			$role_price   = self::get_cached_variation_role_price( $variation_id, $config );

			if ( $role_price === null ) {
				continue;
			}

			$current = (float) $price;
			$current = $current > 0 ? $current : $role_price;
			$regular = (float) ( $prices['regular_price'][ $variation_id ] ?? 0 );
			$final   = SMTTOOL_Role_Pricing_Engine::resolve_priority( $role_price, $current, $config );

			$prices['price'][ $variation_id ] = (string) $final;

			if ( isset( $prices['sale_price'][ $variation_id ] ) ) {
				if ( $regular > 0 && $final < $regular ) {
					$prices['sale_price'][ $variation_id ] = (string) $final;
				} else {
					$prices['sale_price'][ $variation_id ] = '';
				}
			}
		}

		return $prices;
	}

	private static function get_cached_variation_role_price( int $variation_id, array $config ): ?float {

		if ( array_key_exists( $variation_id, self::$variation_role_price_cache ) ) {
			return self::$variation_role_price_cache[ $variation_id ];
		}

		self::$variation_role_price_cache[ $variation_id ] = SMTTOOL_Role_Pricing_Engine::calculate( $variation_id, $config );

		return self::$variation_role_price_cache[ $variation_id ];
	}

	/* ---------------------------------------------------------------
	 * CART PRICES
	 * ------------------------------------------------------------- */

	public static function apply_cart_prices( $cart ): void {

		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		$config = self::get_config();
		if ( ! $config ) {
			return;
		}

		foreach ( $cart->get_cart() as $cart_item ) {

			/** @var WC_Product $product */
			$product = $cart_item['data'];

			// Promo rewards keep their promo price only in "use lower price"
			// mode. In "role price always wins" mode they are re-priced too.
			if (
				( $config['priority'] ?? 'role' ) !== 'role'
				&& ( ! empty( $cart_item['smttool_promo_reward'] ) || self::promo_price_wins( $product, $config ) )
			) {
				continue;
			}

			$id         = $product->get_id();
			$role_price = SMTTOOL_Role_Pricing_Engine::calculate( $id, $config );

			if ( $role_price === null ) {
				continue;
			}

			$current = (float) $product->get_price();
			$final   = SMTTOOL_Role_Pricing_Engine::resolve_priority( $role_price, $current > 0 ? $current : $role_price, $config );

			$product->set_price( $final );
		}
	}

	/* ---------------------------------------------------------------
	 * COUPON GATE
	 * ------------------------------------------------------------- */

	/**
	 * @param bool       $valid
	 * @param WC_Coupon  $coupon
	 */
	public static function maybe_disable_coupon( bool $valid, $coupon ): bool {

		if ( ! $valid ) {
			return $valid;
		}

		$config = self::get_config();
		if ( ! $config ) {
			return $valid;
		}

		if ( ! empty( $config['disable_coupons'] ) ) {
			throw new Exception(
				sprintf(
					// translators: %s: role label (e.g. "Wholesale Customer")
					esc_html__( 'Coupons are not available for your account type (%s).', 'smt-toolkit' ),
					esc_html( $config['label'] ?? '' )
				)
			);
		}

		return $valid;
	}

	/* ---------------------------------------------------------------
	 * SALE BADGE
	 * ------------------------------------------------------------- */

	/**
	 * Hide "Sale!" badge for users who have a role price.
	 * If the user has an active role config, we consider the product
     * not "on sale" in the WC sense - the role price replaces it.
	 *
	 * @param bool       $is_on_sale
	 * @param WC_Product $product
	 */
	public static function filter_is_on_sale( bool $is_on_sale, $product ): bool {

		if ( ! $is_on_sale ) {
			return $is_on_sale;
		}

		$config = self::get_config();
		if ( ! $config ) {
			return $is_on_sale;
		}

		// Check if this product has a role price (percent always applies, fixed only if set)
		$role_price = SMTTOOL_Role_Pricing_Engine::calculate( $product->get_id(), $config );

		if ( $role_price !== null ) {
			return false; // hide sale badge - role price takes over
		}

		return $is_on_sale;
	}

}
