<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Database layer for Wishlist module.
 *
 * Tables:
 *   {prefix}smttool_wishlists       - one row per wishlist
 *   {prefix}smttool_wishlist_items  - one row per (wishlist, product) pair
 */
class SMTTOOL_Wishlist_DB {

	public static function table_wishlists(): string {
		global $wpdb;
		return $wpdb->prefix . 'smttool_wishlists';
	}

	public static function table_items(): string {
		global $wpdb;
		return $wpdb->prefix . 'smttool_wishlist_items';
	}

	/* ------------------------------------------------------------------
	 * Wishlist CRUD
	 * ------------------------------------------------------------------ */

	public static function get_user_wishlists( int $user_id ): array {
		global $wpdb;
		$t = self::table_wishlists();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE user_id = %d ORDER BY is_default DESC, id ASC",
				$user_id
			),
			ARRAY_A
		) ?: [];
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	public static function get_default_wishlist( int $user_id ): ?array {
		global $wpdb;
		$t = self::table_wishlists();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE user_id = %d AND is_default = 1 LIMIT 1",
				$user_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $row ?: null;
	}

	public static function get_wishlist_by_id( int $id ): ?array {
		global $wpdb;
		$t = self::table_wishlists();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d LIMIT 1", $id ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $row ?: null;
	}

	public static function get_wishlist_by_token( string $token ): ?array {
		global $wpdb;
		$t = self::table_wishlists();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE share_token = %s LIMIT 1", $token ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $row ?: null;
	}

	public static function create_wishlist( int $user_id, string $name, bool $is_default = false ): int {
		global $wpdb;
		$t = self::table_wishlists();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$t,
			[
				'user_id'     => $user_id,
				'name'        => $name,
				'share_token' => wp_generate_password( 32, false ),
				'is_default'  => $is_default ? 1 : 0,
				'created_at'  => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%s', '%d', '%s' ]
		);
		return (int) $wpdb->insert_id;
	}

	public static function rename_wishlist( int $id, int $user_id, string $name ): bool {
		global $wpdb;
		$t = self::table_wishlists();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->update(
			$t,
			[ 'name' => $name ],
			[ 'id' => $id, 'user_id' => $user_id ],
			[ '%s' ],
			[ '%d', '%d' ]
		);
	}

	public static function delete_wishlist( int $id, int $user_id ): void {
		global $wpdb;
		$tw = self::table_wishlists();
		$ti = self::table_items();
		// Delete the wishlist row first - ownership is verified here before items are touched.
		// If user_id does not match, $deleted is 0/false and items are left intact.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->delete( $tw, [ 'id' => $id, 'user_id' => $user_id ], [ '%d', '%d' ] );
		if ( $deleted ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $ti, [ 'wishlist_id' => $id ], [ '%d' ] );
		}
	}

	public static function count_user_wishlists( int $user_id ): int {
		global $wpdb;
		$t = self::table_wishlists();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE user_id = %d", $user_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/* ------------------------------------------------------------------
	 * Ensure user has a default wishlist, create one if missing.
	 * Returns the default wishlist row.
	 * ------------------------------------------------------------------ */

	public static function get_or_create_default( int $user_id ): array {
		$wl = self::get_default_wishlist( $user_id );
		if ( $wl ) {
			return $wl;
		}
		$id = self::create_wishlist( $user_id, __( 'My Wishlist', 'smt-toolkit' ), true );
		return self::get_wishlist_by_id( $id ) ?: [];
	}

	/* ------------------------------------------------------------------
	 * Item CRUD
	 * ------------------------------------------------------------------ */

	public static function get_items( int $wishlist_id ): array {
		global $wpdb;
		$t = self::table_items();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE wishlist_id = %d ORDER BY added_at DESC",
				$wishlist_id
			),
			ARRAY_A
		) ?: [];
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	public static function get_item( int $wishlist_id, int $product_id ): ?array {
		global $wpdb;
		$t = self::table_items();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$t} WHERE wishlist_id = %d AND product_id = %d LIMIT 1",
				$wishlist_id,
				$product_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $row ?: null;
	}

	/**
	 * Returns product IDs the user has in ANY of their wishlists.
	 */
	public static function get_user_product_ids( int $user_id ): array {
		global $wpdb;
		$tw = self::table_wishlists();
		$ti = self::table_items();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT i.product_id
				 FROM {$ti} i
				 INNER JOIN {$tw} w ON w.id = i.wishlist_id
				 WHERE w.user_id = %d",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array_map( 'intval', $rows ?: [] );
	}

	public static function add_item( int $wishlist_id, int $product_id ): bool {
		global $wpdb;
		$t = self::table_items();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->insert(
			$t,
			[
				'wishlist_id' => $wishlist_id,
				'product_id'  => $product_id,
				'comment'     => '',
				'added_at'    => current_time( 'mysql', true ),
			],
			[ '%d', '%d', '%s', '%s' ]
		);
		return $result !== false;
	}

	public static function remove_item( int $wishlist_id, int $product_id ): bool {
		global $wpdb;
		$t = self::table_items();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->delete(
			$t,
			[ 'wishlist_id' => $wishlist_id, 'product_id' => $product_id ],
			[ '%d', '%d' ]
		);
	}

	public static function update_comment( int $wishlist_id, int $product_id, string $comment ): bool {
		global $wpdb;
		$t = self::table_items();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->update(
			$t,
			[ 'comment' => $comment ],
			[ 'wishlist_id' => $wishlist_id, 'product_id' => $product_id ],
			[ '%s' ],
			[ '%d', '%d' ]
		);
	}

	/**
	 * Clear all items from a wishlist. Verifies ownership via user_id.
	 */
	public static function clear_wishlist( int $wishlist_id, int $user_id ): bool {
		global $wpdb;
		$tw = self::table_wishlists();
		$ti = self::table_items();
		// Verify ownership
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$owner = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT user_id FROM {$tw} WHERE id = %d", $wishlist_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $owner !== $user_id ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $ti, [ 'wishlist_id' => $wishlist_id ], [ '%d' ] );
		return true;
	}

	/**
	 * Total unique items across ALL wishlists for a user.
	 */
	public static function get_user_total_count( int $user_id ): int {
		global $wpdb;
		$tw = self::table_wishlists();
		$ti = self::table_items();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$ti} i
				 INNER JOIN {$tw} w ON w.id = i.wishlist_id
				 WHERE w.user_id = %d",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Remove a product from ALL wishlists of a user (used when auto_remove_on_cart is enabled).
	 */
	public static function remove_from_all_wishlists( int $user_id, int $product_id ): void {
		global $wpdb;
		$tw = self::table_wishlists();
		$ti = self::table_items();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wishlist_ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT id FROM {$tw} WHERE user_id = %d", $user_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( empty( $wishlist_ids ) ) {
			return;
		}
		$placeholders = implode( ',', array_fill( 0, count( $wishlist_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"DELETE FROM {$ti} WHERE wishlist_id IN ({$placeholders}) AND product_id = %d",
				array_merge( array_map( 'intval', $wishlist_ids ), [ $product_id ] )
			)
		);
	}

	/**
	 * Returns item counts for multiple wishlists in a single query.
	 *
	 * @param  int[]  $wishlist_ids
	 * @return array  Map of [ wishlist_id => count ], zero-filled for IDs with no items.
	 */
	public static function get_item_counts( array $wishlist_ids ): array {
		if ( empty( $wishlist_ids ) ) {
			return [];
		}
		global $wpdb;
		$t            = self::table_items();
		$ids          = array_map( 'intval', $wishlist_ids );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT wishlist_id, COUNT(*) AS cnt FROM {$t} WHERE wishlist_id IN ({$placeholders}) GROUP BY wishlist_id",
				$ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$map = array_fill_keys( $ids, 0 );
		foreach ( $rows ?: [] as $row ) {
			$map[ (int) $row['wishlist_id'] ] = (int) $row['cnt'];
		}
		return $map;
	}

	/**
	 * Returns IDs of wishlists belonging to a user that contain a specific product.
	 * Single JOIN query - replaces per-row get_item() calls in wishlists_for_product().
	 *
	 * @param  int   $user_id
	 * @param  int   $product_id
	 * @return int[]
	 */
	public static function get_wishlists_containing_product( int $user_id, int $product_id ): array {
		global $wpdb;
		$tw = self::table_wishlists();
		$ti = self::table_items();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT i.wishlist_id FROM {$ti} i
				 INNER JOIN {$tw} w ON w.id = i.wishlist_id
				 WHERE w.user_id = %d AND i.product_id = %d",
				$user_id,
				$product_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array_map( 'intval', $rows ?: [] );
	}

	/**
	 * Remove a product from every wishlist across all users.
	 * Called when a product (or variation) is permanently deleted from the store.
	 *
	 * @param int $product_id
	 */
	public static function delete_product_from_all( int $product_id ): void {
		global $wpdb;
		$t = self::table_items();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $t, [ 'product_id' => $product_id ], [ '%d' ] );
	}

	/**
	 * Delete all wishlists and their items for a given user.
	 * Called by the monthly inactive-user cleanup.
	 *
	 * @param int $user_id
	 */
	public static function delete_user_data( int $user_id ): void {
		global $wpdb;
		$tw = self::table_wishlists();
		$ti = self::table_items();

		// Delete items via JOIN - single query, no intermediate ID array needed.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"DELETE i FROM {$ti} i
				 INNER JOIN {$tw} w ON w.id = i.wishlist_id
				 WHERE w.user_id = %d",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $tw, [ 'user_id' => $user_id ], [ '%d' ] );
	}
}
