<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Role_Pricing_Module {

	public $id    = 'role_pricing';
	public $title = 'Role-Based Pricing';

	public function init() {

        require_once __DIR__ . '/class-role-pricing-engine.php';

        if ( ! is_admin() || wp_doing_ajax() ) {
            require_once __DIR__ . '/class-role-pricing-frontend.php';
            SMTTOOL_Role_Pricing_Frontend::init();
        }

        if ( is_admin() ) {
            require_once __DIR__ . '/class-role-pricing-product.php';
            require_once __DIR__ . '/class-role-pricing-ajax.php';
            SMTTOOL_Role_Pricing_Product::init();
            SMTTOOL_Role_Pricing_Ajax::init();
            add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_product_assets' ] );
        }
	}

	public function enqueue_product_assets( string $hook ): void {

		if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			return;
		}

		global $post;
		if ( ! $post || get_post_type( $post ) !== 'product' ) {
			return;
		}

		// Build roles list for JS: only active fixed-price roles
		$roles_for_js = [];
		foreach ( SMTTOOL_Role_Pricing_Engine::get_roles_config() as $key => $cfg ) {
			if ( ! empty( $cfg['enabled'] ) && ( $cfg['price_type'] ?? '' ) === 'fixed' ) {
				$roles_for_js[ $key ] = $cfg['label'] ?? $key;
			}
		}

		if ( empty( $roles_for_js ) ) {
			return;
		}

		SMTTOOL_Assets::inline( 'smttool-rp-product', SMTTOOL_Assets::ROLE_PRICING_PRODUCT, [ 'jquery' ] );
		wp_enqueue_script( 'smttool-rp-product' );

		wp_localize_script( 'smttool-rp-product', 'SMTTOOL_RP_PRODUCT', [
			'roles' => $roles_for_js,
			'i18n'  => [
				'enter_price' => __( 'Enter price', 'smt-toolkit' ),
			],
		] );
	}

	public function render_admin() {
		require_once __DIR__ . '/class-role-pricing-admin.php';
		SMTTOOL_Role_Pricing_Admin::render_page();
	}
}
