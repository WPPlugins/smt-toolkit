<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Centralized data-access layer for SMT Toolkit.
 *
 * All plugin option reads go through here so that:
 *  - get_option() is called at most once per option per request
 *  - cache invalidation is co-located with every write
 *
 * Cache keys follow the pattern  "opt.<option_name>"
 * so that specific getters and the generic getter/setter share the same entry.
 */
class SMTTOOL_Data_Provider {

	/* ---- Option name constants ---- */
	const OPT_MODULES             = 'smttool_modules';
	const OPT_STORE_SETTINGS      = 'smttool_store_settings';
	const OPT_AJAX_ARCHIVE        = 'smttool_ajax_archive_settings';
	const OPT_SVG_REGISTRY        = 'smttool_svg_registry';
	const OPT_SVG_CSS             = 'smttool_svg_css_data';
	const OPT_CUSTOM_FIELDS       = 'smttool_custom_fields';
	const OPT_SOCIAL              = 'smttool_social';
	const OPT_NEWSLETTER          = 'smttool_newsletter';
	const OPT_ABANDON_CART        = 'smttool_abandon_cart';
	const OPT_WISHLIST            = 'smttool_wishlist';
	const OPT_REWARDS             = 'smttool_rewards';
	const OPT_ROLE_PRICING_ROLES  = 'smttool_role_pricing_roles';
	const OPT_RP_CUSTOM_ROLES     = 'smttool_rp_custom_roles';
	const OPT_GDI_PROFILES        = 'smttool_gdi_profiles';
	const OPT_TRANSLIT_TABLE      = 'smttool_translit_custom_table';
	const OPT_TRANSLIT_UNDERSCORE = 'smttool_translit_keep_underscore';

	/* ---- Cache key helper ---- */
	private static function key( string $option ): string {
		return 'opt.' . $option;
	}

	/* ------------------------------------------------------------------
	 * Modules
	 * ------------------------------------------------------------------ */

	public static function get_modules(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_MODULES ), static function () {
			$opt = get_option( self::OPT_MODULES, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function is_module_enabled( string $key ): bool {
		return ! empty( self::get_modules()[ $key ] );
	}

	public static function update_modules( array $modules ): bool {
		$result = update_option( self::OPT_MODULES, $modules );
		SMTTOOL_Cache::forget( self::key( self::OPT_MODULES ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Store Settings
	 * ------------------------------------------------------------------ */

	public static function get_store_settings(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_STORE_SETTINGS ), static function () {
			$opt = get_option( self::OPT_STORE_SETTINGS, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_store_settings( array $settings ): bool {
		$result = update_option( self::OPT_STORE_SETTINGS, $settings );
		SMTTOOL_Cache::forget( self::key( self::OPT_STORE_SETTINGS ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Ajax Archive
	 * ------------------------------------------------------------------ */

	public static function get_ajax_archive_settings(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_AJAX_ARCHIVE ), static function () {
			$opt = get_option( self::OPT_AJAX_ARCHIVE, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_ajax_archive_settings( array $settings ): bool {
		$result = update_option( self::OPT_AJAX_ARCHIVE, $settings );
		SMTTOOL_Cache::forget( self::key( self::OPT_AJAX_ARCHIVE ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * SVG Registry  (option stores a wrapper array; we expose the items)
	 * ------------------------------------------------------------------ */

	/**
	 * Returns the flat SVG items array (not the wrapper option).
	 * The raw option value is cached under  opt.smttool_svg_registry .
	 */
	public static function get_svg_registry_items(): array {
		$opt = SMTTOOL_Cache::remember( self::key( self::OPT_SVG_REGISTRY ), static function () {
			return get_option( self::OPT_SVG_REGISTRY, [] );
		} );
		$items = $opt['items'] ?? [];
		return is_array( $items ) ? $items : [];
	}

	public static function update_svg_registry_items( array $items ): bool {
		$result = update_option( self::OPT_SVG_REGISTRY, [ 'items' => $items ], false );
		SMTTOOL_Cache::forget( self::key( self::OPT_SVG_REGISTRY ) );
		return (bool) $result;
	}

	public static function flush_svg_registry(): void {
		SMTTOOL_Cache::forget( self::key( self::OPT_SVG_REGISTRY ) );
	}

	/* ------------------------------------------------------------------
	 * SVG CSS data
	 * ------------------------------------------------------------------ */

	public static function get_svg_css_data(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_SVG_CSS ), static function () {
			$opt = get_option( self::OPT_SVG_CSS, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_svg_css_data( array $data ): bool {
		$result = update_option( self::OPT_SVG_CSS, $data, false );
		SMTTOOL_Cache::forget( self::key( self::OPT_SVG_CSS ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Custom Fields
	 * ------------------------------------------------------------------ */

	public static function get_custom_fields(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_CUSTOM_FIELDS ), static function () {
			$opt = get_option( self::OPT_CUSTOM_FIELDS, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_custom_fields( array $fields ): bool {
		$result = update_option( self::OPT_CUSTOM_FIELDS, $fields );
		SMTTOOL_Cache::forget( self::key( self::OPT_CUSTOM_FIELDS ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Social
	 * ------------------------------------------------------------------ */

	public static function get_social(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_SOCIAL ), static function () {
			$opt = get_option( self::OPT_SOCIAL, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_social( array $data ): bool {
		$result = update_option( self::OPT_SOCIAL, $data );
		SMTTOOL_Cache::forget( self::key( self::OPT_SOCIAL ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Newsletter
	 * ------------------------------------------------------------------ */

	public static function get_newsletter(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_NEWSLETTER ), static function () {
			$opt = get_option( self::OPT_NEWSLETTER, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_newsletter( array $data ): bool {
		$result = update_option( self::OPT_NEWSLETTER, $data );
		SMTTOOL_Cache::forget( self::key( self::OPT_NEWSLETTER ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Abandon Cart
	 * ------------------------------------------------------------------ */

	public static function get_abandon_cart(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_ABANDON_CART ), static function () {
			$opt = get_option( self::OPT_ABANDON_CART, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_abandon_cart( array $data ): bool {
		$result = update_option( self::OPT_ABANDON_CART, $data );
		SMTTOOL_Cache::forget( self::key( self::OPT_ABANDON_CART ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Wishlist
	 * ------------------------------------------------------------------ */

	public static function get_wishlist(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_WISHLIST ), static function () {
			$opt = get_option( self::OPT_WISHLIST, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_wishlist( array $data ): bool {
		$result = update_option( self::OPT_WISHLIST, $data );
		SMTTOOL_Cache::forget( self::key( self::OPT_WISHLIST ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Rewards
	 * ------------------------------------------------------------------ */

	public static function get_rewards(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_REWARDS ), static function () {
			$opt = get_option( self::OPT_REWARDS, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_rewards( array $data ): bool {
		$result = update_option( self::OPT_REWARDS, $data );
		SMTTOOL_Cache::forget( self::key( self::OPT_REWARDS ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Role Pricing - role configs
	 * ------------------------------------------------------------------ */

	public static function get_role_pricing_roles(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_ROLE_PRICING_ROLES ), static function () {
			$opt = get_option( self::OPT_ROLE_PRICING_ROLES, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_role_pricing_roles( array $data ): bool {
		$result = update_option( self::OPT_ROLE_PRICING_ROLES, $data );
		SMTTOOL_Cache::forget( self::key( self::OPT_ROLE_PRICING_ROLES ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Role Pricing - custom WP roles created by the plugin
	 * ------------------------------------------------------------------ */

	public static function get_rp_custom_roles(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_RP_CUSTOM_ROLES ), static function () {
			$opt = get_option( self::OPT_RP_CUSTOM_ROLES, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_rp_custom_roles( array $data ): bool {
		$result = update_option( self::OPT_RP_CUSTOM_ROLES, $data );
		SMTTOOL_Cache::forget( self::key( self::OPT_RP_CUSTOM_ROLES ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Google Drive Importer - profiles
	 * ------------------------------------------------------------------ */

	public static function get_gdi_profiles(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_GDI_PROFILES ), static function () {
			$opt = get_option( self::OPT_GDI_PROFILES, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_gdi_profiles( array $data ): bool {
		$result = update_option( self::OPT_GDI_PROFILES, $data );
		SMTTOOL_Cache::forget( self::key( self::OPT_GDI_PROFILES ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Transliteration - custom character table
	 * ------------------------------------------------------------------ */

	public static function get_translit_custom_table(): array {
		return SMTTOOL_Cache::remember( self::key( self::OPT_TRANSLIT_TABLE ), static function () {
			$opt = get_option( self::OPT_TRANSLIT_TABLE, [] );
			return is_array( $opt ) ? $opt : [];
		} );
	}

	public static function update_translit_custom_table( array $data ): bool {
		$result = update_option( self::OPT_TRANSLIT_TABLE, $data );
		SMTTOOL_Cache::forget( self::key( self::OPT_TRANSLIT_TABLE ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Transliteration - keep-underscore flag
	 * ------------------------------------------------------------------ */

	public static function get_translit_keep_underscore(): bool {
		return (bool) SMTTOOL_Cache::remember( self::key( self::OPT_TRANSLIT_UNDERSCORE ), static function () {
			return get_option( self::OPT_TRANSLIT_UNDERSCORE, false );
		} );
	}

	public static function update_translit_keep_underscore( bool $value ): bool {
		$result = update_option( self::OPT_TRANSLIT_UNDERSCORE, $value ? 1 : 0 );
		SMTTOOL_Cache::forget( self::key( self::OPT_TRANSLIT_UNDERSCORE ) );
		return (bool) $result;
	}

	/* ------------------------------------------------------------------
	 * Generic getter / setter  (for options without dedicated methods)
	 * ------------------------------------------------------------------ */

	/** @return mixed */
	public static function get_option( string $name, $default = null ) {
		return SMTTOOL_Cache::remember( self::key( $name ), static function () use ( $name, $default ) {
			return get_option( $name, $default );
		} );
	}

	/** @param mixed $value */
	public static function update_option( string $name, $value, bool $autoload = true ): bool {
		$result = update_option( $name, $value, $autoload );
		SMTTOOL_Cache::forget( self::key( $name ) );
		return (bool) $result;
	}

	public static function delete_option( string $name ): bool {
		$result = delete_option( $name );
		SMTTOOL_Cache::forget( self::key( $name ) );
		return (bool) $result;
	}
}
