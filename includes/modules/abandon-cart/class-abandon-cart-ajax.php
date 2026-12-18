<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Abandon_Cart_Ajax {

	public static function init(): void {
		add_action( 'wp_ajax_smttool_ac_save_settings', [ __CLASS__, 'save_settings' ] );
		add_action( 'wp_ajax_smttool_ac_save_reminders',[ __CLASS__, 'save_reminders' ] );
		add_action( 'wp_ajax_smttool_ac_get_carts',     [ __CLASS__, 'get_carts' ] );
		add_action( 'wp_ajax_smttool_ac_delete_cart',   [ __CLASS__, 'delete_cart' ] );
	}

	/* ------------------------------------------------------------------
	 * Save general settings
	 * ------------------------------------------------------------------ */

	public static function save_settings(): void {

		self::check_permissions();

		$stored = SMTTOOL_Data_Provider::get_abandon_cart();

		$stored['track_roles']     = array_filter(
			array_map( 'sanitize_key', (array) ( $_POST['track_roles'] ?? [] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
		$stored['abandon_minutes'] = max( 1, absint( $_POST['abandon_minutes'] ?? 30 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stored['rate_limit']      = max( 1, min( 10000, absint( $_POST['rate_limit'] ?? 10 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stored['from_name']       = sanitize_text_field( wp_unslash( $_POST['from_name']    ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stored['from_address']    = sanitize_email(      wp_unslash( $_POST['from_address'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stored['logo_url']        = esc_url_raw(         wp_unslash( $_POST['logo_url']      ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stored['footer']          = wp_kses_post(        wp_unslash( $_POST['footer']        ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		SMTTOOL_Data_Provider::update_abandon_cart( $stored );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Save reminders (full replacement)
	 * ------------------------------------------------------------------ */

	public static function save_reminders(): void {

		self::check_permissions();

		$stored = SMTTOOL_Data_Provider::get_abandon_cart();

		$raw = isset( $_POST['reminders'] ) ? wp_unslash( $_POST['reminders'] ) : '[]'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing
		$incoming = json_decode( $raw, true );

		if ( ! is_array( $incoming ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid reminders data.', 'smt-toolkit' ) ] );
			return;
		}

		$reminders = [];
		foreach ( $incoming as $r ) {
			$reminders[] = [
				'delay_minutes' => max( 1, absint( $r['delay_minutes'] ?? 60 ) ),
				'subject'       => sanitize_text_field( $r['subject'] ?? '' ),
				'body'          => wp_kses_post( $r['body'] ?? '' ),
			];
		}

		$stored['reminders'] = $reminders;
		SMTTOOL_Data_Provider::update_abandon_cart( $stored );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Get carts list (paginated)
	 * ------------------------------------------------------------------ */

	public static function get_carts(): void {

		self::check_permissions();

		$status  = sanitize_key( $_POST['status'] ?? 'all' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$page    = max( 1, absint( $_POST['page'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$per_page = 20;
		$offset  = ( $page - 1 ) * $per_page;

		global $wpdb;
		$table = $wpdb->prefix . 'smttool_abandoned_carts';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $status && $status !== 'all' ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) );
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, user_id, user_email, cart_total, cart_contents, last_activity, status, reminders_sent
					  FROM {$table}
					 WHERE status = %s
					 ORDER BY last_activity DESC
					 LIMIT %d OFFSET %d",
					$status,
					$per_page,
					$offset
				)
			);
		} else {
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, user_id, user_email, cart_total, cart_contents, last_activity, status, reminders_sent
					  FROM {$table}
					 ORDER BY last_activity DESC
					 LIMIT %d OFFSET %d",
					$per_page,
					$offset
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Prime user cache in a single query to avoid N+1 (same pattern as the scheduler).
		$user_ids = array_unique( array_filter( array_map( 'intval', array_column( (array) $rows, 'user_id' ) ) ) );
		if ( $user_ids ) {
			cache_users( $user_ids );
		}

		$data = [];
		foreach ( $rows as $row ) {
			$user        = get_userdata( (int) $row->user_id );
			$items       = json_decode( $row->cart_contents ?: '[]', true );
			$sent        = json_decode( $row->reminders_sent ?: '[]', true );
			$item_count  = is_array( $items ) ? count( $items ) : 0;
			$sent_count  = is_array( $sent )  ? count( $sent )  : 0;

			$data[] = [
				'id'              => (int) $row->id,
				'user_display'    => $user ? $user->display_name : $row->user_email,
				'user_email'      => $row->user_email,
				'cart_total'      => $row->cart_total,
				'item_count'      => $item_count,
				'last_activity'   => $row->last_activity,
				'status'          => $row->status,
				'reminders_sent'  => $sent_count,
			];
		}

		wp_send_json_success( [
			'rows'       => $data,
			'total'      => $total,
			'page'       => $page,
			'total_pages'=> (int) ceil( $total / $per_page ),
		] );
	}

	/* ------------------------------------------------------------------
	 * Delete a single cart record
	 * ------------------------------------------------------------------ */

	public static function delete_cart(): void {

		self::check_permissions();

		$id = absint( $_POST['cart_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $id ) {
			wp_send_json_error();
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'smttool_abandoned_carts';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );

		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Auth helper
	 * ------------------------------------------------------------------ */

	private static function check_permissions(): void {
		check_ajax_referer( 'smttool_abandon_cart_nonce', 'nonce' );
		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}
	}
}
