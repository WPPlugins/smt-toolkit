<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Store_Settings_Ajax {

    const AJAX_SCAN_ACTION = 'smttool_store_settings_scan_assets';
    const AJAX_SAVE_ACTION = 'smttool_store_settings_save';
    const OPTION_KEY       = 'smttool_store_settings';

    public static function init(): void {

        add_action('wp_ajax_' . self::AJAX_SCAN_ACTION, [__CLASS__, 'scan_assets']);
        add_action('wp_ajax_' . self::AJAX_SAVE_ACTION, [__CLASS__, 'save_settings']);
		add_action('wp_ajax_smttool_store_settings_reset_checkout', [__CLASS__, 'reset_checkout']);
		add_action('wp_ajax_smttool_cf_delete', [__CLASS__, 'cf_delete']);
		add_action('wp_ajax_smttool_store_settings_get_attr_terms', [__CLASS__, 'get_attr_terms']);
    }

    /* ===================================================
     * SAVE ALL SETTINGS
     * =================================================== */

    public static function save_settings(): void {

		check_ajax_referer('smttool_store_settings_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		$incoming = isset($_POST['smttool_store_settings'])
			// Sanitized Individually
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			? wp_unslash($_POST['smttool_store_settings'])
			: null;

		if (!is_array($incoming)) {
			wp_send_json_error(['message' => 'invalid_payload'], 400);
			return;
		}

		foreach ( $incoming as $section ) {
			if ( ! is_array( $section ) ) {
				wp_send_json_error( [ 'message' => 'invalid_payload' ], 400 );
				return;
			}
		}
		$lock = self::lock_settings();
		try {
			$stored = SMTTOOL_Data_Provider::get_store_settings();
			$was_excluded = ! empty( $stored['shop']['out_of_stock_sitemap'] );
			$brands_were_disabled = ! empty( $stored['cleanup']['woocommerce_brands'] );

			// --- OTHER BLOCKS (DIRECT SAVE, NO DEFAULTS) ---
			foreach (['dequeue', 'inline', 'cleanup'] as $block) {
				if (isset($incoming[$block])) {
					$stored[$block] = self::sanitize_recursive($incoming[$block]);
				}
			}

			if (isset($incoming['analytics'])) {
				$stored['analytics'] = self::sanitize_analytics_settings($incoming['analytics']);
			}

			if (isset($incoming['checkout'])) {
				$stored['checkout'] = self::sanitize_checkout_settings($incoming['checkout']);
			}

			if (isset($incoming['checkout_helpers'])) {
				$stored['checkout_helpers'] = self::sanitize_checkout_helpers($incoming['checkout_helpers']);
			}

			if (isset($incoming['badges'])) {
				$stored['badges'] = self::sanitize_badges($incoming['badges']);
			}

			if (isset($incoming['shop'])) {
				$stored['shop'] = self::sanitize_shop($incoming['shop']);
			}

			if (isset($incoming['customization'])) {
				$stored['customization'] = SMTTOOL_Store_Settings_Customization::sanitize($incoming['customization']);
			}
			if ( SMTTOOL_Data_Provider::update_store_settings( $stored ) && $was_excluded !== ! empty( $stored['shop']['out_of_stock_sitemap'] ) ) {
				SMTTOOL_Store_Settings_Stock_SEO::invalidate_sitemap();
			}

			if ( class_exists( 'SMTTOOL_Store_Settings_Analytics' ) ) {
				SMTTOOL_Store_Settings_Analytics::cleanup_disabled_facebook_heartbeats();
			}

			// Custom fields stored in their own option
			if (isset($incoming['custom_fields'])) {
				SMTTOOL_Data_Provider::update_custom_fields(self::sanitize_custom_fields($incoming['custom_fields']));
			}

			if ( isset( $incoming['cleanup'] ) ) {
				if ( ! empty( $stored['cleanup']['woocommerce_brands'] ) ) {
					update_option( 'wc_feature_woocommerce_brands_enabled', 'no' );
				} elseif ( $brands_were_disabled ) {
					delete_option( 'wc_feature_woocommerce_brands_enabled' );
				}
			}
		} finally {
			SMTTOOL_Concurrency::release( $lock );
		}

		wp_send_json_success(['message' => 'saved']);
	}

	private static function lock_settings(): array {
		for ( $attempt = 0; $attempt < 10; $attempt++ ) {
			$lock = SMTTOOL_Concurrency::acquire( self::OPTION_KEY, MINUTE_IN_SECONDS );
			if ( $lock ) {
				// Another request may have saved after this request bootstrapped the module.
				foreach ( [ 'alloptions', 'notoptions', self::OPTION_KEY, SMTTOOL_Data_Provider::OPT_CUSTOM_FIELDS ] as $key ) {
					wp_cache_delete( $key, 'options' );
				}
				SMTTOOL_Cache::forget( 'opt.' . self::OPTION_KEY );
				SMTTOOL_Cache::forget( 'opt.' . SMTTOOL_Data_Provider::OPT_CUSTOM_FIELDS );
				return $lock;
			}
			usleep( 100000 );
		}
		wp_send_json_error( [ 'message' => __( 'Another save is in progress. Please try again in a moment.', 'smt-toolkit' ) ], 409 );
	}
	
	private static function sanitize_analytics_settings($input): array {

		$input = is_array($input) ? $input : [];

		$trigger = isset($input['trigger']) ? sanitize_key($input['trigger']) : 'interaction';
		if (!in_array($trigger, ['interaction', 'delay'], true)) {
			$trigger = 'interaction';
		}

		$delay = isset($input['delay']) ? absint($input['delay']) : 3000;

		return [
			'google_enabled'        => !empty($input['google_enabled']) ? 1 : 0,
			'google_measurement_id' => isset($input['google_measurement_id'])
				? sanitize_text_field($input['google_measurement_id'])
				: '',
			'google_ads_id'         => isset($input['google_ads_id'])
				? sanitize_text_field($input['google_ads_id'])
				: '',
			'facebook_enabled'      => !empty($input['facebook_enabled']) ? 1 : 0,
			'facebook_pixel_id'     => isset($input['facebook_pixel_id'])
				? sanitize_text_field($input['facebook_pixel_id'])
				: '',
			'facebook_disabled_heartbeats' => array_values(
				array_intersect(
					[ '5_minute', 'hourly', 'daily' ],
					array_map( 'sanitize_key', (array) ( $input['facebook_disabled_heartbeats'] ?? [] ) )
				)
			),
			'trigger'               => $trigger,
			'delay'                 => $delay,
			'exclude_pages'         => !empty($input['exclude_pages']) ? 1 : 0,
		];
	}
	
	protected static function sanitize_badges(array $badges): array {

		$out = [];
		$needs_recompile = false;

		$allowed_keys = ['onsale','new','sold_out','featured','best_seller','attribute'];

		if (!class_exists('SMTTOOL_SVG_Registry_Store')) {
			require_once SMTTOOL_PATH . 'includes/modules/svg-registry/class-svg-registry-store.php';
		}

		foreach ($badges as $key => $data) {

			$key = sanitize_key((string) $key);

			if (!in_array($key, $allowed_keys, true)) {
				continue;
			}

			if (!is_array($data)) {
				continue;
			}

			$clean = [];

			$clean['enabled'] = !empty($data['enabled']) ? 1 : 0;

			// SVG toggle (save to options too)
			$use_svg = !empty($data['use_svg']);
			$clean['use_svg'] = $use_svg ? 1 : 0;

			// Compact text / emoji
			$badge = '';
			if (isset($data['badge'])) {
				$badge = sanitize_text_field($data['badge']);
			}
			$clean['badge'] = $badge;

			// Extra settings
			if ($key === 'new') {
				$days = isset($data['days']) ? (int) $data['days'] : 0;
				$clean['days'] = max(1, $days);
			}

			if ($key === 'best_seller') {
				$limit = isset($data['limit']) ? (int) $data['limit'] : 0;
				$clean['limit'] = max(1, $limit);
			}

			if ($key === 'attribute') {
				$clean['attribute_name']  = isset($data['attribute_name'])
					? sanitize_key($data['attribute_name'])
					: '';
				$clean['attribute_value'] = isset($data['attribute_value'])
					? sanitize_title($data['attribute_value'])
					: '';
			}

			// --- Sync selector with SVG Registry ---
			$selector = '.smt-badge.' . $key;

			if ($use_svg) {
				SMTTOOL_SVG_Registry_Store::ensure_selector($selector);
			} else {
				$removed = SMTTOOL_SVG_Registry_Store::remove_selector($selector);
				if ($removed) {
					$needs_recompile = true;
				}
			}

			$out[$key] = $clean;
		}

		// One-time recompile if needed
		if ($needs_recompile && class_exists('SMTTOOL_SVG_Registry_Frontend')) {
			SMTTOOL_SVG_Registry_Frontend::recompile_now();
		}

		return $out;
	}

	/* ===================================================
	 * SHOP SETTINGS
	 * =================================================== */

	protected static function sanitize_shop(array $input): array {

		$allowed_sorting = ['discount', 'name_az', 'best_selling'];
		$raw_sorting = isset($input['custom_sorting']) && is_array($input['custom_sorting'])
			? $input['custom_sorting']
			: [];
		$sorting = array_values(array_intersect(
			array_map('sanitize_key', $raw_sorting),
			$allowed_sorting
		));

		$allowed_pages = ['home', 'archive', 'cart', 'checkout', 'thank_you'];
		$raw_pages = isset($input['popup']['pages']) && is_array($input['popup']['pages'])
			? $input['popup']['pages']
			: [];
		$popup_pages = array_values(array_intersect(
			array_map('sanitize_key', $raw_pages),
			$allowed_pages
		));

		return [
			'no_css' => !empty($input['no_css']) ? 1 : 0,
			'out_of_stock_noindex' => in_array( $input['out_of_stock_noindex'] ?? null, [ 1, '1' ], true ) ? 1 : 0,
			'out_of_stock_sitemap' => in_array( $input['out_of_stock_sitemap'] ?? null, [ 1, '1' ], true ) ? 1 : 0,

			'custom_sorting' => $sorting,

			'show_variations' => !empty($input['show_variations']) ? 1 : 0,

			'display_attribute_enabled' => !empty($input['display_attribute_enabled']) ? 1 : 0,
			'display_attribute'         => isset($input['display_attribute'])
				? sanitize_key($input['display_attribute'])
				: '',

			'popup' => [
				'enabled'   => !empty($input['popup']['enabled']) ? 1 : 0,
				'pages'     => $popup_pages,
				'content'   => isset($input['popup']['content'])
					? wp_kses_post($input['popup']['content'])
					: '',
				'delay'     => isset($input['popup']['delay'])
					? max(0, (int) $input['popup']['delay'])
					: 3,
				'btn1_text' => isset($input['popup']['btn1_text'])
					? sanitize_text_field($input['popup']['btn1_text'])
					: '',
				'btn1_url'  => isset($input['popup']['btn1_url'])
					? esc_url_raw($input['popup']['btn1_url'])
					: '',
				'btn2_text' => isset($input['popup']['btn2_text'])
					? sanitize_text_field($input['popup']['btn2_text'])
					: '',
			],
		];
	}

    /* ===================================================
     * GET ATTRIBUTE TERMS (lazy-load for badge value select)
     * =================================================== */

    public static function get_attr_terms(): void {

        check_ajax_referer('smttool_store_settings_nonce', 'nonce');
        if (!current_user_can(SMTTOOL_CAPABILITY)) {
            wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
            return;
        }

        $taxonomy = sanitize_key(wp_unslash($_POST['taxonomy'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Missing

        if (!$taxonomy || strpos($taxonomy, 'pa_') !== 0) {
            wp_send_json_error(['message' => __('Invalid taxonomy.', 'smt-toolkit')]);
            return;
        }

        if (!function_exists('wc_get_attribute_taxonomies')) {
            wp_send_json_error(['message' => __('WooCommerce not active.', 'smt-toolkit')]);
            return;
        }

        $valid = array_map(
            static fn($a) => 'pa_' . $a->attribute_name,
            wc_get_attribute_taxonomies()
        );

        if (!in_array($taxonomy, $valid, true)) {
            wp_send_json_error(['message' => __('Unknown attribute.', 'smt-toolkit')]);
            return;
        }

        $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);

        if (is_wp_error($terms)) {
            wp_send_json_error(['message' => $terms->get_error_message()]);
            return;
        }

        $data = array_values(array_map(
            static fn($t) => ['slug' => $t->slug, 'name' => $t->name],
            $terms
        ));

        wp_send_json_success($data);
    }

    /* ===================================================
     * SCAN ASSETS (unchanged)
     * =================================================== */

    public static function scan_assets(): void {

        check_ajax_referer('smttool_store_settings_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

        // We need the enqueued styles/scripts list to populate the picker UI.
        // Firing wp_enqueue_scripts in an admin AJAX context is intrusive —
        // some 3rd-party plugins assume is_admin() === false here. Catch
        // throwables so a misbehaving plugin can't break the response.
        try {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            do_action('wp_enqueue_scripts');
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('[SMTTOOL Store Settings] wp_enqueue_scripts during admin AJAX threw: ' . $e->getMessage());
        }

        global $wp_styles, $wp_scripts;

        wp_send_json_success([
            'styles'  => self::collect_styles($wp_styles),
            'scripts' => self::collect_scripts($wp_scripts),
        ]);
    }

    /* ===================================================
     * SANITIZERS
     * =================================================== */

    protected static function sanitize_recursive($value) {

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $key = sanitize_key($k);
                $out[$key] = self::sanitize_recursive($v);
            }
            return $out;
        }

        if (is_bool($value)) {
            return (int) $value;
        }

        if (is_numeric($value)) {
            return $value;
        }

        return (string) $value;
    }
	
	/**
	 * Checkout helper and email display settings.
	 */
	protected static function sanitize_checkout_helpers(array $submitted): array {

		$allowed_fields = [
			'billing_address_1', 'billing_address_2', 'billing_city',
			'billing_postcode', 'billing_state',
			'shipping_address_1', 'shipping_address_2', 'shipping_city',
			'shipping_postcode', 'order_comments',
		];

		$target = isset($submitted['np_target_field']) ? sanitize_key((string) $submitted['np_target_field']) : 'billing_address_2';
		$city   = isset($submitted['np_city_field'])   ? sanitize_key((string) $submitted['np_city_field'])   : 'billing_city';

		if (!in_array($target, $allowed_fields, true)) {
			$target = 'billing_address_2';
		}
		if (!in_array($city, $allowed_fields, true)) {
			$city = 'billing_city';
		}

		// API key — strip everything except hex / alphanumerics; NP keys are 30-char
		// hex strings but we allow alphanumerics for future variation.
		$api_key_raw = isset($submitted['np_api_key']) ? (string) wp_unslash($submitted['np_api_key']) : '';
		$api_key     = preg_replace('/[^A-Za-z0-9]/', '', $api_key_raw) ?? '';
		$api_key     = substr($api_key, 0, 64);

		return [
			'phone_mask_enabled' => !empty($submitted['phone_mask_enabled']) ? 1 : 0,
			'np_enabled'         => !empty($submitted['np_enabled']) ? 1 : 0,
			'hide_zero_flat_rate_email_cost' => !empty($submitted['hide_zero_flat_rate_email_cost']) ? 1 : 0,
			'np_api_key'         => $api_key,
			'np_target_field'    => $target,
			'np_city_field'      => $city,
		];
	}

	protected static function sanitize_checkout_settings(array $submitted): array {

		$out = [];

		foreach ($submitted as $group => $fields) {

			$group_key = sanitize_key($group);

			foreach ($fields as $field_key => $field) {

				if (!is_array($field)) continue;

				$out[$group_key][sanitize_key($field_key)] = [
					'unset'     => !empty($field['unset']) ? 1 : 0,
					'optional'    => !empty($field['optional']) ? 1 : 0,
					'label'       => sanitize_text_field((string)($field['label'] ?? '')),
					'label_class' => sanitize_text_field((string)($field['label_class'] ?? '')),
					'placeholder' => sanitize_text_field((string)($field['placeholder'] ?? '')),
					'priority'    => isset($field['priority']) && is_numeric($field['priority'])
						? (int)$field['priority']
						: null,
				];
			}
		}

		return $out;
	}

    /* ===================================================
     * COLLECTORS
     * =================================================== */

    protected static function collect_styles($wp_styles): array {

        if (!is_object($wp_styles) || empty($wp_styles->queue)) {
            return [];
        }

        $out = [];

        foreach ($wp_styles->queue as $handle) {

            if (empty($wp_styles->registered[$handle])) {
                continue;
            }

            $obj = $wp_styles->registered[$handle];

            $out[] = [
                'handle' => (string) $handle,
                'src'    => self::resolve_src($obj->src ?? ''),
                'origin' => self::detect_origin($obj->src ?? ''),
                'type'   => (empty($obj->src) ? 'inline' : 'file'),
            ];
        }

        return $out;
    }

    protected static function collect_scripts($wp_scripts): array {

        if (!is_object($wp_scripts) || empty($wp_scripts->queue)) {
            return [];
        }

        $out = [];

        foreach ($wp_scripts->queue as $handle) {

            if (empty($wp_scripts->registered[$handle])) {
                continue;
            }

            $obj = $wp_scripts->registered[$handle];

            $out[] = [
                'handle'    => (string) $handle,
                'src'       => self::resolve_src($obj->src ?? ''),
                'origin'    => self::detect_origin($obj->src ?? ''),
                'in_footer' => !empty($obj->extra['group']),
                'type'      => ($obj->src === false ? 'inline' : 'file'),
            ];
        }

        return $out;
    }

    /* ===================================================
     * UTILS
     * =================================================== */

    protected static function resolve_src(string $src): string {

        if ($src === '') return '';

        if (preg_match('#^https?://#i', $src)) {
            return $src;
        }

        if (strpos($src, '//') === 0) {
            return (is_ssl() ? 'https:' : 'http:') . $src;
        }

        if ($src[0] === '/') {
            return home_url($src);
        }

        return home_url('/' . ltrim($src, '/'));
    }

    protected static function detect_origin(string $src): string {

        if ($src === '') return '';

        $src  = self::resolve_src($src);
        $home = home_url('/');

        $path = str_replace($home, '/', $src);

        if (strpos($path, '/wp-includes/') === 0) return 'core';
        if (strpos($path, '/wp-content/plugins/') === 0) return 'plugin';
        if (strpos($path, '/wp-content/themes/') === 0) return 'theme';
        if (strpos($path, '/wp-content/mu-plugins/') === 0) return 'mu-plugin';

        return 'external';
    }
	
	public static function reset_checkout(): void {

		check_ajax_referer('smttool_store_settings_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		$lock = self::lock_settings();
		try {
			$options = SMTTOOL_Data_Provider::get_store_settings();
			if (isset($options['checkout'])) {
				unset($options['checkout']);
				SMTTOOL_Data_Provider::update_store_settings($options);
			}
		} finally {
			SMTTOOL_Concurrency::release( $lock );
		}

		wp_send_json_success(['message' => 'checkout_reset']);
	}

	/* ===================================================
	 * CUSTOM FIELDS
	 * =================================================== */

	/**
	 * Sanitize incoming custom_fields array from save_settings payload.
	 * Each entry: { key, label, priority }
	 */
	private static function sanitize_custom_fields(array $incoming): array {
		$out = [];
		foreach ($incoming as $item) {
			if (!is_array($item)) {
				continue;
			}
			$key = sanitize_key($item['key'] ?? '');
			if (!$key) {
				continue;
			}
			$out[] = [
				'key'      => $key,
				'label'    => sanitize_text_field($item['label'] ?? $key),
				'priority' => absint($item['priority'] ?? 10),
			];
		}
		return $out;
	}

	public static function cf_delete(): void {

		check_ajax_referer('smttool_store_settings_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		$key = sanitize_key(wp_unslash($_POST['key'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if (!$key) {
			wp_send_json_error(['message' => __('Invalid key.', 'smt-toolkit')]);
			return;
		}

		$lock = self::lock_settings();
		try {
			$fields = SMTTOOL_Data_Provider::get_custom_fields();
			$fields = array_values(array_filter($fields, fn($f) => $f['key'] !== $key));
			SMTTOOL_Data_Provider::update_custom_fields($fields);
			delete_post_meta_by_key( '_smttool_cf_' . $key );
		} finally {
			SMTTOOL_Concurrency::release( $lock );
		}

		wp_send_json_success(['fields' => $fields]);
	}
}
