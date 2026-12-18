<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Wishlist_Ajax {

	public static function init(): void {

		// Frontend (logged-in only)
		add_action( 'wp_ajax_smttool_wl_toggle',         [ __CLASS__, 'toggle' ] );
		add_action( 'wp_ajax_smttool_wl_remove',         [ __CLASS__, 'remove_item' ] );
		add_action( 'wp_ajax_smttool_wl_clear',          [ __CLASS__, 'clear' ] );
		add_action( 'wp_ajax_smttool_wl_update_comment', [ __CLASS__, 'update_comment' ] );
		add_action( 'wp_ajax_smttool_wl_get_modal',      [ __CLASS__, 'get_modal' ] );
		add_action( 'wp_ajax_smttool_wl_create',                    [ __CLASS__, 'create_wishlist' ] );
		add_action( 'wp_ajax_smttool_wl_rename',                    [ __CLASS__, 'rename_wishlist' ] );
		add_action( 'wp_ajax_smttool_wl_delete',                    [ __CLASS__, 'delete_wishlist' ] );
		add_action( 'wp_ajax_smttool_wl_wishlists_for_product',     [ __CLASS__, 'wishlists_for_product' ] );
		add_action( 'wp_ajax_smttool_wl_add_to_cart',               [ __CLASS__, 'ajax_add_to_cart' ] );

		// Admin settings
		add_action( 'wp_ajax_smttool_wl_save_settings',  [ __CLASS__, 'save_settings' ] );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function check_nonce(): void {
		check_ajax_referer( 'smttool_wishlist_nonce', 'nonce' );
	}

	private static function require_login(): void {
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => __( 'You must be logged in.', 'smt-toolkit' ) ], 401 );
			exit;
		}
	}

	private static function get_total_count( int $user_id ): int {
		return SMTTOOL_Wishlist_DB::get_user_total_count( $user_id );
	}

	/**
	 * Resolve wishlist_id from POST or fall back to default wishlist (creating it if needed).
	 */
	private static function resolve_wishlist( int $user_id ): array {
		$wishlist_id = absint( $_POST['wishlist_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $wishlist_id ) {
			$wl = SMTTOOL_Wishlist_DB::get_wishlist_by_id( $wishlist_id );
			if ( $wl && (int) $wl['user_id'] === $user_id ) {
				return $wl;
			}
		}
		return SMTTOOL_Wishlist_DB::get_or_create_default( $user_id );
	}

	/* ------------------------------------------------------------------
	 * Toggle (add / remove) item in wishlist
	 * ------------------------------------------------------------------ */

	public static function toggle(): void {
		self::check_nonce();
		self::require_login();

		$user_id    = get_current_user_id();
		$product_id = absint( $_POST['product_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $product_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid product.', 'smt-toolkit' ) ] );
			return;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			wp_send_json_error( [ 'message' => __( 'Product not found.', 'smt-toolkit' ) ] );
			return;
		}

		$wl = self::resolve_wishlist( $user_id );
		if ( empty( $wl ) ) {
			wp_send_json_error( [ 'message' => __( 'Wishlist not found.', 'smt-toolkit' ) ] );
			return;
		}

		$wishlist_id = (int) $wl['id'];

		// Serialise concurrent toggles for the same (wishlist, product) pair so
		// a fast double-click does not create a duplicate row or race the
		// add/remove logic.
		$lock_key = 'smttool_wl_toggle_' . $wishlist_id . '_' . $product_id;
		if ( false !== get_transient( $lock_key ) ) {
			wp_send_json_error( [ 'message' => __( 'Please wait a moment…', 'smt-toolkit' ) ], 409 );
			return;
		}
		set_transient( $lock_key, 1, 3 );

		try {
			if ( SMTTOOL_Wishlist_DB::get_item( $wishlist_id, $product_id ) ) {
				// Already in wishlist -> remove
				SMTTOOL_Wishlist_DB::remove_item( $wishlist_id, $product_id );
				$added = false;
			} else {
				// Not in wishlist -> add. If a UNIQUE(wishlist_id, product_id)
				// index exists and we race a concurrent add, the second insert
				// will fail silently → treat as already added.
				SMTTOOL_Wishlist_DB::add_item( $wishlist_id, $product_id );
				$added = true;
			}
		} finally {
			delete_transient( $lock_key );
		}

		wp_send_json_success( [
			'added'       => $added,
			'wishlist_id' => $wishlist_id,
			'total_count' => self::get_total_count( $user_id ),
		] );
	}

	/* ------------------------------------------------------------------
	 * Remove single item
	 * ------------------------------------------------------------------ */

	public static function remove_item(): void {
		self::check_nonce();
		self::require_login();

		$user_id    = get_current_user_id();
		$product_id = absint( $_POST['product_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $product_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid product.', 'smt-toolkit' ) ] );
			return;
		}

		$wl = self::resolve_wishlist( $user_id );
		if ( ! empty( $wl ) ) {
			SMTTOOL_Wishlist_DB::remove_item( (int) $wl['id'], $product_id );
		}

		wp_send_json_success( [
			'total_count' => self::get_total_count( $user_id ),
		] );
	}

	/* ------------------------------------------------------------------
	 * Clear all items from a wishlist
	 * ------------------------------------------------------------------ */

	public static function clear(): void {
		self::check_nonce();
		self::require_login();

		$user_id = get_current_user_id();
		$wl      = self::resolve_wishlist( $user_id );

		if ( ! empty( $wl ) ) {
			SMTTOOL_Wishlist_DB::clear_wishlist( (int) $wl['id'], $user_id );
		}

		wp_send_json_success( [
			'total_count' => self::get_total_count( $user_id ),
		] );
	}

	/* ------------------------------------------------------------------
	 * Update item comment
	 * ------------------------------------------------------------------ */

	public static function update_comment(): void {
		self::check_nonce();
		self::require_login();

		$user_id    = get_current_user_id();
		$product_id = absint( $_POST['product_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$comment    = sanitize_textarea_field( wp_unslash( $_POST['comment'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$wl = self::resolve_wishlist( $user_id );
		if ( empty( $wl ) || ! $product_id ) {
			wp_send_json_error();
			return;
		}

		SMTTOOL_Wishlist_DB::update_comment( (int) $wl['id'], $product_id, $comment );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Get modal data (items from default wishlist)
	 * ------------------------------------------------------------------ */

	public static function get_modal(): void {
		self::check_nonce();
		self::require_login();

		$user_id     = get_current_user_id();
		$wishlist_id = absint( $_POST['wishlist_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// Resolve requested wishlist, fall back to default
		$wl = null;
		if ( $wishlist_id ) {
			$candidate = SMTTOOL_Wishlist_DB::get_wishlist_by_id( $wishlist_id );
			if ( $candidate && (int) $candidate['user_id'] === $user_id ) {
				$wl = $candidate;
			}
		}
		if ( ! $wl ) {
			$wl = SMTTOOL_Wishlist_DB::get_or_create_default( $user_id );
		}

		if ( empty( $wl ) ) {
			wp_send_json_success( [ 'items' => [], 'wishlists' => [], 'total_count' => 0 ] );
			return;
		}

		// All user wishlists (for modal tabs in multi-wishlist mode)
		$all_wls = SMTTOOL_Wishlist_DB::get_user_wishlists( $user_id );

		// Build wishlists_data with item counts for tab display (single batch query)
		$wl_ids        = array_map( 'intval', array_column( $all_wls, 'id' ) );
		$counts        = SMTTOOL_Wishlist_DB::get_item_counts( $wl_ids );
		$active_id     = (int) $wl['id'];
		$wishlists_data = array_map( static function ( $w ) use ( $active_id, $counts ) {
			$wid = (int) $w['id'];
			return [
				'id'     => $wid,
				'name'   => $w['name'],
				'active' => $wid === $active_id,
				'count'  => $counts[ $wid ] ?? 0,
			];
		}, $all_wls );

		$raw_items = SMTTOOL_Wishlist_DB::get_items( (int) $wl['id'] );
		$items     = [];

		// Prime post + term caches in one batch so the per-item wc_get_product()
		// and brand lookup below do not issue N+1 queries.
		$product_ids = array_values( array_filter( array_map(
			static fn( $r ) => (int) ( $r['product_id'] ?? 0 ),
			$raw_items
		) ) );
		if ( ! empty( $product_ids ) ) {
			_prime_post_caches( $product_ids, true, true );
			if ( taxonomy_exists( 'product_brand' ) ) {
				update_object_term_cache( $product_ids, 'product' );
			}
		}

		// ProductType enum is available in WC 9.6+; fall back to the legacy string.
		$variable_type = class_exists( 'Automattic\\WooCommerce\\Enums\\ProductType' )
			? Automattic\WooCommerce\Enums\ProductType::VARIABLE
			: 'variable';

		foreach ( $raw_items as $row ) {
			$product = wc_get_product( $row['product_id'] );
			if ( ! $product ) {
				continue;
			}

			$in_stock    = $product->is_in_stock();
			$is_variable = $product->is_type( $variable_type );
			$brand       = self::get_product_brand_name( $product );

			// Simple purchasable in-stock products can be added to cart via AJAX.
			// Variable products need variation selection - link to product page instead.
			$can_ajax_atc = ! $is_variable && $product->is_purchasable() && $in_stock;

			$items[] = [
				'product_id'   => (int) $row['product_id'],
				'name'         => $product->get_name(),
				'brand'        => $brand,
				'url'          => $product->get_permalink(),
				'price'        => wp_kses_post( preg_replace( '/<p[^>]+class=["\'][^"\']*screen-reader-text[^"\']*["\'][^>]*>.*?<\/p>/s', '', $product->get_price_html() ) ),
				'thumbnail'    => get_the_post_thumbnail_url( $row['product_id'], 'thumbnail' ) ?: '',
				'added_at'     => date_i18n( get_option( 'date_format' ), strtotime( $row['added_at'] ) ),
				'in_stock'     => $in_stock,
				'is_variable'  => $is_variable,
				'can_ajax_atc' => $can_ajax_atc,
			];
		}

		wp_send_json_success( [
			'items'       => $items,
			'wishlist_id' => (int) $wl['id'],
			'wishlists'   => $wishlists_data,
			'total_count' => self::get_total_count( $user_id ),
		] );
	}

	private static function get_product_brand_name( WC_Product $product ): string {
		if ( ! taxonomy_exists( 'product_brand' ) ) {
			return '';
		}

		$product_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		if ( ! $product_id ) {
			return '';
		}

		$terms = wc_get_product_terms( $product_id, 'product_brand', [ 'fields' => 'names' ] );
		return ! empty( $terms ) ? (string) reset( $terms ) : '';
	}

	/* ------------------------------------------------------------------
	 * AJAX add-to-cart from wishlist (simple products only)
	 * ------------------------------------------------------------------ */

	public static function ajax_add_to_cart(): void {
		self::check_nonce();
		self::require_login();

		$user_id     = get_current_user_id();
		$product_id  = absint( $_POST['product_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$wishlist_id = absint( $_POST['wishlist_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $product_id ) {
			wp_send_json_error( [ 'message' => __( 'Invalid product.', 'smt-toolkit' ) ] );
			return;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			wp_send_json_error( [ 'message' => __( 'Product not available.', 'smt-toolkit' ) ] );
			return;
		}

		$variable_type = class_exists( 'Automattic\\WooCommerce\\Enums\\ProductType' )
			? Automattic\WooCommerce\Enums\ProductType::VARIABLE
			: 'variable';
		if ( $product->is_type( $variable_type ) ) {
			wp_send_json_error( [ 'message' => __( 'Please select product options on the product page.', 'smt-toolkit' ) ] );
			return;
		}

		// Some custom REST/AJAX contexts don't auto-init the cart — try to
		// boot it before falling back to an error.
		if ( ! WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! WC()->cart ) {
			wp_send_json_error( [ 'message' => __( 'Cart not available.', 'smt-toolkit' ) ] );
			return;
		}

		$cart_item_key = WC()->cart->add_to_cart( $product_id, 1 );

		if ( ! $cart_item_key ) {
			wp_send_json_error( [ 'message' => __( 'Could not add to cart.', 'smt-toolkit' ) ] );
			return;
		}

		// Remove from wishlist after successful add-to-cart - only if setting is enabled
		$s = SMTTOOL_Data_Provider::get_wishlist();
		if ( ! empty( $s['auto_remove_on_cart'] ) ) {
			if ( $wishlist_id ) {
				$wl = SMTTOOL_Wishlist_DB::get_wishlist_by_id( $wishlist_id );
				if ( $wl && (int) $wl['user_id'] === $user_id ) {
					SMTTOOL_Wishlist_DB::remove_item( $wishlist_id, $product_id );
				}
			} else {
				SMTTOOL_Wishlist_DB::remove_from_all_wishlists( $user_id, $product_id );
			}
		}

		wp_send_json_success( [
			'cart_count'  => WC()->cart->get_cart_contents_count(),
			'total_count' => self::get_total_count( $user_id ),
		] );
	}

	/* ------------------------------------------------------------------
	 * Create new wishlist (multi-wishlist only)
	 * ------------------------------------------------------------------ */

	public static function create_wishlist(): void {
		self::check_nonce();
		self::require_login();

		$user_id = get_current_user_id();
		$name    = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $name ) {
			wp_send_json_error( [ 'message' => __( 'Name is required.', 'smt-toolkit' ) ] );
			return;
		}

		$s           = SMTTOOL_Data_Provider::get_wishlist();
		$max         = max( 2, absint( $s['max_wishlists'] ?? 3 ) );
		$count       = SMTTOOL_Wishlist_DB::count_user_wishlists( $user_id );

		if ( $count >= $max ) {
			wp_send_json_error( [ 'message' => __( 'Maximum number of wishlists reached.', 'smt-toolkit' ) ] );
			return;
		}

		$id = SMTTOOL_Wishlist_DB::create_wishlist( $user_id, $name, false );

		wp_send_json_success( [
			'wishlist_id'  => $id,
			'name'         => $name,
			'total_count'  => self::get_total_count( $user_id ),
		] );
	}

	/* ------------------------------------------------------------------
	 * Rename wishlist
	 * ------------------------------------------------------------------ */

	public static function rename_wishlist(): void {
		self::check_nonce();
		self::require_login();

		$user_id     = get_current_user_id();
		$wishlist_id = absint( $_POST['wishlist_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$name        = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $wishlist_id || ! $name ) {
			wp_send_json_error();
			return;
		}

		SMTTOOL_Wishlist_DB::rename_wishlist( $wishlist_id, $user_id, $name );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Delete wishlist (cannot delete default wishlist)
	 * ------------------------------------------------------------------ */

	public static function delete_wishlist(): void {
		self::check_nonce();
		self::require_login();

		$user_id     = get_current_user_id();
		$wishlist_id = absint( $_POST['wishlist_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $wishlist_id ) {
			wp_send_json_error();
			return;
		}

		$wl = SMTTOOL_Wishlist_DB::get_wishlist_by_id( $wishlist_id );

		if ( ! $wl || (int) $wl['user_id'] !== $user_id ) {
			wp_send_json_error( [ 'message' => __( 'Not found.', 'smt-toolkit' ) ] );
			return;
		}

		if ( $wl['is_default'] ) {
			wp_send_json_error( [ 'message' => __( 'Cannot delete the default wishlist.', 'smt-toolkit' ) ] );
			return;
		}

		SMTTOOL_Wishlist_DB::delete_wishlist( $wishlist_id, $user_id );

		wp_send_json_success( [
			'total_count' => self::get_total_count( $user_id ),
		] );
	}

	/* ------------------------------------------------------------------
	 * Get all user wishlists with has_product flag (for multi-wishlist picker)
	 * ------------------------------------------------------------------ */

	public static function wishlists_for_product(): void {
		self::check_nonce();
		self::require_login();

		$user_id    = get_current_user_id();
		$product_id = absint( $_POST['product_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $product_id ) {
			wp_send_json_error();
			return;
		}

		$wishlists    = SMTTOOL_Wishlist_DB::get_user_wishlists( $user_id );
		$with_product = SMTTOOL_Wishlist_DB::get_wishlists_containing_product( $user_id, $product_id );
		$result       = [];

		foreach ( $wishlists as $wl ) {
			$result[] = [
				'id'          => (int) $wl['id'],
				'name'        => $wl['name'],
				'is_default'  => (bool) $wl['is_default'],
				'has_product' => in_array( (int) $wl['id'], $with_product, true ),
			];
		}

		wp_send_json_success( $result );
	}

	/* ------------------------------------------------------------------
	 * Save settings (admin)
	 * ------------------------------------------------------------------ */

	public static function save_settings(): void {
		check_ajax_referer( 'smttool_wishlist_admin_nonce', 'nonce' );

		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [], 403 );
			return;
		}

		$s = SMTTOOL_Data_Provider::get_wishlist();

		$s['auto_remove_on_cart']      = ! empty( $_POST['auto_remove_on_cart'] );
		$s['allow_comments']           = ! empty( $_POST['allow_comments'] );
		$s['wishlist_page_id']         = absint( $_POST['wishlist_page_id'] ?? 0 );
		$s['enable_share_link']        = ! empty( $_POST['enable_share_link'] );
		$s['social_share']             = ! empty( $_POST['social_share'] );
		$s['multi_wishlist']           = ! empty( $_POST['multi_wishlist'] );
		$s['max_wishlists']            = max( 2, absint( $_POST['max_wishlists'] ?? 3 ) );
		$s['disable_frontend_styles']  = ! empty( $_POST['disable_frontend_styles'] );

		SMTTOOL_Data_Provider::update_wishlist( $s );

		wp_send_json_success();
	}
}
