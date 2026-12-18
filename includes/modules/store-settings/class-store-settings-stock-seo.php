<?php
defined( 'ABSPATH' ) || exit;

final class SMTTOOL_Store_Settings_Stock_SEO {
	/** Null until the active PRO provider requests its allowed stock statuses. */
	private static ?array $rank_math_statuses = null;

	public static function init(): void {
		$shop = SMTTOOL_Data_Provider::get_store_settings()['shop'] ?? [];
		if ( ! empty( $shop['out_of_stock_noindex'] ) ) {
			// Register before wp_head. The active renderer calls its own filter.
			add_filter( 'rank_math/frontend/robots', [ self::class, 'rank_math_robots' ], 99 );
			add_filter( 'wp_robots', [ self::class, 'wp_robots' ], 99 );
		}
		if ( ! empty( $shop['out_of_stock_sitemap'] ) ) {
			add_filter( 'wp_sitemaps_posts_query_args', [ self::class, 'sitemap_query' ], 99, 2 );
			// Older/free Rank Math can own the sitemap without invoking the PRO stock filter.
			add_filter( 'rank_math/sitemap/get_posts/where', [ self::class, 'rank_math_where' ], 99, 2 );
			add_filter( 'rank_math/sitemap/post_count/where', [ self::class, 'rank_math_where' ], 99, 2 );
			add_action( 'woocommerce_product_set_stock_status', [ self::class, 'invalidate_sitemap' ], 10, 0 );
			add_action( 'woocommerce_variation_set_stock_status', [ self::class, 'invalidate_sitemap' ], 10, 0 );
		}
	}

	private static function is_out_of_stock_page(): bool {
		if ( ! is_singular( 'product' ) ) {
			return false;
		}
		$product = wc_get_product( get_queried_object_id() );
		return $product && 'outofstock' === $product->get_stock_status();
	}

	public static function rank_math_robots( array $robots ): array {
		if ( self::is_out_of_stock_page() ) {
			unset( $robots['noindex'] ); // PRO uses this key for products hidden in the catalog.
			$robots['index'] = 'noindex';
		}
		return $robots;
	}

	public static function wp_robots( array $robots ): array {
		if ( self::is_out_of_stock_page() ) {
			unset( $robots['index'] );
			$robots['noindex'] = true;
		}
		return $robots;
	}

	public static function stock_statuses( $statuses ): array {
		if ( ! SMTTOOL_Data_Provider::is_module_enabled( 'store_settings' ) || empty( SMTTOOL_Data_Provider::get_store_settings()['shop']['out_of_stock_sitemap'] ) ) {
			return $statuses;
		}
		$allowed = $statuses ?: array_keys( wc_get_product_stock_status_options() );
		$allowed = array_values( array_filter( $allowed, static fn( $status ) => is_string( $status ) && $status === sanitize_key( $status ) && 'outofstock' !== $status ) );
		self::$rank_math_statuses = $allowed;
		return $allowed;
	}

	public static function sitemap_query( array $args, string $post_type ): array {
		if ( 'product' === $post_type ) {
			$exclude = [
				'taxonomy' => 'product_visibility',
				'field'    => 'slug',
				'terms'    => [ 'outofstock' ],
				'operator' => 'NOT IN',
				'include_children' => false,
			];
			// Preserve the meaning of an existing OR group; AND our exclusion with it.
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- WooCommerce's indexed visibility taxonomy filters product IDs before counting or paging the core XML sitemap.
			$args['tax_query'] = empty( $args['tax_query'] ) ? [ $exclude ] : [ $args['tax_query'], $exclude ];
		}
		return $args;
	}

	public static function rank_math_where( string $where, $post_type ): string {
		if ( 'product' !== $post_type ) {
			return $where;
		}
		if ( null !== self::$rank_math_statuses ) {
			// PRO treats an empty list as unrestricted even if another extension allowed only outofstock.
			return self::$rank_math_statuses ? $where : $where . ' AND 1=0';
		}
		global $wpdb;
		// Both Rank Math queries alias the posts table as p. The WooCommerce lookup uses product_id as its primary key.
		return $where . " AND NOT EXISTS (SELECT 1 FROM {$wpdb->wc_product_meta_lookup} smt_stock WHERE smt_stock.product_id = p.ID AND smt_stock.stock_status = 'outofstock')";
	}

	public static function invalidate_sitemap(): void {
		$watcher = \RankMath\Sitemap\Cache_Watcher::class;
		if ( ! is_callable( [ $watcher, 'invalidate' ] ) || ! \RankMath\Helper::is_module_active( 'sitemap' ) ) {
			return;
		}
		$watcher::invalidate( 'product' );
		// Rank Math normally installs its flush on admin/cron only. Stock also changes during checkout and REST imports.
		if ( false === has_action( 'shutdown', [ $watcher, 'clear_queued' ] ) ) {
			add_action( 'shutdown', [ $watcher, 'clear_queued' ] );
		}
	}

	public static function module_toggled( string $module = 'store_settings' ): void {
		if ( 'store_settings' === $module && ! empty( SMTTOOL_Data_Provider::get_store_settings()['shop']['out_of_stock_sitemap'] ) ) {
			self::invalidate_sitemap();
		}
	}
}
