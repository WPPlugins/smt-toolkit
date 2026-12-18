<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_SVG_Registry_Ajax {

	public static function init() {
		add_action('wp_ajax_smttool_save_svg_registry', [__CLASS__, 'save']);
	}

	public static function save() {

		check_ajax_referer('smttool_svg_registry_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		$items = [];

		if ( isset( $_POST['items'] ) ) {

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw = wp_unslash( $_POST['items'] );

			if ( is_string( $raw ) ) {

				$decoded = json_decode( $raw, true );

				if ( is_array( $decoded ) ) {
					$items = $decoded;
				}
			}
		}

		if (!class_exists('SMTTOOL_SVG_Registry_Frontend')) {
			require_once SMTTOOL_PATH . 'includes/modules/svg-registry/class-svg-registry-frontend.php';
		}
		
		if ( empty( $items ) ) {
			SMTTOOL_Data_Provider::update_svg_registry_items( [] );
			SMTTOOL_SVG_Registry_Frontend::recompile_now();
			wp_send_json_success(['items' => []]);
			return;
		}

		$clean_items = [];
		$selector_map = [];

		foreach ($items as $item) {

			if (!is_array($item)) continue;
			$selector = sanitize_text_field($item['selector'] ?? '');
			if ($selector === '') continue;
			if (!SMTTOOL_SVG_Registry_Store::validate_selector($selector)) continue;

			// Normalise comma-separated lists to canonical "a, b, c" form so
			// dedup works regardless of user-entered spacing.
			$selector = SMTTOOL_SVG_Registry_Store::normalize_selector($selector);
			if ($selector === '') continue;

			$raw_svg  = $item['svg'] ?? '';
			$clean_svg = '';

			if ($raw_svg !== '') {
				$clean_svg = SMTTOOL_SVG_Registry_Frontend::sanitize_svg($raw_svg);
			}

			if ( isset( $selector_map[ $selector ] ) ) {
				$clean_items[ $selector_map[ $selector ] ]['svg'] = $clean_svg;
				continue;
			}

			$selector_map[ $selector ] = count( $clean_items );
			$clean_items[] = [
				'selector' => $selector,
				'svg'      => $clean_svg,
			];
		}

		SMTTOOL_Data_Provider::update_svg_registry_items( $clean_items );

		// Immediately regenerate CSS
		SMTTOOL_SVG_Registry_Frontend::recompile_now();

		wp_send_json_success([
			'items' => $clean_items,
		]);
	}
}
