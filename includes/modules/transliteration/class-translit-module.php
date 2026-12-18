<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Translit_Module {

    public $id    = 'translit';
    public $title = 'Transliteration';

    public function init() {

        // Engine must load globally so sanitize_title/sanitize_file_name filters work on frontend too.
        require_once __DIR__ . '/class-translit-engine.php';

        if ( is_admin() ) {
            require_once __DIR__ . '/class-translit-admin.php';
            require_once __DIR__ . '/class-translit-ajax.php';
            SMTTOOL_Translit_Ajax::init();
        }
    }

    public function render_admin() {
        SMTTOOL_Translit_Admin::render_page();
    }
}