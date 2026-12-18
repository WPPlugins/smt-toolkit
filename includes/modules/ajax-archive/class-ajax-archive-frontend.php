<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_Ajax_Archive_Frontend {

	protected static $settings = [];
	protected static $archive_script_localized = false;

	public static function init() {

		self::$settings = SMTTOOL_Data_Provider::get_ajax_archive_settings();

		SMTTOOL_Router::register( '/archive/filter', [ __CLASS__, 'handle_filter' ], 'public', 'POST' );

		// Quick View REST endpoint + default button renderer
		if ( ! empty( self::$settings['quick_view'] ) ) {
			SMTTOOL_Router::register( '/quick-view', [ __CLASS__, 'handle_quick_view' ], 'public', 'POST' );
			add_action( 'smttool_quick_view_button', [ __CLASS__, 'render_quick_view_button' ] );
		}

		// Fresh-nonce endpoint. Catalog/product pages live in full-page caches
		// far longer than the nonce lifetime (12-24h), so the nonces baked into
		// the localized config go stale and every AJAX feature (filter,
		// pagination, quick view, add-to-cart) starts failing with 403 /
		// "security check failed". The JS retries once through this
		// uncacheable endpoint before giving up.
		add_action( 'rest_api_init', static function (): void {
			register_rest_route( 'smt/v1', '/archive-nonce', [
				'methods'             => 'POST',
				'callback'            => static function () {
					nocache_headers();
					return rest_ensure_response( [
						'nonce' => wp_create_nonce( 'wp_rest' ),
						'atc'   => wp_create_nonce( 'smttool_ajax_archive_atc' ),
					] );
				},
				'permission_callback' => '__return_true',
			] );
		} );

		add_action( 'widgets_init', [ __CLASS__, 'register_sidebar' ] );
		add_shortcode( 'smttool_filter_button', [ __CLASS__, 'filter_button_shortcode' ] );
		add_shortcode( 'smttool_filter_panel',  [ __CLASS__, 'filter_panel_shortcode' ] );
		// Priority 20: runs after WooCommerce's own wp_enqueue_scripts @10,
		// so wp_dequeue_script() calls inside enqueue_assets() take effect.
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ], 20 );

		// Custom AJAX add-to-cart endpoint used by ajax-single-cart.js and
		// ajax-quick-view.js.  Unlike ?wc-ajax=add_to_cart, this endpoint
		// returns the actual WC error notice text so the browser can show it
		// inline without redirecting.
		add_action( 'wc_ajax_smttool_atc',        [ __CLASS__, 'handle_ajax_add_to_cart' ] );
		add_action( 'wc_ajax_nopriv_smttool_atc', [ __CLASS__, 'handle_ajax_add_to_cart' ] );
	}

	/* ==========================================================
	   CONTEXT CHECK
	========================================================== */

	protected static function is_product_archive_context() {

		if ( is_admin() ) {
			return false;
		}

		if ( is_post_type_archive( 'product' ) ) {
			return true;
		}

		if ( is_tax( get_object_taxonomies( 'product' ) ) ) {
			return true;
		}

		if ( is_search() && get_query_var( 'post_type' ) === 'product' ) {
			return true;
		}

		return (bool) apply_filters( 'smttool_ajax_archive_is_product_archive_context', false );
	}

	protected static function get_archive_context(): array {
		$context = [ 'type' => 'shop', 'slug' => null ];

		if ( is_post_type_archive( 'product' ) ) {
			$context = [ 'type' => 'shop', 'slug' => null ];
			return (array) apply_filters( 'smttool_ajax_archive_context', $context );
		}

		if ( is_tax( get_object_taxonomies( 'product' ) ) ) {
			$term = get_queried_object();
			if ( $term && ! is_wp_error( $term ) && ! empty( $term->taxonomy ) ) {
				$type = $term->taxonomy;
				if ( ! in_array( $type, [ 'product_cat', 'product_tag' ], true ) ) {
					$type = 'taxonomy';
				}

				$context = [
					'type'     => $type,
					'taxonomy' => $term->taxonomy,
					'slug'     => $term->slug ?? null,
				];
				return (array) apply_filters( 'smttool_ajax_archive_context', $context );
			}
		}

		if ( is_search() && get_query_var( 'post_type' ) === 'product' ) {
			$context = [ 'type' => 'search', 'slug' => null ];
			return (array) apply_filters( 'smttool_ajax_archive_context', $context );
		}

		return (array) apply_filters( 'smttool_ajax_archive_context', $context );
	}

	/* ==========================================================
	   SIDEBAR
	========================================================== */

	public static function register_sidebar() {
		if ( empty( self::$settings['custom_sidebar'] ) && empty( self::$settings['ajaxify_blocks'] ) ) return;

		register_sidebar( [
			'name'          => 'Ajax Archive Sidebar',
			'id'            => 'smttool_ajax_sidebar',
			'description'   => 'Sidebar for SMT Ajax Archive filters.',
			'before_widget' => '<div class="smt-widget %2$s">',
			'after_widget'  => '</div>',
			'before_title'  => '<h4 class="smt-widget-title">',
			'after_title'   => '</h4>',
		] );
	}
	
	/* ==========================================================
	   REST
	========================================================== */
	public static function handle_filter( $request ) {

		$params = $request->get_params();

		if ( empty( $params['archive'] ) || empty( $params['archive']['type'] ) ) {
			return new WP_Error( 'invalid_request', 'Missing archive context.' );
		}

		if ( ! function_exists( 'WC' ) || ! WC()->query ) {
			return new WP_Error( 'wc_missing', 'WooCommerce is not active.' );
		}

		$include_sidebar = ! empty( $params['sidebar'] );
		$include_page    = ! empty( $params['page'] );

		$archive = $params['archive'];
		$search  = isset( $params['search'] ) ? (string) $params['search'] : '';
		$path    = isset( $params['path'] ) ? sanitize_text_field( $params['path'] ) : '';

		parse_str( ltrim( $search, '?' ), $query_vars );

		// paged
		if ( empty( $query_vars['paged'] ) && $path && preg_match( '~/page/(\d+)/?~', $path, $m ) ) {
			$query_vars['paged'] = absint( $m[1] );
		}
		if ( empty( $query_vars['paged'] ) && ! empty( $query_vars['page'] ) ) {
			$query_vars['paged'] = absint( $query_vars['page'] );
		}

		$paged    = ! empty( $query_vars['paged'] ) ? absint( $query_vars['paged'] ) : 1;
		$per_page = min( 100, (int) apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			'loop_shop_per_page',
			wc_get_default_products_per_row() * wc_get_default_product_rows_per_page()
		) );

		// Base URL
		$base_url = self::resolve_base_url( $archive );
		$target_url = $base_url . ( $search ?: '' );

		$orderby = isset( $query_vars['orderby'] ) ? wc_clean( $query_vars['orderby'] ) : '';
		$order   = isset( $query_vars['order'] ) ? wc_clean( $query_vars['order'] ) : '';

		$get_vars = $query_vars;
		if ( $orderby ) $get_vars['orderby'] = $orderby;
		if ( $order )   $get_vars['order']   = $order;

		$cb_current_url = function () use ( $target_url ) {
			return $target_url;
		};

		$query        = null;
		$old_query    = null;
		$old_overrides = null;

		// Track whether globals were overridden so the finally block restores
		// them even if WP_Query or template rendering throws mid-request.
		$globals_overridden = false;

		try {

		if ( $include_page || $include_sidebar ) {

			// 1: Override $_GET FIRST - so WC reads filter params
			$old_overrides = self::apply_request_overrides( $target_url, $get_vars, $cb_current_url );
			$globals_overridden = true;

			$args = [
				'post_type'           => 'product',
				'post_status'         => 'publish',
				'ignore_sticky_posts' => 1,
				'paged'               => $paged,
				'posts_per_page'      => $include_page ? $per_page : 1,
			];

			if ( $archive['type'] === 'search' && ! empty( $query_vars['s'] ) ) {
				$args['s'] = sanitize_text_field( wp_unslash( $query_vars['s'] ) );
			}

			if ( $archive['type'] === 'featured' && function_exists( 'wc_get_product_visibility_term_ids' ) ) {
				$visibility_terms = wc_get_product_visibility_term_ids();
				$featured_term    = absint( $visibility_terms['featured'] ?? 0 );
				if ( $featured_term ) {
					$args['tax_query'][] = [
						'taxonomy' => 'product_visibility',
						'field'    => 'term_taxonomy_id',
						'terms'    => [ $featured_term ],
						'operator' => 'IN',
					];
				}
			}

			// Archive tax context: category, tag, brand and product attributes.
			$archive_taxonomy = self::resolve_archive_taxonomy( $archive );
			// Refuse internal/system taxonomies that would let a crafted
			// archive_taxonomy enumerate hidden products.
			$forbidden_taxonomies = [ 'product_visibility', 'product_shipping_class' ];
			if ( $archive_taxonomy
			     && ! in_array( $archive_taxonomy, $forbidden_taxonomies, true )
			     && ! empty( $archive['slug'] ) ) {
				$args['tax_query'][] = [
					'taxonomy' => $archive_taxonomy,
					'field'    => 'slug',
					'terms'    => sanitize_title( $archive['slug'] ),
				];
			}

			// Ordering
			$ordering_args = WC()->query->get_catalog_ordering_args( $orderby, $order );
			if ( ! empty( $ordering_args['orderby'] ) )  $args['orderby']  = $ordering_args['orderby'];
			if ( ! empty( $ordering_args['order'] ) )    $args['order']    = $ordering_args['order'];
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			if ( ! empty( $ordering_args['meta_key'] ) ) $args['meta_key'] = $ordering_args['meta_key'];

			// 2: WC reads $_GET (already overridden) for attribute + rating filters
			$filter_tax = self::build_tax_query();
			$wc_meta = WC()->query->get_meta_query();

			// 3: Block-specific params (not handled by WC classic)
			$wc_meta = self::apply_block_meta_filters( $wc_meta );

			// 4: Price filter (WC checks main query, won't work here)
			$wc_meta = self::apply_price_filter( $wc_meta );

			// Merge
			if ( ! empty( $args['tax_query'] ) ) {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				$args['tax_query'] = array_merge( $args['tax_query'], $filter_tax );
				$args['tax_query']['relation'] = 'AND';
			} else {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				$args['tax_query'] = $filter_tax;
			}
			if ( ! empty( $wc_meta ) ) {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				$args['meta_query'] = isset( $args['meta_query'] )
					? array_merge( $args['meta_query'], $wc_meta )
					: $wc_meta;
			}

			// Extensibility: the main catalog query lets plugins/themes add
			// constraints via woocommerce_product_query, which never runs for
			// this synthetic REST query. This filter is the equivalent hook —
			// e.g. the theme uses it to keep its ?smt_sale_profile= promo
			// filter alive across AJAX pagination.
			$args = (array) apply_filters( 'smttool_ajax_archive_query_args', $args, $archive );

			// 5: Run query WITHOUT merging raw URL params
			$query = new WP_Query( $args );

			$old_query = $GLOBALS['wp_query'];
			$GLOBALS['wp_query'] = $query;
			// 6: Don't override wp_the_query
		}

		// Render
		$page_html         = null;
		$sidebar_html      = null;
		$result_count_html = null;
		$ordering_html     = null;

		if ( $include_page && $query ) {

			wc_set_loop_prop( 'total', $query->found_posts );
			wc_set_loop_prop( 'per_page', $per_page );
			wc_set_loop_prop( 'current_page', max( 1, (int) $query->get( 'paged' ) ) );
			wc_set_loop_prop( 'is_paginated', $query->max_num_pages > 1 );
			wc_set_loop_prop( 'total_pages', $query->max_num_pages );
			wc_set_loop_prop( 'columns', wc_get_default_products_per_row() );

			ob_start();
			woocommerce_result_count();
			$result_count_html = ob_get_clean();

			ob_start();
			woocommerce_catalog_ordering();
			$ordering_html = ob_get_clean();

			ob_start();

			if ( $query->have_posts() ) {
				woocommerce_product_loop_start();

				while ( $query->have_posts() ) {
					$query->the_post();
					wc_get_template_part( 'content', 'product' );
				}

				woocommerce_product_loop_end();
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				do_action( 'woocommerce_after_shop_loop' );
			} else {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				do_action( 'woocommerce_no_products_found' );
			}

			$page_html = ob_get_clean();

		}

		if ( $include_sidebar && ! empty( self::$settings['ajaxify_blocks'] ) && is_active_sidebar( 'smttool_ajax_sidebar' ) ) {
			ob_start();
			dynamic_sidebar( 'smttool_ajax_sidebar' );
			$sidebar_html = ob_get_clean();
		}

		} finally {
			// Restore globals even if WP_Query or template rendering threw,
			// so a fatal mid-request never leaves $_GET / $_SERVER / wp_query polluted.
			if ( $globals_overridden && $old_overrides !== null ) {
				self::restore_request_overrides( $old_overrides, $cb_current_url );
			}

			if ( $query ) {
				$GLOBALS['wp_query'] = $old_query;
				wp_reset_postdata();
			}
		}

		return [
			'archive_html'       => $page_html,
			'sidebar_html'       => $sidebar_html,
			'result_count_html'  => $result_count_html,
			'ordering_html'      => $ordering_html,
			'found_posts'        => $query ? $query->found_posts : null,
			'max_pages'          => $query ? $query->max_num_pages : null,
		];
	}
	
	/* ==========================================================
	   QUICK VIEW REST HANDLER
	========================================================== */

	public static function handle_quick_view( \WP_REST_Request $request ) {

		$params     = $request->get_json_params() ?: [];
		$product_id = absint( $params['product_id'] ?? 0 );

		if ( ! $product_id ) {
			return new WP_Error( 'invalid', __( 'Product ID required.', 'smt-toolkit' ), [ 'status' => 400 ] );
		}

		$product = wc_get_product( $product_id );

		if ( ! $product || ! $product->is_visible() ) {
			return new WP_Error( 'not_found', __( 'Product not found.', 'smt-toolkit' ), [ 'status' => 404 ] );
		}

		// Preserve globals modified by WC template functions
		global $post;
		$prev_post    = $post;
		$prev_product = $GLOBALS['product'] ?? null;

		$post               = get_post( $product_id );
		$GLOBALS['product'] = $product; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		setup_postdata( $post );

		ob_start();
		echo '<div class="' . esc_attr( implode( ' ', wc_get_product_class( '', $product ) ) ) . '">';
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'woocommerce_before_single_product_summary' );
		echo '<div class="summary entry-summary">';
		do_action( 'woocommerce_single_product_summary' );
		echo '</div>';
		// phpcs:enable
		echo '</div>';
		$html = ob_get_clean();

		// Restore globals
		$post               = $prev_post;
		$GLOBALS['product'] = $prev_product; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		wp_reset_postdata();

		return [
			'html'      => $html,
			'permalink' => get_permalink( $product_id ),
		];
	}

	/**
	 * Default Quick View button renderer (hooked to smttool_quick_view_button)
	 */
	public static function render_quick_view_button( int $product_id ): void {
		printf(
			'<button class="smt-quick-view-btn" data-product-id="%d" type="button" aria-label="%s"><span class="smt-quick-view-icon" aria-hidden="true"></span><span class="smt-quick-view-text">%s</span></button>',
			esc_attr( $product_id ),
			esc_attr__( 'Quick View', 'smt-toolkit' ),
			esc_html__( 'Quick View', 'smt-toolkit' )
		);
	}

	/**
	 * Base URL for archive context
	 */
	protected static function resolve_base_url( array $archive ): string {

		if ( $archive['type'] === 'shop' ) {
			$shop_id = wc_get_page_id( 'shop' );
			return $shop_id > 0 ? get_permalink( $shop_id ) : home_url( '/' );
		}

		if ( $archive['type'] === 'featured' && ! empty( $archive['url'] ) ) {
			$url = esc_url_raw( (string) $archive['url'] );
			if ( $url && 0 === strpos( $url, home_url( '/' ) ) ) {
				return $url;
			}
		}

		$taxonomy = self::resolve_archive_taxonomy( $archive );

		if ( $taxonomy && ! empty( $archive['slug'] ) ) {
			$term = get_term_by( 'slug', sanitize_title( $archive['slug'] ), $taxonomy );
			if ( $term && ! is_wp_error( $term ) ) {
				$link = get_term_link( $term, $taxonomy );
				if ( ! is_wp_error( $link ) ) return $link;
			}
		}

		return home_url( '/' );
	}

	/**
	 * Resolve a localized archive context to a product taxonomy.
	 */
	protected static function resolve_archive_taxonomy( array $archive ): string {

		$type = isset( $archive['type'] ) ? sanitize_key( (string) $archive['type'] ) : '';

		if ( in_array( $type, [ 'product_cat', 'product_tag' ], true ) ) {
			return $type;
		}

		$taxonomy = '';

		if ( $type === 'taxonomy' && ! empty( $archive['taxonomy'] ) ) {
			$taxonomy = sanitize_key( (string) $archive['taxonomy'] );
		} elseif ( $type && taxonomy_exists( $type ) ) {
			$taxonomy = $type;
		}

		if ( ! $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
			return '';
		}

		$product_taxonomies = get_object_taxonomies( 'product' );
		return in_array( $taxonomy, $product_taxonomies, true ) ? $taxonomy : '';
	}

	/**
	 * WC classic get_tax_query() doesn't handle these
	 */
	protected static function build_tax_query(): array {

		$tax_query = [ 'relation' => 'AND' ];

		// --- PRODUCT VISIBILITY (WC standard) ---
		$product_visibility_terms  = wc_get_product_visibility_term_ids();
		$product_visibility_not_in = [ $product_visibility_terms['exclude-from-catalog'] ];

		if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$product_visibility_not_in[] = $product_visibility_terms['outofstock'];
		}

		$tax_query[] = [
			'taxonomy' => 'product_visibility',
			'field'    => 'term_taxonomy_id',
			'terms'    => $product_visibility_not_in,
			'operator' => 'NOT IN',
		];

		// --- ATTRIBUTE FILTERS (filter_*) ---
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		foreach ( $_GET as $key => $value ) {

			if ( strpos( $key, 'filter_' ) !== 0 ) continue;
			if ( $key === 'filter_stock_status' ) continue;

			$attr     = str_replace( 'filter_', '', $key );
			$taxonomy = 'pa_' . wc_sanitize_taxonomy_name( $attr );
			if ( ! taxonomy_exists( $taxonomy ) ) {
				$taxonomy = wc_sanitize_taxonomy_name( $attr );
			}

			if ( ! taxonomy_exists( $taxonomy ) ) continue;

			$terms      = array_map( 'sanitize_title', explode( ',', wc_clean( $value ) ) );
			$query_type = isset( $_GET[ 'query_type_' . $attr ] )
				? wc_clean( $_GET[ 'query_type_' . $attr ] )
				: 'and';

			$tax_query[] = [
				'taxonomy' => $taxonomy,
				'field'    => 'slug',
				'terms'    => $terms,
				'operator' => ( $query_type === 'or' ) ? 'IN' : 'AND',
			];
		}

		// --- CATEGORIES (block param) ---
		if ( ! empty( $_GET['categories'] ) ) {
			$slugs = array_map( 'sanitize_title', explode( ',', wc_clean( $_GET['categories'] ) ) );
			if ( $slugs ) {
				$tax_query[] = [
					'taxonomy' => 'product_cat',
					'field'    => 'slug',
					'terms'    => $slugs,
					'operator' => 'IN',
				];
			}
		}

		// --- TAGS (block param) ---
		if ( ! empty( $_GET['tags'] ) ) {
			$slugs = array_map( 'sanitize_title', explode( ',', wc_clean( $_GET['tags'] ) ) );
			if ( $slugs ) {
				$tax_query[] = [
					'taxonomy' => 'product_tag',
					'field'    => 'slug',
					'terms'    => $slugs,
					'operator' => 'IN',
				];
			}
		}

		// --- BRANDS (Woo blocks param) ---
		if ( ! empty( $_GET['brands'] ) && taxonomy_exists( 'product_brand' ) ) {
			$slugs = array_map( 'sanitize_title', explode( ',', wc_clean( $_GET['brands'] ) ) );
			if ( $slugs ) {
				$tax_query[] = [
					'taxonomy' => 'product_brand',
					'field'    => 'slug',
					'terms'    => $slugs,
					'operator' => 'IN',
				];
			}
		}

		// --- RATING (product_visibility taxonomy) ---
		if ( ! empty( $_GET['rating_filter'] ) ) {
			$ratings = array_filter(
				array_map( 'absint', explode( ',', wc_clean( $_GET['rating_filter'] ) ) ),
				function ( $r ) { return $r >= 1 && $r <= 5; }
			);

			if ( $ratings ) {
				$tax_query[] = [
					'taxonomy' => 'product_visibility',
					'field'    => 'name',
					'terms'    => array_map( function ( $r ) { return 'rated-' . $r; }, $ratings ),
					'operator' => 'IN',
				];
			}
		}
		// phpcs:enable

		return $tax_query;
	}

	/**
	 * Block-specific meta filters (stock status)
	 */
	protected static function apply_block_meta_filters( array $meta_query ): array {

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! empty( $_GET['filter_stock_status'] ) ) {
			// Cast to string before explode — a crafted `filter_stock_status[]=…`
			// array param would emit warnings and silently return [].
			$raw_stock = is_array( $_GET['filter_stock_status'] )
				? implode( ',', array_map( 'strval', $_GET['filter_stock_status'] ) )
				: (string) $_GET['filter_stock_status'];
			$statuses  = array_map( 'wc_clean', explode( ',', $raw_stock ) );
			$valid     = [ 'instock', 'outofstock', 'onbackorder' ];
			$statuses  = array_intersect( $statuses, $valid );

			if ( $statuses ) {
				$meta_query[] = [
					'key'     => '_stock_status',
					'value'   => array_values( $statuses ),
					'compare' => 'IN',
				];
			}
		}
		// phpcs:enable

		return $meta_query;
	}

	/**
	 * Price filter (WC native uses posts_clauses + is_main_query check - won't work here)
	 */
	protected static function apply_price_filter( array $meta_query ): array {

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$min = isset( $_GET['min_price'] ) ? floatval( $_GET['min_price'] ) : 0;
		$max = isset( $_GET['max_price'] ) ? floatval( $_GET['max_price'] ) : 0;
		// phpcs:enable

		if ( $min > 0 ) {
			$meta_query[] = [
				'key'     => '_price',
				'value'   => $min,
				'compare' => '>=',
				'type'    => 'DECIMAL(10,2)',
			];
		}

		if ( $max > 0 ) {
			$meta_query[] = [
				'key'     => '_price',
				'value'   => $max,
				'compare' => '<=',
				'type'    => 'DECIMAL(10,2)',
			];
		}

		return $meta_query;
	}
	
	protected static function apply_request_overrides( $target_url, array $get_vars, $cb_current_url ) {

		add_filter( 'woocommerce_get_current_page_url', $cb_current_url, 9999 );

		// Backup server vars
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended
		$old = [
			'REQUEST_URI'  => $_SERVER['REQUEST_URI'] ?? null,
			'QUERY_STRING' => $_SERVER['QUERY_STRING'] ?? null,
			'_GET'         => $_GET,
		];
		// phpcs:enable

		// Override REQUEST_URI + QUERY_STRING for correct pagination links
		$parsed_path  = wp_parse_url( $target_url, PHP_URL_PATH );
		$parsed_query = wp_parse_url( $target_url, PHP_URL_QUERY );

		$_SERVER['REQUEST_URI']  = $parsed_path . ( $parsed_query ? ('?' . $parsed_query) : '' );
		$_SERVER['QUERY_STRING'] = $parsed_query ?: '';

		// Override $_GET only with scalars
		foreach ( $get_vars as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$_GET[ $k ] = $v;
			}
		}

		return $old;
	}

	protected static function restore_request_overrides( $old, $cb_current_url ) {

		remove_filter( 'woocommerce_get_current_page_url', $cb_current_url, 9999 );

		if ( $old['REQUEST_URI'] === null ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $old['REQUEST_URI'];
		}

		if ( $old['QUERY_STRING'] === null ) {
			unset( $_SERVER['QUERY_STRING'] );
		} else {
			$_SERVER['QUERY_STRING'] = $old['QUERY_STRING'];
		}

		$_GET = $old['_GET'];
	}

	/* ==========================================================
	   ENQUEUE FRONTEND ASSETS
	========================================================== */

	public static function enqueue_assets() {

		$base = SMTTOOL_URL . 'includes/modules/ajax-archive/assets/';

		/* -----------------------------------------------------------
		   Archive context features (filter, pagination, sorting, QV)
		----------------------------------------------------------- */
		if ( self::is_product_archive_context() ) {

			$has_archive_features =
				! empty( self::$settings['custom_sidebar'] ) ||
				! empty( self::$settings['ajax_pagination'] ) ||
				! empty( self::$settings['ajax_sorting'] ) ||
				! empty( self::$settings['ajaxify_blocks'] );

			if ( $has_archive_features ) {
				self::enqueue_archive_script();
			}

		} // end is_product_archive_context

		// Quick View - load on any frontend page (button can be placed anywhere via hook)
		if ( ! empty( self::$settings['quick_view'] ) ) {
			if ( empty( self::$settings['quick_view_no_css'] ) ) {
				wp_enqueue_style(
					'smttool-ajax-quick-view',
					$base . 'css/ajax-quick-view.css',
					[],
					SMTTOOL_VERSION
				);
			}
			// wc-add-to-cart-variation: required for variation form UI (attribute selects, price update).
			// wc-single-product is intentionally NOT loaded - it intercepts form.cart submit
			// and causes a page redirect instead of our self-managed AJAX add-to-cart.
			wp_enqueue_script( 'wc-add-to-cart-variation' );

			wp_enqueue_script(
				'smttool-ajax-quick-view',
				$base . 'js/ajax-quick-view.js',
				[ 'jquery', 'wc-add-to-cart-variation' ],
				SMTTOOL_VERSION,
				true
			);
			wp_localize_script( 'smttool-ajax-quick-view', 'SMTTOOL_QUICK_VIEW', [
				'rest_url' => rest_url( 'smt/v1/quick-view' ),
				'nonceUrl' => rest_url( 'smt/v1/archive-nonce' ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'atcNonce' => wp_create_nonce( 'smttool_ajax_archive_atc' ),
				'i18n'     => [
					'quick_view'     => __( 'Quick View', 'smt-toolkit' ),
					'close'          => __( 'Close', 'smt-toolkit' ),
					'view_product'   => __( 'Go to Product', 'smt-toolkit' ),
					'error'          => __( 'Could not add to cart. Please try again.', 'smt-toolkit' ),
					'select_options' => __( 'Please select product options.', 'smt-toolkit' ),
				],
			] );
		}

		/* -----------------------------------------------------------
		   My Account AJAX tabs
		----------------------------------------------------------- */
		if ( ! empty( self::$settings['ajaxify_my_account'] ) && is_account_page() ) {
			wp_enqueue_script(
				'smttool-ajax-myaccount',
				$base . 'js/ajax-myaccount.js',
				[],
				SMTTOOL_VERSION,
				true
			);
		}

		/* -----------------------------------------------------------
		   Single product AJAX Add to Cart
		----------------------------------------------------------- */
		if ( ! empty( self::$settings['ajax_single_cart'] ) && is_product() ) {
			wp_enqueue_script(
				'smttool-ajax-single-cart',
				$base . 'js/ajax-single-cart.js',
				[ 'jquery', 'wc-add-to-cart' ],
				SMTTOOL_VERSION,
				true
			);
			wp_localize_script( 'smttool-ajax-single-cart', 'SMTTOOL_SINGLE_CART', [
				'nonceUrl' => rest_url( 'smt/v1/archive-nonce' ),
				'atcNonce' => wp_create_nonce( 'smttool_ajax_archive_atc' ),
				'i18n'     => [
					'added'          => __( 'Added to cart!', 'smt-toolkit' ),
					'error'          => __( 'Could not add to cart. Please try again.', 'smt-toolkit' ),
					'select_options' => __( 'Please select product options.', 'smt-toolkit' ),
				],
			] );
		}
	}

	/* ==========================================================
	   FILTER SHORTCODES
	========================================================== */

	/**
	 * Enqueue the archive JS bundle (button/panel script + experimental block-filter
	 * script when ajaxify_blocks is on).  Context-agnostic: callable from shortcodes
	 * placed anywhere in the theme.  The theme is responsible for deciding where the
	 * shortcode renders; this just ensures the JS is available wherever it does.
	 */
	public static function enqueue_archive_script(): void {

		$base = SMTTOOL_URL . 'includes/modules/ajax-archive/assets/';

		wp_enqueue_script(
			'smttool-ajax-archive',
			$base . 'js/ajax-archive.js',
			[],
			SMTTOOL_VERSION,
			true
		);

		if ( ! self::$archive_script_localized ) {
			wp_localize_script(
				'smttool-ajax-archive',
				'SMTTOOL_AJAX_ARCHIVE',
				[
					'restUrl'         => trailingslashit( rest_url( 'smt/v1' ) ),
					'nonceUrl'        => rest_url( 'smt/v1/archive-nonce' ),
					'nonce'           => wp_create_nonce( 'wp_rest' ),
					'ajaxPagination'  => ! empty( self::$settings['ajax_pagination'] ),
					'ajaxSorting'     => ! empty( self::$settings['ajax_sorting'] ),
					'ajaxifyBlocks'   => ! empty( self::$settings['ajaxify_blocks'] ),
					'wrapperSelector' => self::$settings['wrapper_selector'] ?? '.smt-archive-content',
					'archiveContext'  => self::get_archive_context(),
				]
			);

			self::$archive_script_localized = true;
		}

		if ( ! empty( self::$settings['ajaxify_blocks'] ) ) {
			wp_enqueue_script(
				'smttool-ajax-archive-experimental',
				$base . 'js/ajax-archive-experimental.js',
				[ 'smttool-ajax-archive' ],
				SMTTOOL_VERSION,
				true
			);
		}
	}

	public static function render_button() {
		echo '<button class="smt-floating-filter-button" type="button">';
		echo esc_html__( 'Filters', 'smt-toolkit' );
		echo ' <span class="smt-filter-count"></span>';
		echo '</button>';
	}

	public static function filter_button_shortcode(): string {
		if ( empty( self::$settings['custom_sidebar'] ) ) {
			return '';
		}
		self::enqueue_archive_script();
		ob_start();
		self::render_button();
		return (string) ob_get_clean();
	}

	public static function render_panel() {
		echo '<div id="smt-filter-panel" hidden>';

		// ajaxify_blocks mode: panel starts empty; JS lazy-loads sidebar on first button click.
		// Non-ajaxify mode: sidebar widgets are rendered immediately.
		if ( empty( self::$settings['ajaxify_blocks'] ) && is_active_sidebar( 'smttool_ajax_sidebar' ) ) {
			dynamic_sidebar( 'smttool_ajax_sidebar' );
		}

		echo '</div>';
	}

	public static function filter_panel_shortcode(): string {
		if ( empty( self::$settings['custom_sidebar'] ) ) {
			return '';
		}
		self::enqueue_archive_script();
		ob_start();
		self::render_panel();
		return (string) ob_get_clean();
	}

	/* ==========================================================
	   CUSTOM AJAX: ADD TO CART  (?wc-ajax=smttool_atc)
	========================================================== */

	/**
	 * Add a product to the WooCommerce cart via our own WC AJAX endpoint.
	 *
	 * Advantages over ?wc-ajax=add_to_cart (WC core):
	 *  - Returns the actual WC session error notice as `message` so the
	 *    browser can display it inline instead of redirecting.
	 *  - Never emits a product_url redirect response.
	 *  - Works identically for simple and variable products.
	 *
	 * On success : outputs the standard WC fragment JSON
	 *              (cart_hash + fragments) via WC_AJAX::get_refreshed_fragments().
	 * On failure : outputs { "error": true, "message": "<notice text>" }.
	 */
	public static function handle_ajax_add_to_cart(): void {

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			wp_send_json( [ 'error' => true, 'message' => __( 'WooCommerce not available.', 'smt-toolkit' ) ] );
			return;
		}

		// CSRF guard — accept either WC core's add-to-cart nonce or our own.
		$nonce = isset( $_POST['security'] ) ? sanitize_text_field( wp_unslash( $_POST['security'] ) )
		       : ( isset( $_POST['nonce'] )    ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '' );
		$nonce_ok = $nonce && (
			wp_verify_nonce( $nonce, 'smttool_ajax_archive_atc' )
			|| wp_verify_nonce( $nonce, 'woocommerce-cart' )
			|| wp_verify_nonce( $nonce, 'wc_store_api' )
		);
		if ( ! $nonce_ok ) {
			// `code` lets the JS distinguish a stale page-cached nonce (retry
			// once with a fresh one from /archive-nonce) from real failures.
			wp_send_json( [
				'error'   => true,
				'code'    => 'bad_nonce',
				'message' => __( 'Security check failed. Please refresh the page and try again.', 'smt-toolkit' ),
			] );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$post_data    = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Individual fields are sanitized below.
		$product_id   = absint( $post_data['product_id'] ?? 0 );
		$quantity     = max( 1, wc_stock_amount( wc_clean( $post_data['quantity'] ?? 1 ) ) );
		$variation_id = absint( $post_data['variation_id'] ?? 0 );
		$variations   = [];

		foreach ( $post_data as $key => $value ) {
			if ( strpos( $key, 'attribute_' ) === 0 ) {
				$variations[ sanitize_title( $key ) ] = wc_clean( $value );
			}
		}
		// phpcs:enable

		// Wipe pre-existing notices so we only capture notices from this add.
		wc_clear_notices();

		$cart_key = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variations );

		if ( ! $cart_key ) {
			$notices = wc_get_notices( 'error' );
			$message = ! empty( $notices )
				? wp_strip_all_tags( $notices[0]['notice'] ?? '' )
				: '';
			wc_clear_notices();
			wp_send_json( [
				'error'   => true,
				'message' => $message ?: __( 'Could not add to cart.', 'smt-toolkit' ),
			] );
			return;
		}

		// Success - mirror WC_AJAX::add_to_cart() success flow.
		wc_clear_notices();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook required for add-to-cart compatibility.
		do_action( 'woocommerce_ajax_added_to_cart', $product_id );

		if ( 'yes' === get_option( 'woocommerce_cart_redirect_after_add' ) ) {
			wc_add_to_cart_message( [ $product_id => $quantity ], true );
		}

		// Outputs the fragment JSON and calls wp_die().
		WC_AJAX::get_refreshed_fragments();
	}
}
