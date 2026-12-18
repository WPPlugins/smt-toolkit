<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_Ajax_Archive_Module {

	public $id    = 'ajax_archive';
	public $title = 'Ajax Engine';

	public function init() {

        // Frontend: registers REST route, sidebar, and frontend hooks
        require_once __DIR__ . '/class-ajax-archive-frontend.php';
        SMTTOOL_Ajax_Archive_Frontend::init();

        if ( is_admin() ) {
            require_once __DIR__ . '/class-ajax-archive-ajax.php';
            SMTTOOL_Ajax_Archive_Ajax::init();
        }
	}

	/**
	 * UI
	 */
	public function render_admin() {
		require_once __DIR__ . '/class-ajax-archive-admin.php';
		SMTTOOL_Ajax_Archive_Admin::render_page();
	}
}