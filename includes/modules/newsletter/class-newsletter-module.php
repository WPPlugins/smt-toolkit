<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Newsletter_Module {

	public $id    = 'newsletter';
	public $title = 'Newsletter';

	public function init(): void {

		// Shared mailer (template wrapper, placeholders, rate limiting).
		if ( ! class_exists( 'SMTTOOL_Mailer' ) ) {
			require_once SMTTOOL_PATH . 'includes/class-smt-mailer.php';
		}

		if ( is_admin() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			require_once __DIR__ . '/class-newsletter-ajax.php';
			SMTTOOL_Newsletter_Ajax::init();
		}

		// Load frontend on: public pages, AJAX requests, and admin user-profile pages
		// (the profile newsletter checkbox must render and save in user-edit.php / profile.php).
		$pagenow = $GLOBALS['pagenow'] ?? '';
		if ( ! is_admin() || wp_doing_ajax() || in_array( $pagenow, [ 'profile.php', 'user-edit.php' ], true ) ) {
			require_once __DIR__ . '/class-newsletter-frontend.php';
			SMTTOOL_Newsletter_Frontend::init();
		}
	}

	public function render_admin(): void {
		require_once __DIR__ . '/class-newsletter-admin.php';
		SMTTOOL_Newsletter_Admin::render_page();
	}
}
