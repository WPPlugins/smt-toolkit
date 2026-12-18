<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Wishlist_Frontend {

	public static function init(): void {

		// Scripts & styles
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );

		// Theme hooks - manual placement only; no auto-injection
		// Use smttool_wishlist_button( $id ) or do_action( 'smttool_add_to_wishlist_button', $id ) in templates
		add_action( 'smttool_add_to_wishlist_button', [ __CLASS__, 'render_button_for_product' ], 10, 1 );
		add_action( 'smttool_wishlist_counter',        [ __CLASS__, 'render_counter' ] );

		// Auto-remove from wishlist when added to cart
		add_action( 'woocommerce_add_to_cart', [ __CLASS__, 'maybe_remove_on_cart' ], 10, 3 );

		// WooCommerce My Account endpoint
		// Endpoint slug is "wl" (not "wishlist") to avoid rewrite conflict with a
		// WordPress page that has the slug "wishlist".
		// NOTE: register_endpoint() (add_rewrite_endpoint) is hooked to 'init' from
		// SMTTOOL_Wishlist_Module::init() so it runs on admin requests too - do NOT
		// re-add it here or it will fire twice on every frontend page load.
		add_filter( 'woocommerce_account_menu_items',       [ __CLASS__, 'add_account_menu_item' ] );
		add_action( 'woocommerce_account_wl_endpoint',      [ __CLASS__, 'render_account_wishlist' ] );

		// Shortcode [smttool_wishlist]
		add_shortcode( 'smttool_wishlist', [ __CLASS__, 'render_shortcode' ] );
	}

	/* ------------------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------------------ */

	public static function enqueue_assets(): void {

		$s = SMTTOOL_Data_Provider::get_wishlist();

		if ( empty( $s['disable_frontend_styles'] ) ) {
			wp_enqueue_style(
				'smttool-wishlist',
				SMTTOOL_URL . 'includes/modules/wishlist/assets/css/wishlist-frontend.css',
				[],
				SMTTOOL_VERSION
			);
		}

		wp_enqueue_script(
			'smttool-wishlist',
			SMTTOOL_URL . 'includes/modules/wishlist/assets/js/wishlist-frontend.js',
			[],           // No jQuery - vanilla JS
			SMTTOOL_VERSION,
			true
		);

		$user_id = get_current_user_id();

		// Products the current user already wishlisted (for initial button state)
		$wishlisted_ids = $user_id ? SMTTOOL_Wishlist_DB::get_user_product_ids( $user_id ) : [];
		$total_count    = $user_id ? SMTTOOL_Wishlist_DB::get_user_total_count( $user_id ) : 0;

		// "View wishlist" URL: prefer the settings page, fall back to My Account endpoint
		$page_url = '';
		if ( ! empty( $s['wishlist_page_id'] ) ) {
			$page_url = get_permalink( (int) $s['wishlist_page_id'] ) ?: '';
		}
		if ( ! $page_url && function_exists( 'wc_get_account_endpoint_url' ) ) {
			$page_url = wc_get_account_endpoint_url( 'wl' );
		}

		// Preload user's wishlists for the multi-wishlist picker
		$wishlists_data = [];
		if ( $user_id && ! empty( $s['multi_wishlist'] ) ) {
			foreach ( SMTTOOL_Wishlist_DB::get_user_wishlists( $user_id ) as $wl ) {
				$wishlists_data[] = [
					'id'         => (int) $wl['id'],
					'name'       => $wl['name'],
					'is_default' => (bool) $wl['is_default'],
				];
			}
		}

		// NOTE on full-page caching: this nonce is baked into the page HTML and
		// goes stale after the nonce lifetime. Acceptable here because every
		// wishlist AJAX action requires login, and page caches bypass logged-in
		// users. If a GUEST wishlist is ever added, reuse the fresh-nonce
		// endpoint pattern from the AJAX archive module (smt/v1/archive-nonce).
		wp_localize_script( 'smttool-wishlist', 'SMTTOOL_WL', [
			'ajaxurl'           => admin_url( 'admin-ajax.php' ),
			'nonce'             => wp_create_nonce( 'smttool_wishlist_nonce' ),
			'logged_in'         => (bool) $user_id,
			'login_url'         => wc_get_page_permalink( 'myaccount' ),
			'wishlisted_ids'    => array_values( $wishlisted_ids ),
			'total_count'       => $total_count,
			'wishlist_page_url' => esc_url( $page_url ),
			'wishlists'         => $wishlists_data,
			'settings'          => [
				'allow_comments'    => ! empty( $s['allow_comments'] ),
				'enable_share_link' => ! empty( $s['enable_share_link'] ),
				'multi_wishlist'    => ! empty( $s['multi_wishlist'] ),
				'max_wishlists'     => max( 2, absint( $s['max_wishlists'] ?? 3 ) ),
			],
			'i18n'              => [
				'add_to_wishlist'     => __( 'Add to wishlist',               'smt-toolkit' ),
				'added'               => __( 'In wishlist',                   'smt-toolkit' ),
				'remove'              => __( 'Remove',                        'smt-toolkit' ),
				'add_to_cart'         => __( 'Add to cart',                   'smt-toolkit' ),
				'wishlist'            => __( 'Wishlist',                      'smt-toolkit' ),
				'view_all'            => __( 'View wishlist',                 'smt-toolkit' ),
				'close'               => __( 'Close',                         'smt-toolkit' ),
				'loading'             => __( 'Loading...',                     'smt-toolkit' ),
				'empty'               => __( 'Your wishlist is empty.',       'smt-toolkit' ),
				'clear_all'           => __( 'Clear all',                     'smt-toolkit' ),
				'error'               => __( 'Something went wrong.',         'smt-toolkit' ),
				'login'               => __( 'Log in',                        'smt-toolkit' ),
				'guest_msg'           => __( 'Please log in to save items to your wishlist.', 'smt-toolkit' ),
				'confirm_clear'       => __( 'Clear all items from wishlist?', 'smt-toolkit' ),
				'confirm_delete_wl'   => __( 'Delete this wishlist?',         'smt-toolkit' ),
				'new_wishlist_name'   => __( 'New wishlist name:',            'smt-toolkit' ),
				'rename_wishlist'     => __( 'New name:',                     'smt-toolkit' ),
				'copied'              => __( 'Link copied!',                  'smt-toolkit' ),
				'save_to_wishlist'    => __( 'Save to wishlist',              'smt-toolkit' ),
				'new_wishlist'        => __( '+ New wishlist',                'smt-toolkit' ),
				'added_date'          => __( 'Added',                         'smt-toolkit' ),
				'adding'              => __( 'Adding...',                      'smt-toolkit' ),
				'choose_options'      => __( 'Choose options',                'smt-toolkit' ),
				'in_stock'            => __( 'In stock',                      'smt-toolkit' ),
				'out_of_stock'        => __( 'Out of stock',                  'smt-toolkit' ),
			],
		] );
	}

	/* ------------------------------------------------------------------
	 * Button output hooks
	 * ------------------------------------------------------------------ */

	/**
	 * Theme hook: do_action( 'smttool_add_to_wishlist_button', $product_id );
	 */
	public static function render_button_for_product( int $product_id ): void {
		self::render_button( $product_id );
	}

	/**
	 * Render the add-to-wishlist button for a product.
	 * CSS class "added" is set server-side only when user is logged in.
	 */
	private static function render_button( int $product_id ): void {

		$user_id         = get_current_user_id();
		$added           = false;
		static $wl_cache  = [];
		static $ids_cache = [];

		if ( $user_id ) {
			if ( ! array_key_exists( $user_id, $wl_cache ) ) {
				$wl_cache[ $user_id ] = SMTTOOL_Wishlist_DB::get_default_wishlist( $user_id );
			}

			$wl = $wl_cache[ $user_id ];
			if ( $wl ) {
				if ( ! array_key_exists( $user_id, $ids_cache ) ) {
					$ids_cache[ $user_id ] = array_fill_keys( SMTTOOL_Wishlist_DB::get_user_product_ids( $user_id ), true );
				}
				$added = ! empty( $ids_cache[ $user_id ][ $product_id ] );
			}
		}

		$classes = [ 'smt-wl-btn' ];
		if ( $added ) {
			$classes[] = 'added';
		}
		if ( (bool) apply_filters( 'smttool_wishlist_button_icon_only', false, $product_id, $added ) ) {
			$classes[] = 'smt-wl-btn-icon-only';
		}

		printf(
			'<button class="%s" data-product-id="%d" aria-label="%s" type="button">'
			. '<span class="smt-wl-btn-icon"></span>'
			. '<span class="smt-wl-btn-text">%s</span>'
			. '</button>',
			esc_attr( implode( ' ', $classes ) ),
			absint( $product_id ),
			$added ? esc_attr__( 'In wishlist', 'smt-toolkit' ) : esc_attr__( 'Add to wishlist', 'smt-toolkit' ),
			$added ? esc_html__( 'In wishlist', 'smt-toolkit' ) : esc_html__( 'Add to wishlist', 'smt-toolkit' )
		);
	}

	/* ------------------------------------------------------------------
	 * Counter output hook
	 * Theme: do_action( 'smttool_wishlist_counter' );
	 * ------------------------------------------------------------------ */

	public static function render_counter(): void {

		$count = 0;
		if ( is_user_logged_in() ) {
			$count = SMTTOOL_Wishlist_DB::get_user_total_count( get_current_user_id() );
		}

		echo '<button class="smt-wl-counter-wrap" aria-label="' . esc_attr__( 'Wishlist', 'smt-toolkit' ) . '" type="button">'
			. '<span class="smt-wl-counter-icon"></span>'
			. '<span class="smt-wl-counter"' . ( $count < 1 ? ' style="display:none"' : '' ) . '>'
			. esc_html( $count )
			. '</span>'
			. '</button>';
	}

	/* ------------------------------------------------------------------
	 * Auto-remove from wishlist when product added to cart
	 * ------------------------------------------------------------------ */

	public static function maybe_remove_on_cart( string $cart_item_key, int $product_id, int $quantity ): void {

		$s = SMTTOOL_Data_Provider::get_wishlist();
		if ( empty( $s['auto_remove_on_cart'] ) ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}

		// Resolve parent product for variations
		$parent_id = wp_get_post_parent_id( $product_id );
		$remove_id = $parent_id ?: $product_id;

		SMTTOOL_Wishlist_DB::remove_from_all_wishlists( $user_id, $remove_id );
		if ( $remove_id !== $product_id ) {
			SMTTOOL_Wishlist_DB::remove_from_all_wishlists( $user_id, $product_id );
		}
	}

	/* ------------------------------------------------------------------
	 * WooCommerce My Account - "Wishlist" tab
	 * ------------------------------------------------------------------ */

	public static function register_endpoint(): void {
		// "wl" endpoint avoids any conflict with a WordPress page whose slug is "wishlist".
		// My Account tab URL becomes /my-account/wl/
		// Called on 'init' from SMTTOOL_Wishlist_Module::init() on EVERY request (admin +
		// frontend) so that "Save Permalinks" from the WP admin always regenerates rules
		// that include this endpoint.
		add_rewrite_endpoint( 'wl', EP_PAGES );

		// Flush strategy - two complementary triggers:
		//
		// 1. Transient flag (set by install()): fires once after the module is enabled.
		//    Reliable as long as ANY page is loaded within 5 minutes of activation.
		//
		// 2. Rule-presence check: detects the case where the stored rules no longer
		//    contain 'wl' (e.g. someone saved Permalinks before this endpoint was
		//    registered, or the transient expired on an idle staging site).
		//    We check the raw option rather than calling get_option('rewrite_rules')
		//    to avoid triggering a full rule rebuild on every single request.
		if ( SMTTOOL_Cache::get_transient( 'smttool_wishlist_flush_rewrite' ) ) {
			SMTTOOL_Cache::delete_transient( 'smttool_wishlist_flush_rewrite' );
			flush_rewrite_rules( false );
			return;
		}

		// Fast path: if rules were confirmed OK recently, skip the loop entirely.
		if ( SMTTOOL_Cache::get_transient( 'smttool_wishlist_rules_ok' ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$rules = get_option( 'rewrite_rules', [] );
		if ( is_array( $rules ) && ! empty( $rules ) ) {
			// Check whether any stored rule references our endpoint.
			$has_wl = false;
			foreach ( array_values( $rules ) as $target ) {
				if ( is_string( $target ) && strpos( $target, 'wl=' ) !== false ) {
					$has_wl = true;
					break;
				}
			}
			if ( ! $has_wl ) {
				flush_rewrite_rules( false );
			} else {
				// Rules are confirmed good - skip this loop for the next 24 hours.
				SMTTOOL_Cache::set_transient( 'smttool_wishlist_rules_ok', 1, DAY_IN_SECONDS );
			}
		}
	}

	public static function add_account_menu_item( array $items ): array {
		// Insert before logout. Key must match the endpoint slug.
		$logout = $items['customer-logout'] ?? null;
		unset( $items['customer-logout'] );

		$items['wl'] = __( 'Wishlist', 'smt-toolkit' );

		if ( $logout !== null ) {
			$items['customer-logout'] = $logout;
		}

		return $items;
	}

	public static function render_account_wishlist(): void {
		echo self::build_wishlist_html( true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/* ------------------------------------------------------------------
	 * Shortcode [smttool_wishlist]
	 * ------------------------------------------------------------------ */

	public static function render_shortcode( $atts ): string {

		$s = SMTTOOL_Data_Provider::get_wishlist();

		// Public share view
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = sanitize_text_field( wp_unslash( $_GET['wl'] ?? '' ) );
		if ( $token ) {
			if ( empty( $s['enable_share_link'] ) ) {
				return '<p>' . esc_html__( 'Wishlist sharing is disabled.', 'smt-toolkit' ) . '</p>';
			}
			return self::build_public_wishlist_html( $token );
		}

		if ( ! is_user_logged_in() ) {
			return '<p class="smt-wl-login-notice">'
				. wp_kses_post(
					sprintf(
						/* translators: %s: login URL */
						__( 'Please <a href="%s">log in</a> to view your wishlist.', 'smt-toolkit' ),
						esc_url( wc_get_page_permalink( 'myaccount' ) )
					)
				)
				. '</p>';
		}

		return self::build_wishlist_html( false );
	}

	/* ------------------------------------------------------------------
	 * Build wishlist HTML (for both shortcode and My Account)
	 * ------------------------------------------------------------------ */

	private static function build_wishlist_html( bool $is_account ): string {

		$user_id = get_current_user_id();
		$s       = SMTTOOL_Data_Provider::get_wishlist();
		$multi   = ! empty( $s['multi_wishlist'] );
		$max     = max( 2, absint( $s['max_wishlists'] ?? 3 ) );

		$wishlists = SMTTOOL_Wishlist_DB::get_user_wishlists( $user_id );
		if ( empty( $wishlists ) ) {
			SMTTOOL_Wishlist_DB::get_or_create_default( $user_id );
			$wishlists = SMTTOOL_Wishlist_DB::get_user_wishlists( $user_id );
		}

		// Batch-load item counts for tab display to avoid N+1 queries.
		$wl_counts = $multi
			? SMTTOOL_Wishlist_DB::get_item_counts( array_map( 'intval', array_column( $wishlists, 'id' ) ) )
			: [];

		ob_start();
		?>
		<div class="smt-wl-page">

			<?php if ( $multi ) : ?>
			<div class="smt-wl-tabs-nav">
				<?php foreach ( $wishlists as $wl ) :
					$count = $wl_counts[ (int) $wl['id'] ] ?? 0;
					?>
					<button class="smt-wl-tab-btn" data-wishlist-id="<?php echo esc_attr( $wl['id'] ); ?>">
						<?php echo esc_html( $wl['name'] ); ?>
						<span class="smt-wl-tab-count">(<?php echo esc_html( $count ); ?>)</span>
					</button>
				<?php endforeach; ?>

				<?php if ( count( $wishlists ) < $max ) : ?>
					<button class="smt-wl-create-btn" type="button">
						<?php esc_html_e( '+ New Wishlist', 'smt-toolkit' ); ?>
					</button>
				<?php endif; ?>
			</div>
			<?php endif; ?>

			<?php
			$first = true;
			foreach ( $wishlists as $wl ) :
				$wishlist_id = (int) $wl['id'];
				$items       = SMTTOOL_Wishlist_DB::get_items( $wishlist_id );
			?>
			<div class="smt-wl-section" data-wishlist-id="<?php echo esc_attr( $wishlist_id ); ?>"
				<?php echo $first ? '' : 'hidden'; ?>>

				<div class="smt-wl-section-header">

					<?php if ( $multi ) : ?>
						<span class="smt-wl-section-name"><?php echo esc_html( $wl['name'] ); ?></span>

						<button class="smt-wl-rename-btn button" type="button"
							data-wishlist-id="<?php echo esc_attr( $wishlist_id ); ?>">
							<?php esc_html_e( 'Rename', 'smt-toolkit' ); ?>
						</button>

						<?php if ( ! $wl['is_default'] ) : ?>
							<button class="smt-wl-delete-wl-btn button" type="button"
								data-wishlist-id="<?php echo esc_attr( $wishlist_id ); ?>">
								<?php esc_html_e( 'Delete wishlist', 'smt-toolkit' ); ?>
							</button>
						<?php endif; ?>
					<?php endif; ?>

					<?php if ( ! empty( $s['enable_share_link'] ) ) :
						$share_page = ! empty( $s['wishlist_page_id'] )
							? get_permalink( (int) $s['wishlist_page_id'] )
							: get_permalink();
						$share_url  = add_query_arg( 'wl', $wl['share_token'], $share_page );
						?>
						<button class="smt-wl-copy-link-btn button" type="button"
							data-url="<?php echo esc_url( $share_url ); ?>">
							<?php esc_html_e( 'Share wishlist', 'smt-toolkit' ); ?>
						</button>
					<?php endif; ?>

				</div><!-- .smt-wl-section-header -->

				<?php self::render_items_table( $items, $wishlist_id, $s ); ?>

				<?php if ( ! empty( $items ) ) : ?>
					<div class="smt-wl-section-footer">
						<button class="smt-wl-clear-page-btn button" type="button"
							data-wishlist-id="<?php echo esc_attr( $wishlist_id ); ?>">
							<?php esc_html_e( 'Clear all', 'smt-toolkit' ); ?>
						</button>
					</div>
				<?php endif; ?>

				<?php
				// Social share - delegate to Social module so enabled providers,
				// Viber mobile-only rule and markup are controlled in one place.
				if ( ! empty( $s['social_share'] ) && ! empty( $s['enable_share_link'] ) && class_exists( 'SMTTOOL_Social_Share' ) ) :
					$page_title   = get_bloginfo( 'name' ) . ' - ' . __( 'My Wishlist', 'smt-toolkit' );
					$share_buttons = SMTTOOL_Social_Share::render_for_url( $share_url ?? '', $page_title );
					if ( $share_buttons ) :
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside render_for_url()
						echo $share_buttons;
					endif;
				endif; ?>

			</div><!-- .smt-wl-section -->
			<?php
			$first = false;
			endforeach;
			?>

		</div><!-- .smt-wl-page -->
		<?php
		return ob_get_clean();
	}

	/* ------------------------------------------------------------------
	 * Items table
	 * ------------------------------------------------------------------ */

	private static function render_items_table( array $items, int $wishlist_id, array $s ): void {

		$allow_comments = ! empty( $s['allow_comments'] );

		if ( empty( $items ) ) {
			echo '<p class="smt-wl-empty">' . esc_html__( 'No items in this wishlist.', 'smt-toolkit' ) . '</p>';
			return;
		}

		self::prime_item_caches( $items );
		?>
		<table class="smt-wl-items-table shop_table">
			<thead>
				<tr>
					<th colspan="2"><?php esc_html_e( 'Product', 'smt-toolkit' ); ?></th>
					<th><?php esc_html_e( 'Price', 'smt-toolkit' ); ?></th>
					<th><?php esc_html_e( 'Stock', 'smt-toolkit' ); ?></th>
					<th><?php esc_html_e( 'Date added', 'smt-toolkit' ); ?></th>
					<?php if ( $allow_comments ) : ?>
						<th><?php esc_html_e( 'Note', 'smt-toolkit' ); ?></th>
					<?php endif; ?>
					<th><?php esc_html_e( 'Actions', 'smt-toolkit' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $items as $item ) :
				$product = wc_get_product( $item['product_id'] );
				if ( ! $product ) {
					continue;
				}
				?>
				<tr class="smt-wl-item-row"
					data-product-id="<?php echo esc_attr( $item['product_id'] ); ?>"
					data-wishlist-id="<?php echo esc_attr( $wishlist_id ); ?>">

					<td class="smt-wl-thumb">
						<a href="<?php echo esc_url( $product->get_permalink() ); ?>">
							<?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail' ) ); ?>
						</a>
					</td>

					<td class="smt-wl-name">
						<a href="<?php echo esc_url( $product->get_permalink() ); ?>">
							<?php echo esc_html( $product->get_name() ); ?>
						</a>
					</td>

					<td class="smt-wl-price">
						<?php echo wp_kses_post( $product->get_price_html() ); ?>
					</td>

					<td class="smt-wl-stock">
						<?php if ( $product->is_in_stock() ) : ?>
							<span class="smt-wl-stock-in"><?php esc_html_e( 'In stock', 'smt-toolkit' ); ?></span>
						<?php else : ?>
							<span class="smt-wl-stock-out"><?php esc_html_e( 'Out of stock', 'smt-toolkit' ); ?></span>
						<?php endif; ?>
					</td>

					<td class="smt-wl-date">
						<?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $item['added_at'] ) ) ); ?>
					</td>

					<?php if ( $allow_comments ) : ?>
					<td class="smt-wl-comment">
						<input type="text"
							class="smt-wl-comment-input"
							value="<?php echo esc_attr( $item['comment'] ); ?>"
							placeholder="<?php esc_attr_e( 'Add a note...', 'smt-toolkit' ); ?>"
							data-product-id="<?php echo esc_attr( $item['product_id'] ); ?>"
							data-wishlist-id="<?php echo esc_attr( $wishlist_id ); ?>">
					</td>
					<?php endif; ?>

					<td class="smt-wl-item-actions">
						<?php if ( $product->is_purchasable() && $product->is_in_stock() ) : ?>
							<?php if ( $product->is_type( 'simple' ) ) : ?>
								<button type="button"
									class="button smt-wl-atc-btn"
									data-product-id="<?php echo esc_attr( $product->get_id() ); ?>"
									data-wishlist-id="<?php echo esc_attr( $wishlist_id ); ?>">
									<?php esc_html_e( 'Add to cart', 'smt-toolkit' ); ?>
								</button>
							<?php else : ?>
								<a href="<?php echo esc_url( $product->get_permalink() ); ?>" class="button">
									<?php esc_html_e( 'Choose options', 'smt-toolkit' ); ?>
								</a>
							<?php endif; ?>
						<?php endif; ?>
						<button class="smt-wl-remove-page-btn" type="button"
							aria-label="<?php esc_attr_e( 'Remove', 'smt-toolkit' ); ?>"
							data-product-id="<?php echo esc_attr( $item['product_id'] ); ?>"
							data-wishlist-id="<?php echo esc_attr( $wishlist_id ); ?>">
							&times;
						</button>
					</td>

				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Prime post / meta / term caches for a list of wishlist item rows in one
	 * batch — mirrors the AJAX modal handler. Without this, every table row
	 * issued its own product, meta and term queries (N+1: ~3 queries per item).
	 */
	private static function prime_item_caches( array $items ): void {
		$product_ids = array_values( array_filter( array_map(
			static fn( $r ) => (int) ( $r['product_id'] ?? 0 ),
			$items
		) ) );

		if ( empty( $product_ids ) ) {
			return;
		}

		_prime_post_caches( $product_ids, true, true );
		update_object_term_cache( $product_ids, 'product' );
	}

	/* ------------------------------------------------------------------
	 * Public share view (read-only)
	 * ------------------------------------------------------------------ */

	private static function build_public_wishlist_html( string $token ): string {

		if ( strlen( $token ) < 8 ) {
			return '';
		}

		$wl = SMTTOOL_Wishlist_DB::get_wishlist_by_token( $token );
		if ( ! $wl ) {
			return '<p>' . esc_html__( 'Wishlist not found.', 'smt-toolkit' ) . '</p>';
		}

		$owner = get_userdata( (int) $wl['user_id'] );
		$name  = $owner ? $owner->display_name : '';

		$items = SMTTOOL_Wishlist_DB::get_items( (int) $wl['id'] );
		self::prime_item_caches( $items );

		ob_start();
		?>
		<div class="smt-wl-public-page">
			<?php if ( $name ) : ?>
				<p class="smt-wl-public-owner">
					<?php
					printf(
						/* translators: %s: customer display name */
						esc_html__( '%s\'s wishlist', 'smt-toolkit' ),
						esc_html( $name )
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( empty( $items ) ) : ?>
				<p class="smt-wl-empty"><?php esc_html_e( 'This wishlist is empty.', 'smt-toolkit' ); ?></p>
			<?php else : ?>
				<table class="smt-wl-items-table smt-wl-public-table shop_table">
					<thead>
						<tr>
							<th colspan="2"><?php esc_html_e( 'Product', 'smt-toolkit' ); ?></th>
							<th><?php esc_html_e( 'Price', 'smt-toolkit' ); ?></th>
							<th><?php esc_html_e( 'Stock', 'smt-toolkit' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $items as $item ) :
						$product = wc_get_product( $item['product_id'] );
						if ( ! $product ) continue;
						?>
						<tr>
							<td class="smt-wl-thumb">
								<a href="<?php echo esc_url( $product->get_permalink() ); ?>">
									<?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail' ) ); ?>
								</a>
							</td>
							<td class="smt-wl-name">
								<a href="<?php echo esc_url( $product->get_permalink() ); ?>">
									<?php echo esc_html( $product->get_name() ); ?>
								</a>
							</td>
							<td class="smt-wl-price">
								<?php echo wp_kses_post( $product->get_price_html() ); ?>
							</td>
							<td class="smt-wl-stock">
								<?php echo wc_get_stock_html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}
}
