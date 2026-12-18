<?php

if (!defined('ABSPATH')) exit;

class SMTTOOL_Module_Loader {
    private static array $failures = [];

    public static function notices(): void {
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) || ! self::$failures ) return;
        echo '<div class="notice notice-error"><p>';
        echo esc_html__( 'SMT Toolkit could not initialize these modules. Check the server log and database permissions:', 'smt-toolkit' ) . ' ' . esc_html( implode( ', ', array_unique( self::$failures ) ) );
        echo '</p></div>';
    }

    private static $modules = [];

	private static array $version_checked = [];

    public static function init() {
        add_action( 'admin_notices', [ __CLASS__, 'notices' ] );
        self::register_modules();
        self::init_enabled_modules();
    }

    /**
     * Register all modules and metadata.
     * No module files loaded here.
     */
    private static function register_modules() {

        self::$modules = [

            'monopay' => [
                'file' => SMTTOOL_PATH . 'includes/modules/monopay/class-monopay-module.php',
                'class' => 'SMTTOOL_Monopay_Module',
                'title' => 'Monopay',
                'description' => 'Card payments through plata by mono, verified callbacks and payment status reconciliation.',
                'icon' => 'dashicons-money-alt',
                'requires' => 'woocommerce',
            ],
            'liqpay' => [
                'file' => SMTTOOL_PATH . 'includes/modules/liqpay/class-liqpay-module.php',
                'class' => 'SMTTOOL_Liqpay_Module',
                'title' => 'LiqPay',
                'description' => 'LiqPay payments, verified callbacks and payment status reconciliation.',
                'icon' => 'dashicons-money-alt',
                'requires' => 'woocommerce',
            ],

            'crm_integration' => [
                'file'        => SMTTOOL_PATH . 'includes/modules/crm-integration/class-crm-integration-module.php',
                'class'       => 'SMTTOOL_CRM_Integration_Module',
                'title'       => 'CRM Integration',
                'description' => 'Connect CRM through a dedicated service role and a read-only API. Manage connection access here; configure synchronization in CRM.',
                'icon'        => 'dashicons-networking',
                'requires'    => 'woocommerce',
                'has_settings'=> true,
            ],

            'product_feeds' => [
                'file'        => SMTTOOL_PATH . 'includes/modules/product-feeds/class-product-feeds-module.php',
                'class'       => 'SMTTOOL_Product_Feeds_Module',
                'title'       => 'Product Feeds',
                'description' => 'Publish one YML feed for Oberemo, Hotline, E-Katalog and Price.ua.',
                'icon'        => 'dashicons-rss',
                'requires'    => 'woocommerce',
            ],

            'discounts' => [
                'file'        => SMTTOOL_PATH . 'includes/modules/discounts/class-discounts-module.php',
                'class'       => 'SMTTOOL_Discounts_Module',
                'title'       => 'Discount Engine',
                'description' => 'Advanced scheduled discount rules with priorities.',
                'icon'        => 'dashicons-tag',
				'requires'    => 'woocommerce',
            ],
			
			'gdi' => [
                'file'        => SMTTOOL_PATH . 'includes/modules/google-drive-importer/class-gdi-module.php',
                'class'       => 'SMTTOOL_GDI_Module',
                'title'       => 'Product Importer',
                'description' => 'Import products and images from Google Drive folders.',
                'icon'        => 'dashicons-cloud-upload',
				'requires'    => 'woocommerce',
            ],
			
			'ajax_archive' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/ajax-archive/class-ajax-archive-module.php',
				'class'       => 'SMTTOOL_Ajax_Archive_Module',
				'title'       => 'Ajax Engine',
				'description' => 'AJAX archive filters, pagination, sorting, My Account tabs, single-page add-to-cart and Quick View modal.',
				'icon'        => 'dashicons-filter',
				'requires'    => 'woocommerce',
			],
			
			'svg_registry' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/svg-registry/class-svg-registry-module.php',
				'class'       => 'SMTTOOL_SVG_Registry_Module',
				'title'       => 'Centralized SVG',
				'description' => 'Centralized sanitized SVG registry for badges and UI elements.',
				'icon'        => 'dashicons-format-image',
			],
			
			'store_settings' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/store-settings/class-store-settings-module.php',
				'class'       => 'SMTTOOL_Store_Settings_Module',
				'title'       => 'Store Configuration',
				'description' => 'Centralized store behavior, performance and UI configuration.',
				'icon'        => 'dashicons-admin-generic',
				'requires'    => 'woocommerce',
			],
			
			'translit' => [
                'file'        => SMTTOOL_PATH . 'includes/modules/transliteration/class-translit-module.php',
                'class'       => 'SMTTOOL_Translit_Module',
                'title'       => 'Transliteration',
                'description' => 'Convert Non-Latin text (products, categories, slugs) into Latin.',
                'icon'        => 'dashicons-translation',
            ],
			
			'role_pricing' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/role-pricing/class-role-pricing-module.php',
				'class'       => 'SMTTOOL_Role_Pricing_Module',
				'title'       => 'Role-Based Pricing',
				'description' => 'Wholesale and role-specific prices. Percent discount or fixed per-product pricing for logged-in customers.',
				'icon'        => 'dashicons-groups',
				'requires'    => 'woocommerce',
			],

			'social' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/social/class-social-module.php',
				'class'       => 'SMTTOOL_Social_Module',
				'title'       => 'Social',
				'description' => 'Auto-posting, share buttons, social login, Instagram feed and CTA contact widget.',
				'icon'        => 'dashicons-share',
			],

			'newsletter' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/newsletter/class-newsletter-module.php',
				'class'       => 'SMTTOOL_Newsletter_Module',
				'title'       => 'Newsletter',
				'description' => 'Send rich HTML newsletters to customers individually or by role. Subscription management on registration and My Account.',
				'icon'        => 'dashicons-email-alt',
			],

			'abandon_cart' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/abandon-cart/class-abandon-cart-module.php',
				'class'       => 'SMTTOOL_Abandon_Cart_Module',
				'title'       => 'Abandon Cart',
				'description' => 'Automatically remind logged-in customers who left items in their cart. Multiple reminder emails with individual templates and delay intervals.',
				'icon'        => 'dashicons-cart',
				'requires'    => 'woocommerce',
			],

			'wishlist' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/wishlist/class-wishlist-module.php',
				'class'       => 'SMTTOOL_Wishlist_Module',
				'title'       => 'Wishlist',
				'description' => 'Let customers save favourite products to wishlists, share them via link, and manage multiple wishlists from My Account.',
				'icon'        => 'dashicons-heart',
				'requires'    => 'woocommerce',
			],

			'ai_search' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/ai-search/class-ai-search-module.php',
				'class'       => 'SMTTOOL_AI_Search_Module',
				'title'       => 'Smart AI Search',
				'description' => 'Natural language product search powered by OpenAI. Converts user intent into WooCommerce filters automatically.',
				'icon'        => 'dashicons-search',
				'requires'    => 'woocommerce',
			],

			'rewards' => [
				'file'        => SMTTOOL_PATH . 'includes/modules/rewards/class-rewards-module.php',
				'class'       => 'SMTTOOL_Rewards_Module',
				'title'       => 'Rewards',
				'description' => 'Points-based loyalty programme. Customers earn points on completed orders and can redeem them at checkout.',
				'icon'        => 'dashicons-star-filled',
				'requires'    => 'woocommerce',
			],
        ];
    }

    /**
     * Load & initialize only enabled modules.
     */
    private static function init_enabled_modules() {

        $enabled = SMTTOOL_Data_Provider::get_modules();

        foreach (self::$modules as $key => $mod) {

            if (empty($enabled[$key])) {
                continue;
            }
			
			// Dependency check
			if (($mod['requires'] ?? '') === 'woocommerce' && !class_exists('WooCommerce')) {
				continue;
			}

            // Load file only now
            if (!empty($mod['file']) && file_exists($mod['file'])) {
                require_once $mod['file'];
            }

            // Create module instance
            if (!class_exists($mod['class'])) {
				continue;
			}

			$class = $mod['class'];

			// DB install / upgrade (module-owned)
			if (!isset(self::$version_checked[$key])) {
				self::$version_checked[$key] = true;

				try {
					if (method_exists($class, 'install') && method_exists($class, 'db_version') && method_exists($class, 'db_option_key')) {
						$stored = SMTTOOL_Data_Provider::get_option( $class::db_option_key(), '0' );
						if (version_compare($stored, $class::db_version(), '<')) {
							$class::install();
							SMTTOOL_Data_Provider::update_option( $class::db_option_key(), $class::db_version() );
						}
					}
				} catch (Throwable $e) {
					self::$failures[] = $key;
					if (defined('WP_DEBUG') && WP_DEBUG) {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
						error_log('SMT Toolkit: failed to install/update module "' . $key . '": ' . $e->getMessage());
					}
					continue;
				}
			}

			// Init module
			try {
				$instance = new $class();

				if (method_exists($instance, 'init')) {
					$instance->init();
				}

				self::$modules[$key]['instance'] = $instance;
			} catch (Throwable $e) {
				self::$failures[] = $key;
				if (defined('WP_DEBUG') && WP_DEBUG) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log('SMT Toolkit: failed to initialize module "' . $key . '": ' . $e->getMessage());
				}
				continue;
			}
        }
    }

    /**
     * Return modules (with metadata + instance if active)
     */
    public static function get_modules() {
        // Registration happens at plugins_loaded. Resolve labels only after WordPress permits textdomain loading.
        if ( ! did_action( 'init' ) || ! self::$modules ) return self::$modules;
        $modules = self::$modules;
        $modules['monopay']['description'] = __('Card payments through plata by mono, verified callbacks and payment status reconciliation.', 'smt-toolkit');
        $modules['liqpay']['description'] = __('LiqPay payments, verified callbacks and payment status reconciliation.', 'smt-toolkit');
        $modules['crm_integration']['title'] = __('CRM Integration', 'smt-toolkit');
        $modules['crm_integration']['description'] = __('Connect CRM through a dedicated service role and a read-only API. Manage connection access here; configure synchronization in CRM.', 'smt-toolkit');
        $modules['product_feeds']['title'] = __( 'Product Feeds', 'smt-toolkit' );
        $modules['product_feeds']['description'] = __( 'Publish one YML feed for Oberemo, Hotline, E-Katalog and Price.ua.', 'smt-toolkit' );
        return $modules;
    }

    /**
     * Check if module is enabled
     */
    public static function is_enabled( string $key ): bool {
		return SMTTOOL_Data_Provider::is_module_enabled( $key );
    }
}
