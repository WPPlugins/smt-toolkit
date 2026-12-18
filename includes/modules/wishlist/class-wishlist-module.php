<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Wishlist_Module {

	public string $id    = 'wishlist';
	public string $title = 'Wishlist';

	private const META_LAST_LOGIN = 'smttool_wishlist_last_login';

	/* ------------------------------------------------------------------
	 * DB versioning
	 * ------------------------------------------------------------------ */

	public static function db_version(): string {
		return '1.0.1'; // 1.0.1 - renamed My Account endpoint from "wishlist" to "wl"
	}

	public static function db_option_key(): string {
		return 'smttool_wishlist_db_version';
	}

	public static function install(): void {
		global $wpdb;

		$tw = $wpdb->prefix . 'smttool_wishlists';
		$ti = $wpdb->prefix . 'smttool_wishlist_items';
		$cc = $wpdb->get_charset_collate();

		$sql  = "CREATE TABLE {$tw} (
			id           bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id      bigint(20) UNSIGNED NOT NULL,
			name         varchar(200)        NOT NULL DEFAULT 'Wishlist',
			share_token  varchar(64)         NOT NULL DEFAULT '',
			is_default   tinyint(1)          NOT NULL DEFAULT 0,
			created_at   datetime            NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id    (user_id),
			KEY share_token (share_token(32))
		) {$cc};";

		$sql .= "CREATE TABLE {$ti} (
			id           bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			wishlist_id  bigint(20) UNSIGNED NOT NULL,
			product_id   bigint(20) UNSIGNED NOT NULL,
			comment      text                NOT NULL,
			added_at     datetime            NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY wishlist_product (wishlist_id, product_id),
			KEY product_id (product_id)
		) {$cc};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		// Schedule a one-time rewrite flush so the new "wl" endpoint is registered.
		SMTTOOL_Cache::set_transient( 'smttool_wishlist_flush_rewrite', 1, MINUTE_IN_SECONDS * 5 );
		// Invalidate the "rules OK" cache so register_endpoint() re-checks after upgrade.
		SMTTOOL_Cache::delete_transient( 'smttool_wishlist_rules_ok' );
	}

	/* ------------------------------------------------------------------
	 * Boot
	 * ------------------------------------------------------------------ */

	public function init(): void {

		require_once __DIR__ . '/class-wishlist-db.php';

		// The 'wl' rewrite endpoint MUST be registered on every request - including
		// WP-admin - so that "Save Permalinks" from the admin panel always regenerates
		// rules that include it. Limiting registration to frontend-only requests means
		// the next manual flush from the admin silently drops the endpoint and every
		// visit to /account/wl/ returns 404 until someone forces a frontend flush.
		require_once __DIR__ . '/class-wishlist-frontend.php';
		add_action( 'init', [ 'SMTTOOL_Wishlist_Frontend', 'register_endpoint' ] );

		if ( is_admin() ) {
			require_once __DIR__ . '/class-wishlist-ajax.php';
			SMTTOOL_Wishlist_Ajax::init();
		}

		if ( ! is_admin() || wp_doing_ajax() ) {
			SMTTOOL_Wishlist_Frontend::init();
		}

		// Monthly cleanup: purge wishlist data for long-inactive users.
		add_filter( 'cron_schedules', [ __CLASS__, 'add_cron_intervals' ] );
		add_action( 'smttool_wishlist_cleanup', [ __CLASS__, 'run_cleanup' ] );
		add_action( 'wp_login', [ __CLASS__, 'record_user_login' ], 10, 2 );

		if ( ! wp_next_scheduled( 'smttool_wishlist_cleanup' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'smttool_monthly', 'smttool_wishlist_cleanup' );
		}

		// Guard: remove a product from all wishlists when it is permanently deleted.
		add_action( 'before_delete_post', [ __CLASS__, 'on_product_deleted' ] );

		// Deactivation cleanup.
		add_action( 'smttool_module_disabled', [ $this, 'on_module_disabled' ] );
		add_action( 'smttool_deactivate',      [ $this, 'on_deactivate' ] );
	}

	/* ------------------------------------------------------------------
	 * Cron schedule
	 * ------------------------------------------------------------------ */

	public static function add_cron_intervals( array $schedules ): array {
		if ( ! isset( $schedules['smttool_monthly'] ) ) {
			$schedules['smttool_monthly'] = [
				'interval' => 30 * DAY_IN_SECONDS,
				'display'  => __( 'Every 30 days', 'smt-toolkit' ),
			];
		}
		return $schedules;
	}

	/* ------------------------------------------------------------------
	 * Monthly cleanup: delete wishlist data for users inactive > 1 year
	 * ------------------------------------------------------------------ */

	public static function run_cleanup(): void {
		global $wpdb;

		$tw      = $wpdb->prefix . 'smttool_wishlists';
		$cutoff  = time() - YEAR_IN_SECONDS;

		// Find users with wishlists whose last known activity was > 1 year ago.
		// Require an explicit activity signal so missing wc_last_active does not
		// cause active users to be treated as inactive.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$inactive_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT w.user_id
				 FROM {$tw} w
				 LEFT JOIN {$wpdb->usermeta} wc_active
				       ON wc_active.user_id = w.user_id AND wc_active.meta_key = 'wc_last_active'
				 LEFT JOIN {$wpdb->usermeta} wl_login
				       ON wl_login.user_id = w.user_id AND wl_login.meta_key = %s
				 WHERE GREATEST(
					CAST( COALESCE( NULLIF( wc_active.meta_value, '' ), '0' ) AS UNSIGNED ),
					CAST( COALESCE( NULLIF( wl_login.meta_value, '' ), '0' ) AS UNSIGNED )
				 ) > 0
				   AND GREATEST(
					CAST( COALESCE( NULLIF( wc_active.meta_value, '' ), '0' ) AS UNSIGNED ),
					CAST( COALESCE( NULLIF( wl_login.meta_value, '' ), '0' ) AS UNSIGNED )
				   ) < %d
				 LIMIT 200",
				self::META_LAST_LOGIN,
				$cutoff
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		foreach ( $inactive_ids as $user_id ) {
			SMTTOOL_Wishlist_DB::delete_user_data( (int) $user_id );
		}
	}

	public static function record_user_login( string $user_login, \WP_User $user ): void {
		update_user_meta( (int) $user->ID, self::META_LAST_LOGIN, time() );
	}

	/* ------------------------------------------------------------------
	 * Guard: remove deleted product from all wishlists
	 * ------------------------------------------------------------------ */

	public static function on_product_deleted( int $post_id ): void {
		$post_type = get_post_type( $post_id );
		if ( $post_type !== 'product' && $post_type !== 'product_variation' ) {
			return;
		}
		SMTTOOL_Wishlist_DB::delete_product_from_all( $post_id );
	}

	/* ------------------------------------------------------------------
	 * Deactivation / cleanup
	 * ------------------------------------------------------------------ */

	public function on_module_disabled( string $module_id ): void {
		if ( 'wishlist' === $module_id ) {
			wp_clear_scheduled_hook( 'smttool_wishlist_cleanup' );
			SMTTOOL_Cache::delete_transient( 'smttool_wishlist_rules_ok' );
		}
	}

	public function on_deactivate(): void {
		wp_clear_scheduled_hook( 'smttool_wishlist_cleanup' );
		SMTTOOL_Cache::delete_transient( 'smttool_wishlist_rules_ok' );
	}

	/* ------------------------------------------------------------------
	 * Admin page renderer
	 * ------------------------------------------------------------------ */

	public function render_admin(): void {
		require_once __DIR__ . '/class-wishlist-admin.php';
		SMTTOOL_Wishlist_Admin::render_page();
	}
}
