<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Discounts_Badge {

    public static function init() {
		
		$store_settings_enabled = SMTTOOL_Data_Provider::is_module_enabled('store_settings');
        $settings = SMTTOOL_Data_Provider::get_store_settings();
        $onsale_badge_enabled = !empty($settings['badges']['onsale']['enabled']);

        if ($store_settings_enabled && $onsale_badge_enabled) {
			// Override the store-settings onsale badge with the discount-profile badge.
			add_filter('smttool_sale_badge', [__CLASS__, 'render_discount_badge'], 9999, 3);
		} else {
			// Store-settings onsale badge is off - contribute directly to the unified badge filter.
			add_filter('smttool_product_badges', [__CLASS__, 'collect_discount_badge'], 5, 2);
		}
    }

    public static function render_discount_badge($html, $post, $product) {

		if (!$product instanceof WC_Product) {
			return $html;
		}
		
		static $profile_cache    = [];
		static $selector_cache   = [];
		static $variation_cache  = [];
		static $badge_html_cache = [];

		$meta_key = SMTTOOL_Discounts_Module::META_ACTIVE_PROFILE;

		$profile_id = (int) get_post_meta($product->get_id(), $meta_key, true);

		$variable_type = class_exists('Automattic\\WooCommerce\\Enums\\ProductType')
			? Automattic\WooCommerce\Enums\ProductType::VARIABLE
			: 'variable';

		if (!$profile_id && $product->is_type($variable_type)) {
			$parent_id = $product->get_id();

			if (!array_key_exists($parent_id, $variation_cache)) {
				$resolved_profile = 0;
				$child_ids = array_map('absint', $product->get_children());

				if ($child_ids) {
					update_meta_cache('post', $child_ids);

					foreach ($child_ids as $child_id) {
						$candidate = (int) get_post_meta($child_id, $meta_key, true);
						if ($candidate > 0) {
							$resolved_profile = $candidate;
							break;
						}
					}
				}

				$variation_cache[$parent_id] = $resolved_profile;
			}

			$profile_id = $variation_cache[$parent_id];
		}

		if (!$profile_id) {
			return $html;
		}

		if (isset($badge_html_cache[$profile_id])) {
			return $badge_html_cache[$profile_id];
		}

		$selector = '.smt-badge.id-' . $profile_id;

		// --- SVG selector cache ---
		if (!isset($selector_cache[$profile_id])) {

			if (!class_exists('SMTTOOL_SVG_Registry_Store')) {
				require_once SMTTOOL_PATH . 'includes/modules/svg-registry/class-svg-registry-store.php';
			}

			$selector_cache[$profile_id] = SMTTOOL_SVG_Registry_Store::selector_exists($selector);
		}

		$use_svg = $selector_cache[$profile_id];

		// --- Profile cache ---
		if (!isset($profile_cache[$profile_id])) {
			$profile_cache[$profile_id] = SMTTOOL_Discounts_Module::get_profile($profile_id);
		}

		$profile = $profile_cache[$profile_id];

		if (!$profile) {
			return $html;
		}

		$badge = $profile['badge_text'] ?? '';

		if (empty($badge) && !$use_svg) {
			return $html;
		}

		$style = '';

		if (!empty($profile['badge_text_color'])) {
			$style .= 'color:' . esc_attr($profile['badge_text_color']) . ';';
		}

		if (!empty($profile['badge_bg_color'])) {
			$style .= 'background-color:' . esc_attr($profile['badge_bg_color']) . ';';
		}

		$result =
			'<span class="smt-badge onsale id-' . esc_attr($profile_id) . '" ' .
			'data-badge="onsale" style="' . esc_attr($style) . '">' .
			esc_html($badge) .
			'</span>';

		$badge_html_cache[$profile_id] = $result;

		return $result;
	}

	/**
	 * Fallback: contribute the discount badge to the unified smttool_product_badges filter
	 * when Store Configuration onsale badge is disabled.
	 *
	 * @param string[]   $badges  Accumulating badge HTML strings.
	 * @param WC_Product $product Current product.
	 * @return string[]
	 */
	public static function collect_discount_badge( array $badges, WC_Product $product ): array {
		$html = self::render_discount_badge( '', null, $product );
		if ( $html ) {
			$badges[] = $html;
		}
		return $badges;
	}
}
