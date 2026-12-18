<?php
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/trait-store-settings-checkout.php';

class SMTTOOL_Store_Settings_Frontend {
    use SMTTOOL_Store_Settings_Checkout;

    const OPTION_KEY = 'smttool_store_settings';

    public static function init(): void {
		
		// Analytics
		// template_redirect runs AFTER WP has resolved the query, so
		// is_cart()/is_checkout()/is_order_received_page()/is_account_page()
		// inside maybe_enqueue_deferred_tracking() are reliable.
		add_action('template_redirect', [__CLASS__, 'maybe_enqueue_deferred_tracking'], 1);

        // Assets
        add_action('wp_enqueue_scripts', [__CLASS__, 'apply_dequeue'], 999);
		add_action('wp_print_footer_scripts', [__CLASS__, 'apply_late_dequeue'], 1);

        // Head cleanup
		add_action('init', [__CLASS__, 'cleanup_wlwmanifest_request'], 1);
        add_action('wp_head', [__CLASS__, 'cleanup_head'], 1);
		add_action('init', [__CLASS__, 'cleanup_woocommerce']);

        // Badges
		add_filter('woocommerce_sale_flash',      [__CLASS__, 'maybe_disable_wc_onsale'],  10, 3);
		add_filter('smttool_product_badges',      [__CLASS__, 'collect_store_badges'],     10, 2);

		// Shop features
		add_action('wp_enqueue_scripts',         [__CLASS__, 'enqueue_shop_assets']);
		add_filter('woocommerce_catalog_orderby', [__CLASS__, 'add_custom_orderby_options']);
		add_filter('woocommerce_get_catalog_ordering_args', [__CLASS__, 'apply_custom_ordering_args']);
		add_filter('posts_clauses',              [__CLASS__, 'apply_discount_sort_clauses'], 10, 2);
		add_action('smttool_product_display_attribute', [__CLASS__, 'render_display_attribute'], 10, 1);
		add_action('wp_footer',                  [__CLASS__, 'render_popup_html']);

		// Invalidate cached best-seller IDs when an order completes so the badge
		// reflects sales activity instead of staying stale for an hour.
		add_action('woocommerce_order_status_completed', [__CLASS__, 'invalidate_best_seller_cache']);

		SMTTOOL_Router::register('/product-variations', [__CLASS__, 'handle_variations_request'], 'public', 'GET');

        // Checkout fields
        add_filter('woocommerce_checkout_fields', [__CLASS__, 'filter_checkout_fields']);
		add_action('woocommerce_checkout_init', [__CLASS__, 'ensure_hidden_customer_countries'], 5);
		add_action('woocommerce_checkout_update_order_review', [__CLASS__, 'ensure_hidden_ajax_countries'], 5);
		add_filter('woocommerce_checkout_posted_data', [__CLASS__, 'ensure_hidden_posted_countries'], 5);
		add_action('woocommerce_checkout_create_order', [__CLASS__, 'ensure_hidden_order_countries'], 5, 2);
		add_action('woocommerce_email_order_details', [__CLASS__, 'begin_email_order_totals_filter'], 5);
		add_action('woocommerce_email_order_details', [__CLASS__, 'end_email_order_totals_filter'], 99);

        // Checkout helpers (phone mask + Nova Poshta picker)
        require_once __DIR__ . '/class-store-settings-np.php';
        add_action('wp_enqueue_scripts',                [__CLASS__, 'enqueue_checkout_helpers']);
        add_action('woocommerce_checkout_create_order', [__CLASS__, 'save_np_refs_on_order'], 10, 2);
        SMTTOOL_Router::register('/np/cities',     [__CLASS__, 'handle_np_cities_request'],     'public', 'GET');
        SMTTOOL_Router::register('/np/warehouses', [__CLASS__, 'handle_np_warehouses_request'], 'public', 'GET');
		
		// Inline style-script
		add_action('wp_head',   [__CLASS__, 'print_inline_css'],  20);
		add_action('wp_head',   [__CLASS__, 'print_inline_js_head'], 20);
		add_action('wp_footer', [__CLASS__, 'print_inline_js_footer'], 20);

		// Custom Fields
		add_action('add_meta_boxes',             [__CLASS__, 'cf_register_meta_boxes']);
		add_action('save_post_product',          [__CLASS__, 'cf_save_product_meta']);
		add_filter('woocommerce_product_tabs',   [__CLASS__, 'cf_add_product_tabs'], 50);
		add_action('admin_enqueue_scripts',      [__CLASS__, 'cf_enqueue_product_assets']);
    }

    /* ---------------------------------------------------
     * Helpers
     * --------------------------------------------------- */

    protected static function get_options(): array {
		return SMTTOOL_Data_Provider::get_store_settings();
    }
	
	/* ---------------------------------------------------
     * Analytics
     *
     * Native Google tracking is disabled before plugins_loaded through its
     * official filter. Meta has no browser-only opt-out, so its small targeted
     * scrub keeps server-side CAPI events while removing browser pixel output.
     * --------------------------------------------------- */
	public static function maybe_enqueue_deferred_tracking(): void {

		if (is_user_logged_in()) {
			// We branch on auth state, so the response is not cache-safe at the
			// page-cache level. Hint full-page caches to skip us — prevents a
			// logged-in admin's "no-tracking" render from being served to every
			// subsequent logged-out visitor, and vice-versa.
			self::mark_uncacheable();
			return;
		}

		if (
			wp_doing_ajax() ||
			wp_doing_cron() ||
			( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
			is_feed()
		) {
			return;
		}

		$options   = self::get_options();
		$analytics = $options['analytics'] ?? [];
		if (!is_array($analytics)) {
			return;
		}

		$google_enabled   = !empty($analytics['google_enabled']);
		$facebook_enabled = !empty($analytics['facebook_enabled']);

		if (!$google_enabled && !$facebook_enabled) {
			return;
		}

		if (!empty($analytics['exclude_pages']) && self::is_analytics_excluded_request()) {
			return;
		}

		if ($facebook_enabled) {
			add_action('wp_enqueue_scripts', [__CLASS__, 'dequeue_facebook_browser_assets'], 9999);
			add_action('wp_print_footer_scripts', [__CLASS__, 'dequeue_facebook_browser_assets'], 1);
			add_action('wp_head', [__CLASS__, 'print_facebook_queue_stub'], 1);
			self::install_facebook_browser_output_stripper();
		}

		// Native browser output is now suppressed. Load our deferred tracker.
		add_action('wp_footer', function () use ($analytics) {
			self::plugins_tracking_js($analytics);
		}, 20);
	}

	/**
	 * Hint full-page caches (WP Super Cache, W3TC, LiteSpeed Cache, host-level)
	 * that the current response varies on user state and must not be served
	 * from cache to other visitors.
	 */
	private static function mark_uncacheable(): void {
		// These are de-facto standard cache-plugin constants and must NOT be
		// prefixed, otherwise WP Super Cache / W3TC / LiteSpeed won't honour them.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
		if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
			define( 'DONOTCACHEOBJECT', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
		nocache_headers();
	}

	public static function dequeue_facebook_browser_assets(): void {
		foreach ( [ 'wc-facebook-pixel-events', 'facebook-capi-param-builder' ] as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
	}

	/**
	 * Facebook for WooCommerce may print direct fbq() calls before our deferred
	 * pixel loader runs. Keep those events queued instead of raising an error.
	 */
	public static function print_facebook_queue_stub(): void {
		echo "<script>window.fbq=window.fbq||function(){(window.fbq.q=window.fbq.q||[]).push(arguments)};</script>\n";
	}

	/**
	 * Remove only Meta's browser pixel markup. Event hooks still run, allowing
	 * Facebook for WooCommerce to send matching server-side CAPI events.
	 */
	private static function install_facebook_browser_output_stripper(): void {
		ob_start(
			static function ( string $html ): string {
				// Only touch HTML responses — never run regex on JSON/XML or other
				// non-markup buffers that may slip through template_redirect.
				$trimmed = ltrim( $html );
				if ( '' === $trimmed || '<' !== $trimmed[0] ) {
					return $html;
				}
				$patterns = [
					'#<script\b[^>]*>[^<]*connect\.facebook\.net/[^<]*fbevents\.js[^<]*</script>#is',
					'#<!-- WooCommerce Facebook Integration Begin -->.*?<!-- WooCommerce Facebook Integration End -->#is',
					'#<!-- Facebook Pixel Event Code -->.*?<!-- End Facebook Pixel Event Code -->#is',
					'#<noscript>\s*<img[^>]*facebook\.com/tr\?[^>]*>\s*</noscript>#is',
				];
				return (string) preg_replace( $patterns, '', $html );
			}
		);
	}
	
	private static function is_analytics_excluded_request(): bool {

		if (function_exists('is_cart') && is_cart()) {
			return true;
		}

		if (function_exists('is_checkout') && is_checkout()) {
			return true;
		}

		if (function_exists('is_order_received_page') && is_order_received_page()) {
			return true;
		}

		if (function_exists('is_account_page') && is_account_page()) {
			return true;
		}

		return false;
	}
	
	public static function plugins_tracking_js(array $analytics): void {

		$google_enabled        = !empty($analytics['google_enabled']);
		$facebook_enabled      = !empty($analytics['facebook_enabled']);
		$google_measurement_id = $google_enabled ? ( $analytics['google_measurement_id'] ?? '' ) : '';
		$google_ads_id         = $google_enabled ? ( $analytics['google_ads_id'] ?? '' ) : '';
		$facebook_pixel_id     = $facebook_enabled ? ( $analytics['facebook_pixel_id'] ?? '' ) : '';

		if (
			empty($google_measurement_id) &&
			empty($google_ads_id) &&
			empty($facebook_pixel_id)
		) {
			return;
		}

		wp_enqueue_script(
			'smttool-store-settings-frontend',
			SMTTOOL_URL . 'includes/modules/store-settings/assets/js/store-settings-frontend.js',
			[],
			SMTTOOL_VERSION,
			true
		);

		wp_localize_script(
			'smttool-store-settings-frontend',
			'SMTTOOL_ANALYTICS_CONFIG',
			[
				'google_enabled'        => $google_enabled,
				'google_measurement_id' => $google_measurement_id,
				'google_ads_id'         => $google_ads_id,
				'facebook_enabled'      => $facebook_enabled,
				'facebook_pixel_id'     => $facebook_pixel_id,
				'trigger'              => $analytics['trigger'] ?? 'interaction',
				'delay'                => (int) ($analytics['delay'] ?? 3000),
			]
		);
	}

    /* ---------------------------------------------------
     * Dequeue styles / scripts (frontend only)
     * --------------------------------------------------- */

    public static function apply_dequeue(): void {

		if (is_admin()) {
			return;
		}

		$options = self::get_options();
		$dequeue = $options['dequeue'] ?? [];

		if (!is_array($dequeue)) {
			return;
		}

		// Manual handlers (textarea, one per line) - parse_manual() already sanitizes and dedupes
		$styles  = self::parse_manual($dequeue['styles_manual']  ?? '');
		$scripts = self::parse_manual($dequeue['scripts_manual'] ?? '');

		foreach ($styles as $handle) {
			wp_dequeue_style($handle);
			wp_deregister_style($handle);
		}

		foreach ($scripts as $handle) {
			wp_dequeue_script($handle);
			wp_deregister_script($handle);
		}
	}
	
	public static function apply_late_dequeue(): void {

		if (is_admin()) {
			return;
		}

		$options = self::get_options();
		$dequeue = $options['dequeue'] ?? [];

		if (!is_array($dequeue)) {
			return;
		}

		$styles  = self::parse_manual($dequeue['late_styles']  ?? '');
		$scripts = self::parse_manual($dequeue['late_scripts'] ?? '');

		foreach ($styles as $handle) {
			wp_dequeue_style($handle);
			wp_deregister_style($handle);
		}

		foreach ($scripts as $handle) {
			wp_dequeue_script($handle);
			wp_deregister_script($handle);
		}
	}

	protected static function parse_manual(string $text): array {

		$lines = preg_split('/\r\n|\r|\n/', $text);

		$out = [];

		foreach ($lines as $line) {
			$line = sanitize_key(trim($line));
			if ($line !== '') {
				$out[] = $line;
			}
		}

		return $out;
	}
	
	/* ---------------------------------------------------
     * Inline css, js
     * --------------------------------------------------- */
	protected static function get_active_inline_contexts(): array {

		static $cached = null;
		if ($cached !== null) {
			return $cached;
		}

		$contexts = ['global'];

		if (is_front_page()) {
			$contexts[] = 'frontpage';
		}

		if (function_exists('is_shop') && (is_shop() || is_product_taxonomy())) {
			$contexts[] = 'archive';
		}

		if (function_exists('is_product') && is_product()) {
			$contexts[] = 'single';
		}

		if (function_exists('is_cart') && is_cart()) {
			$contexts[] = 'cart';
		}

		if (function_exists('is_checkout') && is_checkout()) {
			$contexts[] = 'checkout';
		}

		if (function_exists('is_order_received_page') && is_order_received_page()) {
			$contexts[] = 'thankyou';
		}

		$cached = $contexts;
		return $cached;
	}

	public static function print_inline_css(): void {

		if (is_admin()) {
			return;
		}

		$options = self::get_options();
		$inline  = $options['inline'] ?? [];

		if (!is_array($inline)) {
			return;
		}

		$contexts = self::get_active_inline_contexts();
		$css = '';

		foreach ($contexts as $ctx) {
			if (!empty($inline[$ctx]['css'])) {
				$css .= $inline[$ctx]['css'];
			}
		}
		$css = str_replace('</style', '<\\/style', $css);

		if (trim($css) === '') {
			return;
		}

		// Inline CSS is admin-defined and intentionally printed raw
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo "<style id=\"smttool-inline-css\">\n{$css}\n</style>\n";
	}
	
	public static function print_inline_js_head(): void {

		if (is_admin()) {
			return;
		}

		$options = self::get_options();
		$inline  = $options['inline'] ?? [];

		if (!is_array($inline)) {
			return;
		}

		$contexts = self::get_active_inline_contexts();
		$js = '';

		foreach ($contexts as $ctx) {

			if (
				!empty($inline[$ctx]['js']) &&
				empty($inline[$ctx]['js_in_footer'])
			) {
				$js .= $inline[$ctx]['js'];
			}
		}
		$js = str_replace('</script', '<\\/script', $js);

		if (trim($js) === '') {
			return;
		}

		// Inline JS is admin-defined and intentionally printed raw
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo "<script id=\"smttool-inline-js-head\" type=\"text/javascript\">\n{$js}\n</script>\n";
	}
	
	public static function print_inline_js_footer(): void {

		if (is_admin()) {
			return;
		}

		$options = self::get_options();
		$inline  = $options['inline'] ?? [];

		if (!is_array($inline)) {
			return;
		}

		$contexts = self::get_active_inline_contexts();
		$js = '';

		foreach ($contexts as $ctx) {

			if (
				!empty($inline[$ctx]['js']) &&
				!empty($inline[$ctx]['js_in_footer'])
			) {
				$js .= $inline[$ctx]['js'];
			}
		}
		$js = str_replace('</script', '<\\/script', $js);

		if (trim($js) === '') {
			return;
		}
		
		// Inline JS is admin-defined and intentionally printed raw
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo "<script id=\"smttool-inline-js-footer\" type=\"text/javascript\">\n{$js}\n</script>\n";
	}

    /* ---------------------------------------------------
     * Cleanup <head>
     * --------------------------------------------------- */

    public static function cleanup_wlwmanifest_request(): void {

		$options = self::get_options();

		if (empty($options['cleanup']['wlwmanifest_link'])) {
			return;
		}

		if (!isset($_SERVER['REQUEST_URI'])) {
			return;
		}

		$request_uri = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']));
		$path        = (string) wp_parse_url($request_uri, PHP_URL_PATH);

		if ($path !== '' && basename($path) === 'wlwmanifest.xml') {
			status_header(410);
			exit;
		}
	}
	
	public static function cleanup_head(): void {

		if (is_admin()) {
			return;
		}

		$options = self::get_options();
		$cleanup = $options['cleanup'] ?? [];

		if (!is_array($cleanup)) {
			return;
		}

		// --- WordPress core ---

		if (!empty($cleanup['wp_generator'])) {
			remove_action('wp_head', 'wp_generator');
		}

		if (!empty($cleanup['feed_links'])) {
			remove_action('wp_head', 'feed_links', 2);
		}

		if (!empty($cleanup['feed_links_extra'])) {
			remove_action('wp_head', 'feed_links_extra', 3);
		}

		if (!empty($cleanup['wlwmanifest_link'])) {
			remove_action('wp_head', 'wlwmanifest_link');
		}

		if (!empty($cleanup['disable_shortlink'])) {
			remove_action('wp_head', 'wp_shortlink_wp_head');
		}

		if (!empty($cleanup['disable_rest_link'])) {
			remove_action('wp_head', 'rest_output_link_wp_head');
		}

		if (!empty($cleanup['disable_rsd'])) {
			remove_action('wp_head', 'rsd_link');
		}

		if (!empty($cleanup['disable_oembed'])) {
			remove_action('wp_head', 'wp_oembed_add_discovery_links');
			remove_action('wp_head', 'wp_oembed_add_host_js');
		}

		if (!empty($cleanup['disable_emojis'])) {
			remove_action('wp_head', 'print_emoji_detection_script', 7);
			remove_action('wp_print_styles', 'print_emoji_styles');
		}

		// --- WooCommerce meta ---

		if (!empty($cleanup['woo_version'])) {
			remove_action('wp_head', 'wc_generator_tag');
		}
	}
	
	public static function cleanup_woocommerce(): void {

		if (is_admin() || !function_exists('WC')) {
			return;
		}

		$options = self::get_options();
		$cleanup = $options['cleanup'] ?? [];

		if (!is_array($cleanup)) {
			return;
		}

		// Disable cart fragments (advanced)
		if (!empty($cleanup['disable_wc_cart_fragments'])) {
			add_action('wp_enqueue_scripts', function () {
				wp_dequeue_script('wc-cart-fragments');
			}, 100);
		}

		// Disable WooCommerce styles
		if (!empty($cleanup['disable_wc_styles'])) {
			add_filter('woocommerce_enqueue_styles', '__return_empty_array');
		}

		// Disable WooCommerce block assets (advanced)
		if (!empty($cleanup['disable_wc_blocks'])) {
			add_filter('woocommerce_should_load_block_assets', '__return_false');
		}
	}

    /* ---------------------------------------------------
     * Product badges
     * --------------------------------------------------- */

	/**
	 * Contributes store-configuration badges to the unified smttool_product_badges filter.
	 *
	 * @param string[]   $badges  Accumulating array of badge HTML strings.
	 * @param WC_Product $product Current product object.
	 * @return string[]
	 */
	public static function collect_store_badges( array $badges, WC_Product $product ): array {

		$options    = self::get_options();
		$badge_cfg  = $options['badges'] ?? [];
		$product_id = $product->get_id();

		// SALE
		if ( ! empty( $badge_cfg['onsale']['enabled'] ) && $product->is_on_sale() ) {
			$sale_html = apply_filters( 'smttool_sale_badge', '', $product, $product_id );
			if ( ! empty( $sale_html ) ) {
				$badges[] = $sale_html;
			} else {
				$label    = $badge_cfg['onsale']['badge'] ?? '';
				$badges[] = '<span class="smt-badge onsale" data-badge="onsale">' . esc_html( $label ) . '</span>';
			}
		}

		// NEW
		if ( ! empty( $badge_cfg['new']['enabled'] ) ) {
			$days = (int) ( $badge_cfg['new']['days'] ?? 0 );
			if ( $days > 0 ) {
				$created = $product->get_date_created();
				if ( $created && ( time() - $created->getTimestamp() ) <= DAY_IN_SECONDS * $days ) {
					$label    = $badge_cfg['new']['badge'] ?? '';
					$badges[] = '<span class="smt-badge new" data-badge="new">' . esc_html( $label ) . '</span>';
				}
			}
		}

		// SOLD OUT
		if ( ! empty( $badge_cfg['sold_out']['enabled'] ) && ! $product->is_in_stock() ) {
			$label    = $badge_cfg['sold_out']['badge'] ?? '';
			$badges[] = '<span class="smt-badge sold_out" data-badge="sold_out">' . esc_html( $label ) . '</span>';
		}

		// FEATURED
		if ( ! empty( $badge_cfg['featured']['enabled'] ) && $product->is_featured() ) {
			$label    = $badge_cfg['featured']['badge'] ?? '';
			$badges[] = '<span class="smt-badge featured" data-badge="featured">' . esc_html( $label ) . '</span>';
		}

		// ATTRIBUTE BADGE
		if ( ! empty( $badge_cfg['attribute']['enabled'] ) ) {
			$attr_tax = $badge_cfg['attribute']['attribute_name'] ?? '';
			$attr_val = $badge_cfg['attribute']['attribute_value'] ?? '';

			if ( $attr_tax && $attr_val ) {
				// Cache taxonomy_exists() for the request - the taxonomy slug is constant
				// across the loop, so calling it per product is wasteful.
				static $smttool_attr_tax_ok = null;
				if ( $smttool_attr_tax_ok === null ) {
					$smttool_attr_tax_ok = taxonomy_exists( $attr_tax );
				}

				if ( $smttool_attr_tax_ok ) {
					// get_the_terms() reads from the object-term cache primed by WP_Query
					// (update_object_term_cache) for all products in the current loop.
					// No DB round-trip on standard archive pages.
					$terms = get_the_terms( $product_id, $attr_tax );
					if ( $terms && ! is_wp_error( $terms ) ) {
						foreach ( $terms as $t ) {
							if ( $t->slug === $attr_val ) {
								$label    = $badge_cfg['attribute']['badge'] ?? '';
								$badges[] = '<span class="smt-badge attribute" data-badge="attribute">' . esc_html( $label ) . '</span>';
								break;
							}
						}
					}
				}
			}
		}

		// BEST SELLER (top N by total_sales)
		if ( ! empty( $badge_cfg['best_seller']['enabled'] ) ) {
			$limit = (int) ( $badge_cfg['best_seller']['limit'] ?? 0 );
			if ( $limit > 0 ) {
				static $best_ids_cache = [];
				if ( ! isset( $best_ids_cache[ $limit ] ) ) {
					$best_ids_cache[ $limit ] = SMTTOOL_Cache::remember_transient(
						'smttool_best_seller_ids_' . self::best_seller_cache_version() . '_' . $limit,
						static function () use ( $limit ) {
							$q = new WP_Query( [
								'post_type'      => 'product',
								'post_status'    => 'publish',
								'posts_per_page' => $limit,
								'meta_key'       => 'total_sales', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
								'orderby'        => 'meta_value_num',
								'order'          => 'DESC',
								'fields'         => 'ids',
								'no_found_rows'  => true,
							] );
							return $q->posts;
						},
						HOUR_IN_SECONDS
					);
				}
				if ( in_array( $product_id, $best_ids_cache[ $limit ], true ) ) {
					$label    = $badge_cfg['best_seller']['badge'] ?? '';
					$badges[] = '<span class="smt-badge best_seller" data-badge="best_seller">' . esc_html( $label ) . '</span>';
				}
			}
		}

		return $badges;
	}
	
	public static function maybe_disable_wc_onsale($html, $post, $product) {

		$options = self::get_options();
		$badges  = $options['badges'] ?? [];

		if (!empty($badges['onsale']['enabled'])) {
			return '';
		}

		return $html;
	}

    /* ---------------------------------------------------
     * Checkout fields
     * --------------------------------------------------- */

    public static function filter_checkout_fields($fields) {

		if (is_admin() || !function_exists('WC')) {
			return $fields;
		}
		
		$options = self::get_options();
		$cfg     = $options['checkout'] ?? [];

		if (empty($cfg)) {
			return $fields;
		}

		foreach ($cfg as $group => $group_fields) {

			if (empty($fields[$group])) {
				continue;
			}

			foreach ($group_fields as $field_key => $settings) {

				if (!isset($fields[$group][$field_key])) {
					continue;
				}

				if (!empty($settings['unset'])) {
					unset($fields[$group][$field_key]);
					continue;
				}

				if (!empty($settings['optional'])) {
					$fields[$group][$field_key]['required']    = false;
				}
				if (!empty($settings['label'])) {
					$fields[$group][$field_key]['label']       = $settings['label'];
				}
				if (!empty($settings['label_class'])) {
					$fields[$group][$field_key]['label_class'] = array_filter(
						array_map('trim', explode(' ', $settings['label_class']))
					);
				}
				if (!empty($settings['placeholder'])) {
					$fields[$group][$field_key]['placeholder'] = $settings['placeholder'];
				}
				if (isset($settings['priority']) && $settings['priority'] !== '') {
					$fields[$group][$field_key]['priority']    = (int)$settings['priority'];
				}
			}
		}

		return $fields;
	}

	/**
	 * Use the shop country when Store Configuration removes a country field.
	 *
	 * WooCommerce normally initializes these values itself. Keeping them on the
	 * customer as well prevents an empty hidden country from breaking shipping
	 * and payment availability during checkout refreshes.
	 */
	public static function ensure_hidden_customer_countries(): void {

		if (is_admin() && !wp_doing_ajax()) {
			return;
		}
		if (!function_exists('WC') || !WC()->customer) {
			return;
		}

		$country = self::get_store_country();
		if ($country === '') {
			return;
		}

		$customer = WC()->customer;
		$changed  = false;

		if (
			self::is_checkout_country_hidden('billing')
			&& method_exists($customer, 'get_billing_country')
			&& method_exists($customer, 'set_billing_country')
			&& $customer->get_billing_country() === ''
		) {
			$customer->set_billing_country($country);
			$changed = true;
		}

		if (
			self::is_checkout_country_hidden('shipping')
			&& method_exists($customer, 'get_shipping_country')
			&& method_exists($customer, 'set_shipping_country')
			&& $customer->get_shipping_country() === ''
		) {
			$customer->set_shipping_country($country);
			$changed = true;
		}

		if ($changed && method_exists($customer, 'save')) {
			$customer->save();
		}
	}

	/**
	 * Supply the compact country parameters used by WooCommerce's Classic
	 * checkout AJAX refresh. The action runs after WooCommerce verifies its
	 * update-order-review nonce and before it updates the customer session.
	 */
	public static function ensure_hidden_ajax_countries(): void {

		$country = self::get_store_country();
		if ($country === '') {
			return;
		}

		if (self::is_checkout_country_hidden('billing') && self::posted_value_is_empty('country')) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout AJAX nonce before this hook.
			$_POST['country'] = $country;
		}

		if (self::is_checkout_country_hidden('shipping') && self::posted_value_is_empty('s_country')) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout AJAX nonce before this hook.
			$_POST['s_country'] = $country;
		}
	}

	/**
	 * Restore countries removed from the Classic checkout field schema before
	 * WooCommerce updates the session, validates the address and creates order.
	 */
	public static function ensure_hidden_posted_countries($data) {

		if (!is_array($data)) {
			return $data;
		}

		$country = self::get_store_country();
		if ($country === '') {
			return $data;
		}

		if (self::is_checkout_country_hidden('billing') && empty($data['billing_country'])) {
			$data['billing_country'] = $country;
		}

		if (self::is_checkout_country_hidden('shipping') && empty($data['shipping_country'])) {
			$data['shipping_country'] = $country;
		}

		return $data;
	}

	/**
	 * Final order-level guard for integrations that construct checkout data
	 * outside WooCommerce's normal posted-data path.
	 */
	public static function ensure_hidden_order_countries($order, $data): void {

		if (!is_object($order)) {
			return;
		}

		$country = self::get_store_country();
		if ($country === '') {
			return;
		}

		if (
			self::is_checkout_country_hidden('billing')
			&& method_exists($order, 'get_billing_country')
			&& method_exists($order, 'set_billing_country')
			&& $order->get_billing_country() === ''
		) {
			$order->set_billing_country($country);
		}

		if (
			self::is_checkout_country_hidden('shipping')
			&& method_exists($order, 'get_shipping_country')
			&& method_exists($order, 'set_shipping_country')
			&& $order->get_shipping_country() === ''
		) {
			$order->set_shipping_country($country);
		}
	}

	private static function is_checkout_country_hidden(string $group): bool {

		$options = self::get_options();

		return !empty($options['checkout'][$group][$group . '_country']['unset']);
	}

	private static function get_store_country(): string {

		$location = function_exists('wc_get_base_location') ? wc_get_base_location() : [];
		$country  = is_array($location) ? (string) ($location['country'] ?? '') : '';

		if ($country === '') {
			$default_location = (string) get_option('woocommerce_default_country', '');
			$country          = explode(':', $default_location, 2)[0];
		}

		$country = strtoupper(trim($country));

		return preg_match('/^[A-Z]{2}$/', $country) ? $country : '';
	}

	private static function posted_value_is_empty(string $key): bool {

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only from WooCommerce's nonce-protected checkout AJAX hook.
		if (!isset($_POST[$key]) || !is_scalar($_POST[$key])) {
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only from WooCommerce's nonce-protected checkout AJAX hook.
		return trim(sanitize_text_field(wp_unslash((string) $_POST[$key]))) === '';
	}

	/**
	 * Limit the zero-cost adjustment to WooCommerce email order details. The
	 * same totals filter is also used on customer account and order pages, where
	 * the normal WooCommerce display must stay unchanged.
	 */
    // begin_email_order_totals_filter() is provided by SMTTOOL_Store_Settings_Checkout.

    // end_email_order_totals_filter() is provided by SMTTOOL_Store_Settings_Checkout.

	/**
	 * Keep the selected flat-rate method visible in the email while leaving its
	 * zero amount empty instead of describing carrier-billed delivery as free.
	 */
    // hide_zero_flat_rate_email_cost() is provided by SMTTOOL_Store_Settings_Checkout.

	/* ===================================================
	 * CUSTOM FIELDS
	 * =================================================== */

	private static function cf_get_fields(): array {
		return SMTTOOL_Data_Provider::get_custom_fields();
	}

	public static function cf_enqueue_product_assets(string $hook): void {
		if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
			return;
		}
		global $post;
		if (!$post || get_post_type($post) !== 'product') {
			return;
		}
		if (empty(self::cf_get_fields())) {
			return;
		}
		// Reuse existing store-settings CSS which already has the meta box styles
		wp_enqueue_style(
			'smttool-store-settings-admin',
			SMTTOOL_URL . 'includes/modules/store-settings/assets/css/store-settings-admin.css',
			[],
			SMTTOOL_VERSION
		);
	}

	public static function cf_register_meta_boxes(): void {
		foreach (self::cf_get_fields() as $field) {
			$key = $field['key'] ?? '';
			if (!$key) {
				continue;
			}
			add_meta_box(
				'smttool_cf_' . $key,
				esc_html($field['label'] ?? $key),
				[__CLASS__, 'cf_render_meta_box'],
				'product',
				'normal',
				'default',
				['field' => $field]
			);
		}
	}

	public static function cf_render_meta_box(\WP_Post $post, array $meta_box): void {
		$field = $meta_box['args']['field'] ?? [];
		$key   = $field['key'] ?? '';
		$label = $field['label'] ?? $key;
		if (!$key) {
			return;
		}
		$value = get_post_meta($post->ID, '_smttool_cf_' . $key, true);
		wp_nonce_field('smttool_cf_save_' . $key, 'smttool_cf_nonce_' . $key);
		echo '<p class="description" style="margin-bottom:8px;">';
		printf(
			/* translators: %s: field label */
			esc_html__('Content for the "%s" tab. Leave empty to hide the tab on the frontend.', 'smt-toolkit'),
			esc_html($label)
		);
		echo '</p>';
		wp_editor(
			wp_kses_post($value),
			'smttool_cf_editor_' . $key,
			[
				'textarea_name' => 'smttool_cf_value[' . esc_attr($key) . ']',
				'textarea_rows' => 8,
				'media_buttons' => true,
				'teeny'         => false,
			]
		);
	}

	public static function cf_save_product_meta(int $post_id): void {
		if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
			return;
		}
		if (!current_user_can('edit_product', $post_id)) {
			return;
		}
		foreach (self::cf_get_fields() as $field) {
			$key = $field['key'] ?? '';
			if (!$key) {
				continue;
			}
			$nonce_name = 'smttool_cf_nonce_' . $key;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			if (!isset($_POST[$nonce_name])) {
				continue;
			}
			if (!wp_verify_nonce( // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				sanitize_key(wp_unslash($_POST[$nonce_name])),
				'smttool_cf_save_' . $key
			)) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$value = isset($_POST['smttool_cf_value'][$key])
				? wp_kses_post(wp_unslash($_POST['smttool_cf_value'][$key]))
				: '';
			if ($value === '') {
				delete_post_meta($post_id, '_smttool_cf_' . $key);
			} else {
				update_post_meta($post_id, '_smttool_cf_' . $key, $value);
			}
		}
	}

	public static function cf_add_product_tabs(array $tabs): array {
		global $product;
		if (!$product) {
			return $tabs;
		}
		$product_id = $product->get_id();
		$tab_priority = (int) apply_filters('smttool_custom_fields_first_tab_priority', 15);
		foreach (self::cf_get_fields() as $field) {
			$key   = $field['key'] ?? '';
			$label = $field['label'] ?? $key;
			if (!$key) {
				continue;
			}
			$value = get_post_meta($product_id, '_smttool_cf_' . $key, true);
			if (empty($value)) {
				continue;
			}
			$tabs['smttool_cf_' . $key] = [
				'title'    => esc_html($label),
				'priority' => $tab_priority++,
				'callback' => static function() use ($label, $value) {
					echo '<h2>' . esc_html($label) . '</h2>';
					echo '<div class="smttool-cf-tab-content">' . wp_kses_post(wpautop((string) $value)) . '</div>';
				},
			];
		}
		return $tabs;
	}

	/* ==========================================================
	   SHOP - ASSETS
	========================================================== */

	public static function enqueue_shop_assets(): void {

		if (is_admin()) return;

		$options = self::get_options();
		$shop    = $options['shop'] ?? [];
		$base    = SMTTOOL_URL . 'includes/modules/store-settings/assets/';

		if (empty($shop['no_css']) && self::shop_css_needed($options, $shop)) {
			wp_enqueue_style(
				'smttool-store-frontend',
				$base . 'css/store-settings-frontend.css',
				[],
				SMTTOOL_VERSION
			);
		}

		if (!empty($shop['show_variations'])) {
			wp_enqueue_script(
				'smttool-variations',
				$base . 'js/store-settings-variations.js',
				['jquery'],
				SMTTOOL_VERSION,
				true
			);
			wp_localize_script('smttool-variations', 'SMTTOOL_VARIATIONS', [
				'rest_url' => rest_url('smt/v1/product-variations'),
				'nonce'    => wp_create_nonce('wp_rest'),
				'i18n'     => [
					'select_options' => __('Select options', 'smt-toolkit'),
					'add_to_cart'    => __('Add to cart', 'smt-toolkit'),
					'added'          => __('Added to cart!', 'smt-toolkit'),
					'error'          => __('Could not add to cart.', 'smt-toolkit'),
					'unavailable'    => __('This combination is unavailable.', 'smt-toolkit'),
					'select_all'     => __('Please select all options.', 'smt-toolkit'),
					'close'          => __('Close', 'smt-toolkit'),
				],
			]);
		}

		if (!empty($shop['popup']['enabled'])) {
			$popup_pages     = $shop['popup']['pages'] ?? [];
			$current_context = self::get_page_context();

			// Only load the popup script on pages where the popup is configured to appear
			if (!empty($popup_pages) && $current_context && in_array($current_context, $popup_pages, true)) {
				wp_enqueue_script(
					'smttool-popup',
					$base . 'js/store-settings-popup.js',
					[],
					SMTTOOL_VERSION,
					true
				);
				wp_localize_script('smttool-popup', 'SMTTOOL_POPUP', [
					'settings' => [
						'pages'     => $popup_pages,
						'content'   => $shop['popup']['content']  ?? '',
						'delay'     => (int) ($shop['popup']['delay']  ?? 3),
						'btn1_text' => $shop['popup']['btn1_text'] ?? '',
						'btn1_url'  => $shop['popup']['btn1_url']  ?? '',
						'btn2_text' => $shop['popup']['btn2_text'] ?? '',
					],
					'context'  => $current_context,
				]);
			}
		}
	}

	/* ==========================================================
	   SHOP - CSS NEEDED CHECK
	========================================================== */

	/**
	 * Returns true when at least one store-settings visual feature that requires
	 * the frontend CSS is active on the current page.
	 *
	 * Avoids loading the stylesheet on pages/sites where none of the badge,
	 * display-attribute, or popup features are configured.
	 *
	 * @param array $options Full store-settings options array.
	 * @param array $shop    $options['shop'] sub-array (already extracted by caller).
	 */
	protected static function shop_css_needed(array $options, array $shop): bool {

		// Any active badge type -> CSS needed on every page that renders products.
		$badge_cfg = $options['badges'] ?? [];
		foreach (['onsale', 'new', 'sold_out', 'featured', 'attribute', 'best_seller'] as $k) {
			if (!empty($badge_cfg[$k]['enabled'])) {
				return true;
			}
		}

		// Display attribute feature on archive pages.
		if (!empty($shop['display_attribute_enabled']) && !empty($shop['display_attribute'])) {
			return true;
		}

		// Popup - only on the page contexts where it is configured to appear.
		if (!empty($shop['popup']['enabled'])) {
			$popup_pages = $shop['popup']['pages'] ?? [];
			$ctx         = self::get_page_context();
			if ($ctx && in_array($ctx, $popup_pages, true)) {
				return true;
			}
		}

		return false;
	}

	/* ==========================================================
	   SHOP - PAGE CONTEXT HELPER
	========================================================== */

	protected static function get_page_context(): string {
		if (is_front_page()) return 'home';
		if (function_exists('is_shop') && (is_shop() || is_product_category() || is_product_tag())) return 'archive';
		if (function_exists('is_cart') && is_cart()) return 'cart';
		if (function_exists('is_checkout') && is_checkout() && function_exists('is_order_received_page') && !is_order_received_page()) return 'checkout';
		if (function_exists('is_order_received_page') && is_order_received_page()) return 'thank_you';
		return '';
	}

	/* ==========================================================
	   SHOP - CUSTOM SORTING
	========================================================== */

	public static function add_custom_orderby_options(array $options): array {

		$shop    = self::get_options()['shop'] ?? [];
		$sorting = $shop['custom_sorting'] ?? [];

		if (in_array('discount', $sorting, true)) {
			$options['discount'] = __('Sort by Discount', 'smt-toolkit');
		}
		if (in_array('name_az', $sorting, true)) {
			$options['name_az'] = __('Sort by Name: A -> Z', 'smt-toolkit');
		}
		if (in_array('best_selling', $sorting, true)) {
			$options['best_selling'] = __('Sort by Best Selling', 'smt-toolkit');
		}

		return $options;
	}

	public static function apply_custom_ordering_args(array $args): array {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : '';

		if ($orderby === 'discount') {
			$args['orderby']  = '_smttool_discount_sort';
			$args['order']    = 'DESC';
			$args['meta_key'] = ''; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		} elseif ($orderby === 'name_az') {
			$args['orderby'] = 'title';
			$args['order']   = 'ASC';
		} elseif ($orderby === 'best_selling') {
			$args['orderby']  = 'meta_value_num';
			$args['order']    = 'DESC';
			$args['meta_key'] = 'total_sales'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}

		return $args;
	}

	protected static function best_seller_cache_version(): int {
		return max(1, absint(get_option('smttool_best_seller_cache_ver', 1)));
	}

	/**
	 * Invalidate cached best-seller IDs. Wired to woocommerce_order_status_completed.
	 * Bumps a cache-version salt instead of deleting transients with direct SQL —
	 * the SQL approach was a silent no-op on hosts with a persistent object
	 * cache, where transients never live in wp_options. Old versioned entries
	 * expire naturally via their hour-long TTL.
	 */
	public static function invalidate_best_seller_cache(): void {
		update_option('smttool_best_seller_cache_ver', self::best_seller_cache_version() + 1, false);
	}

	public static function apply_discount_sort_clauses(array $clauses, \WP_Query $query): array {

		if ($query->get('orderby') !== '_smttool_discount_sort' || is_admin()) {
			return $clauses;
		}

		// Idempotency: if the JOIN aliases already exist (filter fired twice
		// in one query), skip — duplicate joins would error or silently slow
		// the query down.
		if (strpos((string) ($clauses['join'] ?? ''), 'smttool_reg_pm') !== false) {
			return $clauses;
		}

		global $wpdb;

		$clauses['join'] .=
			" LEFT JOIN {$wpdb->postmeta} AS smttool_reg_pm ON (smttool_reg_pm.post_id = {$wpdb->posts}.ID AND smttool_reg_pm.meta_key = '_regular_price')" .
			" LEFT JOIN {$wpdb->postmeta} AS smttool_prc_pm ON (smttool_prc_pm.post_id = {$wpdb->posts}.ID AND smttool_prc_pm.meta_key = '_price')";

		$clauses['orderby'] =
			"CASE WHEN CAST(smttool_reg_pm.meta_value AS DECIMAL(10,2)) > 0 " .
			"THEN (CAST(smttool_reg_pm.meta_value AS DECIMAL(10,2)) - CAST(smttool_prc_pm.meta_value AS DECIMAL(10,2))) " .
			"/ CAST(smttool_reg_pm.meta_value AS DECIMAL(10,2)) ELSE 0 END DESC";

		// Prevent duplicate rows from multiple postmeta entries per product
		$clauses['groupby'] = "{$wpdb->posts}.ID";

		return $clauses;
	}

	/* ==========================================================
	   SHOP - DISPLAY ATTRIBUTE ON ARCHIVE
	========================================================== */

	public static function render_display_attribute( int $product_id = 0 ): void {

		if (is_admin()) return;

		$options = self::get_options();
		$shop    = $options['shop'] ?? [];

		if (empty($shop['display_attribute_enabled']) || empty($shop['display_attribute'])) {
			return;
		}

		$taxonomy = $shop['display_attribute'];

		if (!taxonomy_exists($taxonomy)) return;

		// Resolve the product without mutating the global $product.
		if ($product_id) {
			$current = wc_get_product($product_id);
		} else {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			global $product;
			$current = $product instanceof WC_Product ? $product : wc_get_product(get_the_ID());
		}

		if (!$current instanceof WC_Product) return;

		$terms = get_the_terms($current->get_id(), $taxonomy);
		if (!$terms || is_wp_error($terms)) return;

		// Cache the taxonomy label for the loop - $taxonomy is constant per request
		// and get_taxonomy() is called once instead of once per product card.
		static $smttool_display_tax_label = null;
		if ($smttool_display_tax_label === null) {
			$tax_obj              = get_taxonomy($taxonomy);
			$smttool_display_tax_label = $tax_obj ? $tax_obj->labels->singular_name : '';
		}
		$label = $smttool_display_tax_label;
		$names = array_values(array_filter(array_map('strval', wp_list_pluck($terms, 'name'))));

		if (empty($names)) {
			return;
		}

		$compact = (bool) apply_filters('smttool_display_attribute_compact', true, $current, $taxonomy, $names);
		$show_compact = $compact && count($names) > 1;

		// Same filterable compact classes as SMTTOOL_Badges so themes that style
		// chips and badges can register one filter and cover both.
		$hidden_class  = (string) apply_filters('smttool_compact_hidden_class',  'smt-compact-hidden');
		$count_class   = (string) apply_filters('smttool_compact_count_class',   'smt-compact-count');
		$tooltip_class = (string) apply_filters('smttool_compact_tooltip_class', 'smt-compact-tooltip');

		echo '<div class="smt-archive-attribute">';
		if ($label) {
			echo '<span class="smt-archive-attribute-label">' . esc_html($label) . ': </span>';
		}

		echo '<span class="smt-archive-attribute-chips"';
		if ($show_compact) {
			echo ' data-tooltip="' . esc_attr(implode(' ', $names)) . '" aria-label="' . esc_attr(implode(', ', $names)) . '"';
		}
		echo '>';

		foreach ($names as $index => $name) {
			$classes = 'smt-archive-attribute-chip';
			if ($show_compact && $index > 0) {
				$classes .= ' ' . $hidden_class;
			}
			echo '<span class="' . esc_attr($classes) . '">' . esc_html($name) . '</span>';

			if ($show_compact && $index === 0) {
				echo '<span class="' . esc_attr( 'smt-archive-attribute-chip ' . $count_class ) . '">+' . esc_html((string) (count($names) - 1)) . '</span>';
			}
		}

		if ($show_compact) {
			echo '<span class="' . esc_attr( $tooltip_class ) . '" aria-hidden="true">';
			foreach ($names as $name) {
				echo '<span>' . esc_html($name) . '</span>';
			}
			echo '</span>';
		}

		echo '</span>';
		echo '</div>';
	}

	/* ==========================================================
	   SHOP - POPUP HTML
	========================================================== */

	public static function render_popup_html(): void {

		$options = self::get_options();
		$shop    = $options['shop'] ?? [];

		if (empty($shop['popup']['enabled'])) return;

		$pages = $shop['popup']['pages'] ?? [];
		if (empty($pages)) return;

		$context = self::get_page_context();
		if (!in_array($context, $pages, true)) return;

		$content  = $shop['popup']['content']  ?? '';
		$btn1_txt = $shop['popup']['btn1_text'] ?? '';
		$btn1_url = $shop['popup']['btn1_url']  ?? '';
		$btn2_txt = $shop['popup']['btn2_text'] ?? '';
		?>
		<div id="smt-popup-overlay" class="smt-popup-overlay" hidden>
			<div class="smt-popup-box" role="dialog" aria-modal="true">
				<button class="smt-popup-close" type="button" aria-label="<?php esc_attr_e('Close', 'smt-toolkit'); ?>">
					<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
				</button>
				<div class="smt-popup-content">
					<?php echo wp_kses_post($content); ?>
				</div>
				<?php if ($btn1_txt || $btn2_txt): ?>
				<div class="smt-popup-actions">
					<?php if ($btn1_txt && $btn1_url): ?>
						<a class="smt-popup-btn smt-popup-btn-primary"
							href="<?php echo esc_url($btn1_url); ?>"
							target="_blank"
							rel="noopener noreferrer"
						><?php echo esc_html($btn1_txt); ?></a>
					<?php elseif ($btn1_txt): ?>
						<button class="smt-popup-btn smt-popup-btn-primary smt-popup-dismiss" type="button">
							<?php echo esc_html($btn1_txt); ?>
						</button>
					<?php endif; ?>
					<?php if ($btn2_txt): ?>
						<button class="smt-popup-btn smt-popup-btn-secondary smt-popup-dismiss" type="button">
							<?php echo esc_html($btn2_txt); ?>
						</button>
					<?php endif; ?>
				</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/* ==========================================================
	   SHOP - VARIATIONS REST ENDPOINT
	========================================================== */

	public static function handle_variations_request(\WP_REST_Request $request) {

		$product_id = absint($request->get_param('id'));
		if (!$product_id) {
			return new WP_Error('invalid', __('Product ID required.', 'smt-toolkit'), ['status' => 400]);
		}

		$product = wc_get_product($product_id);
		$variable_type = class_exists('Automattic\\WooCommerce\\Enums\\ProductType')
			? Automattic\WooCommerce\Enums\ProductType::VARIABLE
			: 'variable';
		if (!$product || !$product->is_type($variable_type) || !$product->is_visible() || post_password_required($product_id)) {
			return new WP_Error('not_found', __('Variable product not found.', 'smt-toolkit'), ['status' => 404]);
		}

		// Attributes (for building selects)
		$raw_attrs = $product->get_variation_attributes();
		$attr_data = [];
		foreach ($raw_attrs as $attr_name => $options) {
			$taxonomy = $attr_name;
			$label    = wc_attribute_label($attr_name, $product);
			$terms    = [];
			if (taxonomy_exists($taxonomy) && !empty($options)) {
				// One get_terms() call per attribute (slug IN (...)) instead of
				// one get_term_by() per slug - eliminates the N+1 pattern.
				$fetched = get_terms([
					'taxonomy'   => $taxonomy,
					'slug'       => array_values($options),
					'hide_empty' => false,
				]);
				$slug_map = [];
				if (!is_wp_error($fetched)) {
					foreach ($fetched as $t) {
						$slug_map[$t->slug] = $t->name;
					}
				}
				foreach ($options as $slug) {
					$terms[] = [
						'slug'  => $slug,
						'label' => $slug_map[$slug] ?? ucfirst(str_replace('-', ' ', $slug)),
					];
				}
			} else {
				foreach ($options as $opt) {
					$terms[] = ['slug' => $opt, 'label' => $opt];
				}
			}
			$attr_data[] = [
				'name'    => $attr_name,
				'label'   => $label,
				'options' => $terms,
			];
		}

		// Variations are intentionally capped to avoid huge payloads.
		$all_variation_ids = $product->get_children();
		$variation_limit   = 100;
		if (count($all_variation_ids) > $variation_limit) {
			return new WP_Error(
				'too_many_variations',
				__('This product has too many variations for Quick View.', 'smt-toolkit'),
				[
					'status' => 422,
					'limit'  => $variation_limit,
					'total'  => count($all_variation_ids),
				]
			);
		}

		$variation_ids = $all_variation_ids;
		// Prime post + post-meta caches in one go so wc_get_product() in the
		// loop below does not issue per-variation SQL. (The third argument
		// already primes the meta cache.)
		if (!empty($variation_ids)) {
			_prime_post_caches($variation_ids, true, true);
		}
		$variations    = [];
		$hide_unavailable = 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' );
		foreach ($variation_ids as $var_id) {
			$var = wc_get_product($var_id);
			if (!$var || !$var->variation_is_visible() || ( $hide_unavailable && ! $var->is_in_stock() ) ) continue;

			$image_id  = $var->get_image_id() ?: $product->get_image_id();
			$image_url = wp_get_attachment_image_url($image_id, 'woocommerce_single') ?: '';

			$variations[] = [
				'id'             => $var_id,
				'attributes'     => $var->get_variation_attributes(),
				'price_html'     => $var->get_price_html(),
				'price'          => (float) $var->get_price(),
				'image'          => $image_url,
				'is_in_stock'    => $var->is_in_stock(),
				'is_purchasable' => $var->is_purchasable(),
			];
		}

		$main_image = wp_get_attachment_image_url($product->get_image_id(), 'woocommerce_single') ?: '';

		return [
			'id'         => $product_id,
			'name'       => $product->get_name(),
			'image'      => $main_image,
			'price_html' => $product->get_price_html(),
			'permalink'  => get_permalink($product_id),
			'attributes' => $attr_data,
			'variations' => $variations,
		];
	}

	/* =====================================================
	   CHECKOUT HELPERS — phone mask + Nova Poshta picker
	===================================================== */

	/**
	 * Enqueue the front-end helper bundle only on checkout pages and only when
	 * at least one of the two helpers is enabled.
	 */
    // enqueue_checkout_helpers() is provided by SMTTOOL_Store_Settings_Checkout.

	/* ---------- REST handlers ---------- */

    // handle_np_cities_request() is provided by SMTTOOL_Store_Settings_Checkout.

    // handle_np_warehouses_request() is provided by SMTTOOL_Store_Settings_Checkout.

	/* ---------- Order meta ----------
	 *
	 * The visible address (city + warehouse description) is stored in the
	 * standard billing_city / billing_address_2 fields by WooCommerce — we
	 * do NOT duplicate them in order meta and do NOT render them in admin.
	 *
	 * We only persist the Nova Poshta REFs (UUID-style identifiers) — these
	 * are not duplicates of any standard field and are required to talk to
	 * the NP API later for shipping label generation, tracking, etc.
	 */
    // save_np_refs_on_order() is provided by SMTTOOL_Store_Settings_Checkout.
}
