<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * SMTTOOL_Role_Pricing_Engine
 *
 * Core price resolution logic. No hooks here - only pure calculation.
 *
 * Storage:
 *   Option  : smttool_role_pricing_roles  -> array of role configs
 *   Postmeta: _smttool_rp_{role_key}_price -> fixed price per product/variation
 */
class SMTTOOL_Role_Pricing_Engine {

	const META_PREFIX = '_smttool_rp_';

	/* ---------------------------------------------------------------
	 * CONFIG HELPERS
	 * ------------------------------------------------------------- */

	/**
	 * Return all configured role configs (from option).
	 * Request-scoped caching is handled by SMTTOOL_Data_Provider.
	 */
	public static function get_roles_config(): array {
		return SMTTOOL_Data_Provider::get_role_pricing_roles();
	}

	/**
	 * Persist updated configs and invalidate the data-provider cache.
	 */
	public static function save_roles_config( array $configs ): bool {
		return SMTTOOL_Data_Provider::update_role_pricing_roles( $configs );
	}

	/**
	 * Return config for a single role key. Null if not configured.
	 */
	public static function get_role_config( string $key ): ?array {
		$all = self::get_roles_config();
		return $all[ $key ] ?? null;
	}

	/**
	 * Return all WP roles available in the system.
	 */
	public static function get_wp_roles(): array {

		global $wp_roles;

		if ( ! isset( $wp_roles ) ) {
			$wp_roles = new WP_Roles();
		}

		$out = [];
		foreach ( $wp_roles->roles as $key => $role ) {
			$out[ $key ] = translate_user_role( $role['name'] );
		}

		return $out;
	}

	/* ---------------------------------------------------------------
	 * USER ROLE DETECTION
	 * ------------------------------------------------------------- */

	/**
	 * Return the first role key from the current user that has a config.
	 * Returns null if guest or no matching config.
	 */
	public static function get_active_role_config(): ?array {

		if ( ! is_user_logged_in() ) {
			return null;
		}

		$user    = wp_get_current_user();
		$configs = self::get_roles_config();

		foreach ( $user->roles as $role ) {
			foreach ( $configs as $config_key => $cfg ) {
				$config_role = sanitize_key( $cfg['wp_role'] ?? $config_key );

				if ( $config_role !== $role ) {
					continue;
				}

				if ( ! empty( $cfg['enabled'] ) ) {
					return $cfg + [ '_key' => $config_key ];
				}
			}
		}

		return null;
	}

	/* ---------------------------------------------------------------
	 * PRICE CALCULATION
	 * ------------------------------------------------------------- */

	/**
	 * Calculate the role price for a given product/variation ID.
	 *
	 * Returns float|null.  Null means "no role price -> use default".
	 *
	 * @param int        $product_id   Post ID of product or variation.
	 * @param array|null $config       Role config (pass result of get_active_role_config()).
	 */
	public static function calculate( int $product_id, ?array $config ): ?float {

		if ( empty( $config ) ) {
			return null;
		}

		$type = $config['price_type'] ?? '';   // 'percent' | 'fixed'

		if ( $type === 'percent' ) {
			return self::calc_percent( $product_id, (float) ( $config['percent_value'] ?? 0 ) );
		}

		if ( $type === 'fixed' ) {
			return self::calc_fixed( $product_id, $config['_key'] ?? '' );
		}

		return null;
	}

	/**
	 * Percent-based: regular_price − X%
	 * Reads _regular_price meta directly to avoid infinite loop
	 * (wc_get_product would trigger our own price filter again).
	 */
	private static function calc_percent( int $product_id, float $percent ): ?float {

		if ( $percent <= 0 || $percent >= 100 ) {
			return null;
		}

		$regular = (float) get_post_meta( $product_id, '_regular_price', true );

		if ( $regular <= 0 ) {
			return null;
		}

		$price = $regular * ( 1 - $percent / 100 );

		return round( $price, wc_get_price_decimals() );
	}

	/**
	 * Fixed: read postmeta _smttool_rp_{role_key}_price
	 */
	private static function calc_fixed( int $product_id, string $role_key ): ?float {

		if ( ! $role_key ) {
			return null;
		}

		$meta_key = self::meta_key( $role_key );
		$value    = get_post_meta( $product_id, $meta_key, true );

		if ( $value === '' || $value === false || $value === null ) {
			return null;
		}

		$price = (float) $value;

		return $price > 0 ? round( $price, wc_get_price_decimals() ) : null;
	}

	/* ---------------------------------------------------------------
	 * PRIORITY RESOLUTION
	 * ------------------------------------------------------------- */

	/**
	 * Resolve final price considering discount module and priority setting.
	 *
	 * @param float      $role_price     Calculated role price.
	 * @param float      $current_price  Price as currently set by WC/Discount module.
	 * @param array      $config         Role config.
	 * @return float
	 */
	public static function resolve_priority( float $role_price, float $current_price, array $config ): float {

		$priority = $config['priority'] ?? 'role';

		switch ( $priority ) {
			// Role price always wins
			case 'role':
				return $role_price;

			// Whichever is lower for the customer
			case 'lowest':
				return min( $role_price, $current_price );

			default:
				return $role_price;
		}
	}

	/* ---------------------------------------------------------------
	 * META KEY HELPER
	 * ------------------------------------------------------------- */

	public static function meta_key( string $role_key ): string {
		return self::META_PREFIX . sanitize_key( $role_key ) . '_price';
	}

	/* ---------------------------------------------------------------
	 * READ / WRITE META
	 * ------------------------------------------------------------- */

	public static function get_product_price( int $product_id, string $role_key ): string {
		return (string) get_post_meta( $product_id, self::meta_key( $role_key ), true );
	}

	public static function save_product_price( int $product_id, string $role_key, string $value ): void {

		$meta_key = self::meta_key( $role_key );

		if ( $value === '' ) {
			delete_post_meta( $product_id, $meta_key );
		} else {
			update_post_meta( $product_id, $meta_key, wc_format_decimal( $value ) );
		}
	}

	/**
	 * Delete all postmeta prices for a role key across all products.
	 * Called when a role profile is deleted.
	 */
	public static function delete_all_prices_for_role( string $role_key ): void {

		global $wpdb;

		$meta_key = self::meta_key( $role_key );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->postmeta,
			[ 'meta_key' => $meta_key ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			[ '%s' ]
		);
	}
}
