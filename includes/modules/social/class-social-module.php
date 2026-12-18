<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Social_Module {

	public $id    = 'social';
	public $title = 'Social';

	public function init(): void {

		// Social Share registers [smttool_social_share] for theme placement.
		require_once __DIR__ . '/class-social-share.php';

		// Post Share hooks into transition_post_status, which fires from both the
		// classic editor (is_admin) and the block editor / Gutenberg (REST_REQUEST).
		// Register unconditionally - the callback has early returns for non-publish events.
		require_once __DIR__ . '/class-social-post-share.php';
		require_once __DIR__ . '/class-social-token-refresh.php';
		SMTTOOL_Social_Post_Share::init();
		SMTTOOL_Social_Token_Refresh::init();

		if ( is_admin() ) {
			require_once __DIR__ . '/class-social-ajax.php';
			SMTTOOL_Social_Ajax::init();
		}

		// REST_REQUEST is true during block-editor saves and widget-preview renders.
		// CTA / Share / Login are front-end-only - skip them for REST to prevent
		// CTA HTML leaking into every widget's preview response via wp_footer.
		$is_rest = defined( 'REST_REQUEST' ) && REST_REQUEST;

		if ( ( ! is_admin() && ! $is_rest ) || wp_doing_ajax() ) {
			// Front-end shortcodes and OAuth callbacks.
			SMTTOOL_Social_Share::init();
			require_once __DIR__ . '/class-social-login.php';
			require_once __DIR__ . '/class-social-cta.php';
			SMTTOOL_Social_Login::init();
			SMTTOOL_Social_Cta::init();
		}

		// Instagram widget: registers on widgets_init (both contexts)
		require_once __DIR__ . '/class-social-instagram.php';
		SMTTOOL_Social_Instagram::init();

		// Cron cleanup when this module is disabled or the plugin is deactivated
		add_action( 'smttool_module_disabled', [ $this, 'on_module_disabled' ] );
		add_action( 'smttool_deactivate',      [ $this, 'on_deactivate' ] );
	}

	/**
	 * Fires when any module is toggled off - clears Instagram cron for this module.
	 *
	 * @param string $module_id The ID of the module that was disabled.
	 */
	public function on_module_disabled( string $module_id ): void {
		if ( 'social' === $module_id ) {
			wp_clear_scheduled_hook( SMTTOOL_Social_Post_Share::SHARE_HOOK );
			wp_clear_scheduled_hook( SMTTOOL_Social_Post_Share::THREADS_PUBLISH_HOOK );
			wp_clear_scheduled_hook( SMTTOOL_Social_Token_Refresh::HOOK );
		}
	}

	/**
	 * Fires when the plugin is deactivated.
	 */
	public function on_deactivate(): void {
		wp_clear_scheduled_hook( SMTTOOL_Social_Post_Share::SHARE_HOOK );
		wp_clear_scheduled_hook( SMTTOOL_Social_Post_Share::THREADS_PUBLISH_HOOK );
		wp_clear_scheduled_hook( SMTTOOL_Social_Token_Refresh::HOOK );
	}

	public function render_admin(): void {
		require_once __DIR__ . '/class-social-admin.php';
		SMTTOOL_Social_Admin::render_page();
	}
}
