<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_Ajax_Archive_Ajax {

	public static function init() {

		add_action( 'wp_ajax_smttool_save_ajax_archive', [ __CLASS__, 'save_settings' ] );

	}

	/**
	 * Save module settings via AJAX
	 */
	public static function save_settings() {

		// Nonce check
		check_ajax_referer( 'smttool_ajax_archive_nonce', 'nonce' );
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		// Raw input
		$data = [];

		if ( isset( $_POST['data'] ) ) {

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw = wp_unslash( $_POST['data'] );

			if ( is_string( $raw ) ) {

				$decoded = json_decode( $raw, true );

				if ( is_array( $decoded ) ) {
					$data = $decoded;
				}
			}
		}

		// Sanitize booleans
		$ajax_pagination    = ! empty( $data['ajax_pagination'] ) ? 1 : 0;
		$ajax_sorting       = ! empty( $data['ajax_sorting'] ) ? 1 : 0;
		$custom_sidebar     = ! empty( $data['custom_sidebar'] ) ? 1 : 0;
		$ajaxify_blocks     = ! empty( $data['ajaxify_blocks'] ) ? 1 : 0;
		$floating           = ! empty( $data['floating'] ) ? 1 : 0;
		$ajaxify_my_account = ! empty( $data['ajaxify_my_account'] ) ? 1 : 0;
		$ajax_single_cart    = ! empty( $data['ajax_single_cart'] ) ? 1 : 0;
		$quick_view          = ! empty( $data['quick_view'] ) ? 1 : 0;
		$quick_view_no_css   = ! empty( $data['quick_view_no_css'] ) ? 1 : 0;

		// Wrapper selector (store raw trimmed string)
		$wrapper_selector = '';
		if ( isset( $data['wrapper_selector'] ) ) {
			$wrapper_selector = sanitize_text_field( trim( $data['wrapper_selector'] ) );
			if ( $wrapper_selector !== '' && ! self::is_safe_wrapper_selector( $wrapper_selector ) ) {
				$wrapper_selector = '.smt-archive-content';
			}
		}

		// Save option
		SMTTOOL_Data_Provider::update_ajax_archive_settings( [
			'ajax_pagination'    => $ajax_pagination,
			'ajax_sorting'       => $ajax_sorting,
			'wrapper_selector'   => $wrapper_selector,
			'custom_sidebar'     => $custom_sidebar,
			'floating'           => $floating,
			'ajaxify_blocks'     => $ajaxify_blocks,
			'ajaxify_my_account' => $ajaxify_my_account,
			'ajax_single_cart'   => $ajax_single_cart,
			'quick_view'         => $quick_view,
			'quick_view_no_css'  => $quick_view_no_css,
		] );

		wp_send_json_success( [ 'message' => __( 'Settings saved.', 'smt-toolkit' ) ] );
	}

	private static function is_safe_wrapper_selector( string $selector ): bool {

		if ( $selector === '' || strlen( $selector ) > 120 ) {
			return false;
		}

		$lower = strtolower( trim( $selector ) );
		if ( in_array( $lower, [ '*', 'html', 'body', 'main', '#page', '.site', '.content' ], true ) ) {
			return false;
		}

		if ( str_contains( $selector, ',' ) || str_contains( $selector, '*' ) ) {
			return false;
		}

		$parts = preg_split( '/\s+/', $selector );
		if ( ! $parts || count( $parts ) > 3 ) {
			return false;
		}

		foreach ( $parts as $part ) {
			if ( ! preg_match( '/^[#.][A-Za-z][A-Za-z0-9_-]*$/', $part ) ) {
				return false;
			}
		}

		return true;
	}
}
