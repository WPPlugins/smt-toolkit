<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_SVG_Registry_Module {

	public $id    = 'svg_registry';
	public $title = 'Centralized SVG';

	public function init() {

        require_once __DIR__ . '/class-svg-registry-store.php';

        // Frontend: enqueues generated CSS on all page loads
        require_once __DIR__ . '/class-svg-registry-frontend.php';
        SMTTOOL_SVG_Registry_Frontend::init();

        if ( is_admin() ) {
            require_once __DIR__ . '/class-svg-registry-ajax.php';
            SMTTOOL_SVG_Registry_Ajax::init();
        }
	}

	public function render_admin() {
		require_once __DIR__ . '/class-svg-registry-admin.php';
		SMTTOOL_SVG_Registry_Admin::render_page();
	}
}