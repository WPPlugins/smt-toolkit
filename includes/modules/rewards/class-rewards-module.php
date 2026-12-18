<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Rewards_Module {

	public $id    = 'rewards';
	public $title = 'Rewards';

	const DB_VERSION_KEY = 'smttool_rewards_db_version';
	const DB_VERSION     = '1.1.0';
	const TABLE_STEM     = 'smttool_rewards_ledger';

	public static function db_option_key(): string { return self::DB_VERSION_KEY; }
	public static function db_version(): string    { return self::DB_VERSION; }

	/* ============================================================
	   DB INSTALL
	============================================================ */

	public static function install(): void {

		global $wpdb;

		$table   = $wpdb->prefix . self::TABLE_STEM;
		$charset = $wpdb->get_charset_collate();

		// `note` is TEXT — MySQL strict mode rejects DEFAULT '' on TEXT/BLOB/
		// JSON/GEOMETRY columns. We omit DEFAULT and write '' explicitly when
		// inserting rows that have no note.
		$sql = "CREATE TABLE {$table} (
			id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id    BIGINT UNSIGNED NOT NULL,
			order_id   BIGINT UNSIGNED DEFAULT NULL,
			points     INT NOT NULL,
			type       VARCHAR(32)  NOT NULL DEFAULT 'admin',
			note       TEXT         NOT NULL,
			operation_key varchar(64) DEFAULT NULL,
			created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY operation_key (operation_key),
			KEY user_id    (user_id),
			KEY order_id   (order_id),
			KEY type       (type),
			KEY created_at (created_at)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		// Do not mark a failed migration as complete: monetary operations need this key.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Verify the module-owned schema immediately after dbDelta.
		$column = $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'operation_key'" );
		if ( ! $column ) throw new RuntimeException( 'Rewards ledger migration failed.' );
	}

	/* ============================================================
	   INIT
	============================================================ */

	public function init(): void {

		require_once __DIR__ . '/class-rewards-points.php';
		require_once __DIR__ . '/class-rewards-emails.php';
		require_once __DIR__ . '/class-rewards-frontend.php';

		SMTTOOL_Rewards_Frontend::init();
		require_once __DIR__ . '/class-rewards-refunds.php';
		SMTTOOL_Rewards_Refunds::init();

		// REST endpoints must be registered on every request (admin, frontend, REST)
		// so SMTTOOL_Router can enqueue them before rest_api_init fires.
		require_once __DIR__ . '/class-rewards-ajax.php';
		SMTTOOL_Rewards_Ajax::init();

		// NOTE: no My Account /rewards/ rewrite endpoint on purpose — the
		// rewards UI is rendered on the account dashboard via the
		// [smttool_rewards_account] shortcode (placed there by the theme).
	}

	public function render_admin(): void {
		require_once __DIR__ . '/class-rewards-admin.php';
		SMTTOOL_Rewards_Admin::render();
	}
}
