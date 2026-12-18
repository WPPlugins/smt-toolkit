<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_GDI_Module {

    public $id    = 'gdi';
    public $title = 'Google Drive Importer';

    public function init() {

        require_once __DIR__ . '/class-gdi-cron.php';
        SMTTOOL_GDI_Cron::init();

        if ( is_admin() ) {
            require_once __DIR__ . '/class-gdi-ajax.php';
            SMTTOOL_GDI_Ajax::init();
        }

        // Importer: needed by admin AJAX and by WP cron
        if ( is_admin() || wp_doing_cron() ) {
            require_once __DIR__ . '/class-gdi-importer.php';
        }

        add_action( 'smttool_module_disabled', [ $this, 'on_module_disabled' ] );
        add_action( 'smttool_deactivate',      [ $this, 'on_plugin_deactivate' ] );
    }

    public function render_admin() {
        require_once __DIR__ . '/class-gdi-admin.php';
        SMTTOOL_GDI_Admin::render_page();
    }
	
	public function on_module_disabled($module_key) {

		if ($module_key !== 'gdi') {
			return;
		}

		$this->cleanup_cron();
	}

	public function on_plugin_deactivate() {
		$this->cleanup_cron();
	}

	private function cleanup_cron() {

		if (!class_exists('SMTTOOL_GDI_Cron')) {
			return;
		}

		SMTTOOL_GDI_Cron::deactivate();
	}
}