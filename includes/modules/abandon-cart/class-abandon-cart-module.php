<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Abandon_Cart_Module {

	public string $id    = 'abandon_cart';
	public string $title = 'Abandon Cart';

	/* ------------------------------------------------------------------
	 * DB versioning (used by SMTTOOL_Module_Loader)
	 * ------------------------------------------------------------------ */

	public static function db_version(): string {
		return '1.0.1';
	}

	public static function db_option_key(): string {
		return 'smttool_abandon_cart_db_version';
	}

	public static function install(): void {
		global $wpdb;

		$table           = $wpdb->prefix . 'smttool_abandoned_carts';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id            bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id       bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			user_email    varchar(200)         NOT NULL DEFAULT '',
			cart_contents longtext             NOT NULL,
			cart_total    varchar(50)          NOT NULL DEFAULT '',
			restore_token varchar(64)          NOT NULL DEFAULT '',
			last_activity datetime             NOT NULL,
			status        varchar(20)          NOT NULL DEFAULT 'active',
			reminders_sent text                NOT NULL,
			created_at    datetime             NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id_status  (user_id, status),
			KEY status          (status),
			KEY last_activity   (last_activity),
			KEY restore_token   (restore_token(32))
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/* ------------------------------------------------------------------
	 * Boot
	 * ------------------------------------------------------------------ */

	public function init(): void {

		// Shared mailer must be available.
		if ( ! class_exists( 'SMTTOOL_Mailer' ) ) {
			require_once SMTTOOL_PATH . 'includes/class-smt-mailer.php';
		}

		if ( is_admin() ) {
			require_once __DIR__ . '/class-abandon-cart-ajax.php';
			SMTTOOL_Abandon_Cart_Ajax::init();
		}

		// Cart tracking for logged-in customers.
		require_once __DIR__ . '/class-abandon-cart-tracker.php';
		SMTTOOL_Abandon_Cart_Tracker::init();

		// Cron: runs hourly, finds abandoned carts and sends reminders.
		add_action( 'smttool_abandon_cart_check', [ __CLASS__, 'run_scheduler' ] );

		// Ensure the cron is always scheduled while the module is active.
		// (may have been cleared by plugin deactivation without a new cart being inserted)
		if ( ! wp_next_scheduled( 'smttool_abandon_cart_check' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', 'smttool_abandon_cart_check' );
		}

		// Deactivation cleanup.
		add_action( 'smttool_module_disabled', [ $this, 'on_module_disabled' ] );
		add_action( 'smttool_deactivate',      [ $this, 'on_deactivate' ] );
	}

	/* ------------------------------------------------------------------
	 * Scheduler entry-point (called by WP-Cron)
	 * ------------------------------------------------------------------ */

	public static function run_scheduler(): void {
		require_once __DIR__ . '/class-abandon-cart-scheduler.php';
		SMTTOOL_Abandon_Cart_Scheduler::run();
	}

	/* ------------------------------------------------------------------
	 * Deactivation / cleanup
	 * ------------------------------------------------------------------ */

	public function on_module_disabled( string $module_id ): void {
		if ( 'abandon_cart' === $module_id ) {
			wp_clear_scheduled_hook( 'smttool_abandon_cart_check' );
		}
	}

	public function on_deactivate(): void {
		wp_clear_scheduled_hook( 'smttool_abandon_cart_check' );
	}

	/* ------------------------------------------------------------------
	 * Admin page renderer (called by router)
	 * ------------------------------------------------------------------ */

	public function render_admin(): void {
		require_once __DIR__ . '/class-abandon-cart-admin.php';
		SMTTOOL_Abandon_Cart_Admin::render_page();
	}
}
