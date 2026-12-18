<?php
/**
 * Plugin Name: SMT Toolkit for WooCommerce
 * Description: Modular WooCommerce toolkit: AI search, cart recovery, wishlist, loyalty rewards, role-based pricing, discounts, Google Drive imports, newsletter, social, AJAX archive, SVG registry and transliteration.
 * Version: 1.8.2
 * Author: limchik
 * Plugin URI: https://truffle.od.ua
 * Requires at least: 6.9
 * Requires PHP: 8.0
 * Text Domain: smt-toolkit
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Base paths & URLs
 */
define('SMTTOOL_PATH', plugin_dir_path(__FILE__));
define('SMTTOOL_URL',  plugin_dir_url(__FILE__));
define('SMTTOOL_VERSION',  '1.8.2');
define('SMTTOOL_CAPABILITY', 'manage_options');

/**
 * Lowercase UTF-8 text without making mbstring a hard dependency.
 *
 * WordPress provides compatibility functions for mb_strlen() and mb_substr(),
 * but not for mb_strtolower(). AI Search therefore uses this helper so sites
 * without the optional mbstring extension keep working with an ASCII fallback.
 */
function smttool_strtolower( string $value ): string {
	return function_exists( 'mb_strtolower' )
		? mb_strtolower( $value, 'UTF-8' )
		: strtolower( $value );
}

/**
 * Core includes
 */
require_once SMTTOOL_PATH . 'includes/class-smt-cache.php';
require_once SMTTOOL_PATH . 'includes/class-smt-assets.php';
add_action( 'wp_ajax_smttool_frontend_nonces', [ 'SMTTOOL_Assets', 'nonces' ] );
add_action( 'wp_ajax_nopriv_smttool_frontend_nonces', [ 'SMTTOOL_Assets', 'nonces' ] );
add_action( 'wp_enqueue_scripts', [ 'SMTTOOL_Assets', 'request_dependencies' ], PHP_INT_MAX );
add_action( 'admin_enqueue_scripts', [ 'SMTTOOL_Assets', 'request_dependencies' ], PHP_INT_MAX );
add_action( 'wp_print_footer_scripts', [ 'SMTTOOL_Assets', 'request_dependencies' ], 1 );
add_action( 'smttool_coordination_cleanup', [ 'SMTTOOL_Concurrency', 'cleanup' ] );
add_action( 'init', static function () {
    if ( ! wp_next_scheduled( 'smttool_coordination_cleanup' ) ) wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'smttool_coordination_cleanup' );
} );
require_once SMTTOOL_PATH . 'includes/class-smt-data-provider.php';
require_once SMTTOOL_PATH . 'includes/class-smt-mailer.php';
require_once SMTTOOL_PATH . 'includes/class-smt-admin.php';
require_once SMTTOOL_PATH . 'includes/class-smt-module-loader.php';
require_once SMTTOOL_PATH . 'includes/class-smt-settings.php';
require_once SMTTOOL_PATH . 'includes/class-smt-router.php';
require_once SMTTOOL_PATH . 'includes/class-smt-badges.php';
require_once SMTTOOL_PATH . 'includes/modules/store-settings/class-store-settings-analytics.php';
require_once SMTTOOL_PATH . 'includes/modules/store-settings/class-store-settings-stock-seo.php';
// PRO reads the stock list once, while constructing its WooCommerce module.
add_filter( 'rank_math/woocommerce/stock_status', [ SMTTOOL_Store_Settings_Stock_SEO::class, 'stock_statuses' ], 99 );
add_action( 'smttool_module_enabled', [ SMTTOOL_Store_Settings_Stock_SEO::class, 'module_toggled' ] );
add_action( 'smttool_module_disabled', [ SMTTOOL_Store_Settings_Stock_SEO::class, 'module_toggled' ] );
add_action( 'smttool_activate', [ SMTTOOL_Store_Settings_Stock_SEO::class, 'module_toggled' ], 10, 0 );
add_action( 'smttool_deactivate', [ SMTTOOL_Store_Settings_Stock_SEO::class, 'module_toggled' ], 10, 0 );

// Google for WooCommerce decides whether to register frontend tracking during
// plugins_loaded, so its official opt-out filter must exist before then.
SMTTOOL_Store_Settings_Analytics::init();

/**
 * Global helper: check if a module is enabled
 */
function smttool_is_module_enabled($key) {
    return SMTTOOL_Module_Loader::is_enabled($key);
}

/**
 * Global wishlist helpers - always safe to call from theme templates.
 * Output nothing if the Wishlist module is disabled (hooks have no callbacks).
 */
if ( ! function_exists( 'smttool_wishlist_button' ) ) {
	function smttool_wishlist_button( int $product_id = 0 ): void {
		do_action( 'smttool_add_to_wishlist_button', $product_id ?: get_the_ID() );
	}
}

if ( ! function_exists( 'smttool_wishlist_counter' ) ) {
	function smttool_wishlist_counter(): void {
		do_action( 'smttool_wishlist_counter' );
	}
}

if ( ! function_exists( 'smttool_product_badges' ) ) {
	/**
	 * Render product badges via the unified renderer.
	 *
	 * @param int   $product_id Defaults to current loop product when 0.
	 * @param array $args       Optional renderer args. Recognised keys:
	 *                          - 'compact' (bool) - collapse multiple badges into a "+N" pill
	 *                            with hover/tooltip. Defaults to true in SMTTOOL_Badges.
	 */
	function smttool_product_badges( int $product_id = 0, array $args = [] ): void {
		do_action( 'smttool_product_badges_render', $product_id ?: get_the_ID(), $args );
	}
}

if ( ! function_exists( 'smttool_product_display_attribute' ) ) {
	function smttool_product_display_attribute( int $product_id = 0 ): void {
		do_action( 'smttool_product_display_attribute', $product_id ?: get_the_ID() );
	}
}

if ( ! function_exists( 'smttool_product_promo_info' ) ) {
	function smttool_product_promo_info( int $product_id = 0 ): void {
		do_action( 'smttool_product_promo_info', $product_id ?: get_the_ID() );
	}
}

// A disabled module no longer registers callbacks. Keep its recovery worker reachable.
function smttool_resume_discount_cleanup( bool $drain = false ): void {
    if ( smttool_is_module_enabled( 'discounts' ) || ! get_option( 'smttool_discount_cleanup_pending' ) ) return;
    if ( ! class_exists( 'WooCommerce' ) ) return;
    require_once SMTTOOL_PATH . 'includes/modules/discounts/class-discounts-module.php';
    require_once SMTTOOL_PATH . 'includes/modules/discounts/class-discounts-cron.php';
    SMTTOOL_Discounts_Cron::finish_cleanup( $drain );
}
add_action( 'smttool_discount_cleanup', 'smttool_resume_discount_cleanup', 10, 0 );
// Recover a lost cron entry or a temporary WooCommerce outage without checking on storefront visits.
add_action( 'init', static function () {
    if ( ! wp_doing_cron() || ! class_exists( 'WooCommerce' ) || smttool_is_module_enabled( 'discounts' ) ) return;
    if ( get_option( 'smttool_discount_cleanup_pending' ) && ! wp_next_scheduled( 'smttool_discount_cleanup' ) ) {
        wp_schedule_single_event( time(), 'smttool_discount_cleanup' );
    }
} );
add_action( 'smttool_deactivate', static function () { smttool_resume_discount_cleanup( true ); }, 1 );

/**
 * Activation / Deactivation hooks
 */
register_activation_hook(__FILE__, function () {
    do_action('smttool_activate');
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook( 'smttool_coordination_cleanup' );
    do_action('smttool_deactivate');
});

/**
 * Plugin bootstrap
 */
add_action('plugins_loaded', function () {
	
	// Init REST Router first
    SMTTOOL_Router::init();

    // Init module system & admin UI
    SMTTOOL_Module_Loader::init();
    SMTTOOL_Admin::init();

	// Init settings (submenu, AJAX)
	SMTTOOL_Settings::init();

	// Unified badge renderer (must run after modules register their filters)
	SMTTOOL_Badges::init();
}, 20);
