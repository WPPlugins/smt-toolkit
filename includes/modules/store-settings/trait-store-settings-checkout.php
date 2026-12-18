<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Extracted store-settings responsibilities; public hooks and signatures are unchanged. */
trait SMTTOOL_Store_Settings_Checkout {
	public static function begin_email_order_totals_filter(): void {

		$options = self::get_options();
		if (empty($options['checkout_helpers']['hide_zero_flat_rate_email_cost'])) {
			return;
		}

		add_filter('woocommerce_get_order_item_totals', [__CLASS__, 'hide_zero_flat_rate_email_cost'], 10, 3);
	}

	public static function end_email_order_totals_filter(): void {
		remove_filter('woocommerce_get_order_item_totals', [__CLASS__, 'hide_zero_flat_rate_email_cost'], 10);
	}

	public static function hide_zero_flat_rate_email_cost($total_rows, $order, $tax_display) {

		if (
			!is_array($total_rows)
			|| !isset($total_rows['shipping'])
			|| !is_object($order)
			|| !method_exists($order, 'get_shipping_total')
			|| !method_exists($order, 'get_shipping_tax')
			|| !method_exists($order, 'get_items')
			|| (float) $order->get_shipping_total() !== 0.0
			|| (float) $order->get_shipping_tax() !== 0.0
		) {
			return $total_rows;
		}

		$shipping_items = $order->get_items('shipping');
		if (!is_array($shipping_items) || empty($shipping_items)) {
			return $total_rows;
		}

		foreach ($shipping_items as $shipping_item) {
			if (
				!is_object($shipping_item)
				|| !method_exists($shipping_item, 'get_method_id')
				|| $shipping_item->get_method_id() !== 'flat_rate'
			) {
				return $total_rows;
			}
		}

		$total_rows['shipping']['value'] = '';

		return $total_rows;
	}

	public static function enqueue_checkout_helpers(): void {

		if (is_admin()) return;
		if (!function_exists('is_checkout') || !is_checkout()) return;
		if (function_exists('is_order_received_page') && is_order_received_page()) return;

		$options = self::get_options();
		$helpers = $options['checkout_helpers'] ?? [];
		$phone   = !empty($helpers['phone_mask_enabled']);
		$np      = !empty($helpers['np_enabled']) && !empty($helpers['np_api_key']);

		if (!$phone && !$np) return;

		$base = SMTTOOL_URL . 'includes/modules/store-settings/assets/';

		// Reuse the shared frontend stylesheet — checkout helper styles live
		// inside store-settings-frontend.css (under `Checkout helpers` section).
		// wp_enqueue_style dedupes when the handle is already registered/enqueued.
		wp_enqueue_style(
			'smttool-store-frontend',
			$base . 'css/store-settings-frontend.css',
			[],
			SMTTOOL_VERSION
		);
		wp_enqueue_script(
			'smttool-checkout-helpers',
			$base . 'js/store-settings-checkout.js',
			[],
			SMTTOOL_VERSION,
			true
		);

		// Resolve runtime locale once → JS picks ua/ru.
		$wp_locale = (string) determine_locale();
		$lang      = (0 === strpos($wp_locale, 'ru')) ? 'ru' : 'ua';

		wp_localize_script('smttool-checkout-helpers', 'SMTTOOL_CHECKOUT', [
			'rest_url'    => rest_url('smt/v1/'),
			'nonce'       => wp_create_nonce('wp_rest'),
			'phone_mask'  => $phone,
			'np'          => [
				'enabled'      => $np,
				'target_field' => (string) ($helpers['np_target_field'] ?? 'billing_address_2'),
				'city_field'   => (string) ($helpers['np_city_field']   ?? 'billing_city'),
				'lang'         => $lang,
			],
			'i18n'        => [
				'np_fill_city'    => __('Спочатку оберіть місто, щоб побачити відділення Нової Пошти', 'smt-toolkit'),
				'np_searching'    => __('Пошук...', 'smt-toolkit'),
				'np_no_results'   => __('Нічого не знайдено', 'smt-toolkit'),
				'np_choose_city'   => __('Оберіть місто зі списку разом з областю', 'smt-toolkit'),
				'np_no_warehouses'=> __('У цьому місті відділень не знайдено', 'smt-toolkit'),
				'np_loading'      => __('Завантаження...', 'smt-toolkit'),
				'np_error'        => __('Не вдалося отримати дані Нової Пошти. Введіть адресу вручну.', 'smt-toolkit'),
				'np_filter_all'   => __('Усі', 'smt-toolkit'),
				'np_filter_branch'=> __('Відділення', 'smt-toolkit'),
				'np_filter_locker'=> __('Поштомати', 'smt-toolkit'),
				'np_prefix'       => __('НП:', 'smt-toolkit'),
				'np_weight_label' => __('до', 'smt-toolkit'),
				'np_kg'           => __('кг', 'smt-toolkit'),
			],
		]);
	}

	public static function handle_np_cities_request(WP_REST_Request $request): array {
		$options = self::get_options();
		$helpers = $options['checkout_helpers'] ?? [];
		if (empty($helpers['np_enabled']) || empty($helpers['np_api_key'])) {
			return ['cities' => [], 'fallback' => true, 'reason' => 'disabled'];
		}
		if (!SMTTOOL_Store_Settings_NP::check_rate_limit('cities')) {
			return ['cities' => [], 'fallback' => true, 'reason' => 'rate_limited'];
		}

		$query = isset($request['q']) ? sanitize_text_field((string) $request['q']) : '';
		$lang  = isset($request['lang']) && in_array($request['lang'], ['ua','ru'], true)
			? (string) $request['lang']
			: 'ua';

		return SMTTOOL_Store_Settings_NP::search_cities($query, (string) $helpers['np_api_key'], $lang);
	}

	public static function handle_np_warehouses_request(WP_REST_Request $request): array {
		$options = self::get_options();
		$helpers = $options['checkout_helpers'] ?? [];
		if (empty($helpers['np_enabled']) || empty($helpers['np_api_key'])) {
			return ['warehouses' => [], 'fallback' => true, 'reason' => 'disabled'];
		}
		if (!SMTTOOL_Store_Settings_NP::check_rate_limit('warehouses')) {
			return ['warehouses' => [], 'fallback' => true, 'reason' => 'rate_limited'];
		}

		$ref  = isset($request['city_ref']) ? sanitize_text_field((string) $request['city_ref']) : '';
		$lang = isset($request['lang']) && in_array($request['lang'], ['ua','ru'], true)
			? (string) $request['lang']
			: 'ua';

		return SMTTOOL_Store_Settings_NP::list_warehouses($ref, (string) $helpers['np_api_key'], $lang);
	}

	public static function save_np_refs_on_order($order, $data): void {

		if (!is_a($order, 'WC_Order')) return;

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC verifies its own checkout nonce.
		$warehouse_ref = isset($_POST['smttool_np_warehouse_ref'])
			? sanitize_text_field(wp_unslash((string) $_POST['smttool_np_warehouse_ref']))
			: '';
		$city_ref = isset($_POST['smttool_np_city_ref'])
			? sanitize_text_field(wp_unslash((string) $_POST['smttool_np_city_ref']))
			: '';
		$city_area = isset($_POST['smttool_np_city_area'])
			? sanitize_text_field(wp_unslash((string) $_POST['smttool_np_city_area']))
			: '';
		// phpcs:enable

		if ($warehouse_ref !== '') {
			$order->update_meta_data('_smttool_np_warehouse_ref', $warehouse_ref);
		}
		if ($city_ref !== '') {
			$order->update_meta_data('_smttool_np_city_ref', $city_ref);
		}
		if ($city_area !== '') {
			$order->update_meta_data('_smttool_np_city_area', $city_area);
		}
	}
}
