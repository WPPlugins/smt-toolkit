<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_Store_Settings_Module {

    public $id    = 'store_settings';
    public $title = 'Store Configuration';

    public function init() {

        SMTTOOL_Store_Settings_Stock_SEO::init();
        require_once __DIR__ . '/class-store-settings-customization.php';
        SMTTOOL_Store_Settings_Customization::init();

        // Frontend logic runs on all contexts (has internal is_admin() guards)
        require_once __DIR__ . '/class-store-settings-frontend.php';
        SMTTOOL_Store_Settings_Frontend::init();

        if ( is_admin() ) {
            require_once __DIR__ . '/class-store-settings-ajax.php';
            SMTTOOL_Store_Settings_Ajax::init();
        }
    }

    /**
     * ЄДИНА відповідальність у UI
     */
    public function render_admin() {
        require_once __DIR__ . '/class-store-settings-admin.php';
        SMTTOOL_Store_Settings_Admin::render_page();
    }
}
