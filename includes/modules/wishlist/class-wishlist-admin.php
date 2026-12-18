<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Wishlist_Admin {

	public static function render_page(): void {

		$s     = SMTTOOL_Data_Provider::get_wishlist();
		$pages = get_pages( [ 'post_status' => 'publish' ] );

		?>
		<!-- ── Header ── -->
		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e( 'Let customers save favourite products to wishlists, share them via link, and manage multiple wishlists from My Account. Use the provided action hooks to place the button and counter anywhere in your theme.', 'smt-toolkit' ); ?>
			</p>
		</div>

		<div class="smt-settings-layout">

			<!-- ── Left nav ── -->
			<div class="smt-settings-nav smt-card">
				<ul>
					<li><a href="#" data-tab="settings" class="active"><?php esc_html_e( 'Settings', 'smt-toolkit' ); ?></a></li>
					<li><a href="#" data-tab="hooks"><?php esc_html_e( 'Theme Hooks', 'smt-toolkit' ); ?></a></li>
				</ul>
			</div>

			<!-- ── Content ── -->
			<div class="smt-settings-content">

				<div class="smt-wl-notice" style="display:none"></div>

				<!-- =====================================================
				     TAB: SETTINGS
				     ===================================================== -->
				<div class="smt-card smt-settings-tab active" data-tab="settings">

					<div class="smt-card-title">
						<h3><?php esc_html_e( 'Wishlist Settings', 'smt-toolkit' ); ?></h3>
					</div>

					<form id="smt-wl-settings-form" class="smt-form">

						<!-- Auto-remove on cart -->
						<div class="smt-toggle-row">
							<div class="smt-toggle-text">
								<span class="smt-toggle-title"><?php esc_html_e( 'Auto-remove when added to cart', 'smt-toolkit' ); ?></span>
								<span class="smt-toggle-hint"><?php esc_html_e( 'Remove the product from all wishlists once the customer adds it to their cart.', 'smt-toolkit' ); ?></span>
							</div>
							<label class="smt-switch">
								<input type="checkbox" name="auto_remove_on_cart" value="1" <?php checked( ! empty( $s['auto_remove_on_cart'] ) ); ?>>
								<span class="smt-switch-ui"></span>
							</label>
						</div>

						<!-- Allow comments -->
						<div class="smt-toggle-row">
							<div class="smt-toggle-text">
								<span class="smt-toggle-title"><?php esc_html_e( 'Allow customer notes', 'smt-toolkit' ); ?></span>
								<span class="smt-toggle-hint"><?php esc_html_e( 'Customers can add a personal note to each item in their wishlist.', 'smt-toolkit' ); ?></span>
							</div>
							<label class="smt-switch">
								<input type="checkbox" name="allow_comments" value="1" <?php checked( ! empty( $s['allow_comments'] ) ); ?>>
								<span class="smt-switch-ui"></span>
							</label>
						</div>

						<!-- Enable share link -->
						<div class="smt-toggle-row">
							<div class="smt-toggle-text">
								<span class="smt-toggle-title"><?php esc_html_e( 'Share link', 'smt-toolkit' ); ?></span>
								<span class="smt-toggle-hint"><?php esc_html_e( 'Customers can copy a public read-only link to their wishlist.', 'smt-toolkit' ); ?></span>
							</div>
							<label class="smt-switch">
								<input type="checkbox" name="enable_share_link" value="1" <?php checked( ! empty( $s['enable_share_link'] ) ); ?>>
								<span class="smt-switch-ui"></span>
							</label>
						</div>

						<!-- Social share -->
						<div class="smt-toggle-row">
							<div class="smt-toggle-text">
								<span class="smt-toggle-title"><?php esc_html_e( 'Social share buttons', 'smt-toolkit' ); ?></span>
								<span class="smt-toggle-hint"><?php esc_html_e( 'Show Facebook / X / Telegram / WhatsApp share buttons on the wishlist page. Requires Share Link to be enabled.', 'smt-toolkit' ); ?></span>
							</div>
							<label class="smt-switch">
								<input type="checkbox" name="social_share" value="1" <?php checked( ! empty( $s['social_share'] ) ); ?>>
								<span class="smt-switch-ui"></span>
							</label>
						</div>

						<!-- Multiple wishlists -->
						<div class="smt-toggle-row">
							<div class="smt-toggle-text">
								<span class="smt-toggle-title"><?php esc_html_e( 'Multiple wishlists', 'smt-toolkit' ); ?></span>
								<span class="smt-toggle-hint"><?php esc_html_e( 'Allow customers to create and manage several named wishlists.', 'smt-toolkit' ); ?></span>
							</div>
							<label class="smt-switch">
								<input type="checkbox" name="multi_wishlist" value="1" id="smt-wl-multi" <?php checked( ! empty( $s['multi_wishlist'] ) ); ?>>
								<span class="smt-switch-ui"></span>
							</label>
						</div>

						<!-- Max wishlists (shown only when multi is on) -->
						<div id="smt-wl-max-row" class="smt-field smt-field-inline"
							style="<?php echo empty( $s['multi_wishlist'] ) ? 'display:none' : ''; ?>">
							<label for="smt-wl-max"><?php esc_html_e( 'Maximum wishlists per customer', 'smt-toolkit' ); ?></label>
							<input type="number" id="smt-wl-max" name="max_wishlists"
								min="2" max="20"
								value="<?php echo esc_attr( $s['max_wishlists'] ?? 3 ); ?>">
						</div>

						<!-- Disable frontend styles -->
						<div class="smt-toggle-row">
							<div class="smt-toggle-text">
								<span class="smt-toggle-title"><?php esc_html_e( "Don't add frontend styles", 'smt-toolkit' ); ?></span>
								<span class="smt-toggle-hint"><?php esc_html_e( 'Disable the built-in wishlist stylesheet. Enable this when your theme handles all wishlist layout and colours.', 'smt-toolkit' ); ?></span>
							</div>
							<label class="smt-switch">
								<input type="checkbox" name="disable_frontend_styles" value="1" <?php checked( ! empty( $s['disable_frontend_styles'] ) ); ?>>
								<span class="smt-switch-ui"></span>
							</label>
						</div>

						<!-- Wishlist page -->
						<div class="smt-field smt-field-inline">
							<label for="smt-wl-page-id"><?php esc_html_e( 'Wishlist page', 'smt-toolkit' ); ?></label>
							<select id="smt-wl-page-id" name="wishlist_page_id">
								<option value=""><?php esc_html_e( '- select page -', 'smt-toolkit' ); ?></option>
								<?php foreach ( $pages as $page ) : ?>
									<option value="<?php echo esc_attr( $page->ID ); ?>"
										<?php selected( (int) ( $s['wishlist_page_id'] ?? 0 ), $page->ID ); ?>>
										<?php echo esc_html( $page->post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<span class="description">
								<?php esc_html_e( 'Add the shortcode [smttool_wishlist] to this page.', 'smt-toolkit' ); ?>
							</span>
						</div>

						<div class="smt-actions">
							<button type="submit" class="button button-primary smt-wl-save-btn">
								<?php esc_html_e( 'Save Settings', 'smt-toolkit' ); ?>
							</button>
						</div>

					</form>
				</div><!-- /settings tab -->

				<!-- =====================================================
				     TAB: THEME HOOKS
				     ===================================================== -->
				<div class="smt-card smt-settings-tab" data-tab="hooks">

					<div class="smt-card-title">
						<h3><?php esc_html_e( 'Theme Hooks', 'smt-toolkit' ); ?></h3>
					</div>

					<p class="description" style="margin-bottom:24px">
						<?php esc_html_e( 'Use these hooks to place the wishlist button and counter anywhere in your theme templates.', 'smt-toolkit' ); ?>
					</p>

					<!-- Hook 1: Add to wishlist button -->
					<div class="smt-wl-hook-block">
						<h4 class="smt-wl-hook-name">
							<code>smttool_add_to_wishlist_button</code>
							<span class="smt-wl-hook-type">action</span>
						</h4>
						<p class="smt-wl-hook-desc">
							<?php esc_html_e( 'Renders the add-to-wishlist heart button for a specific product. Pass the product ID as the first argument. The button gets the CSS class "added" automatically when the product is already in the customer\'s wishlist.', 'smt-toolkit' ); ?>
						</p>

						<p class="smt-wl-hook-subtitle"><?php esc_html_e( 'In a WooCommerce archive template (e.g. content-product.php):', 'smt-toolkit' ); ?></p>
						<pre class="smt-wl-code"><code>&lt;?php
// woocommerce/content-product.php

do_action( 'smttool_add_to_wishlist_button', get_the_ID() );
?&gt;</code></pre>

						<p class="smt-wl-hook-subtitle"><?php esc_html_e( 'On a single product page (e.g. content-single-product.php):', 'smt-toolkit' ); ?></p>
						<pre class="smt-wl-code"><code>&lt;?php
// woocommerce/single-product/add-to-cart/simple.php
// or in functions.php:

add_action( 'woocommerce_single_product_summary', function () {
    global $product;
    do_action( 'smttool_add_to_wishlist_button', $product->get_id() );
}, 35 );
?&gt;</code></pre>

					</div>

					<hr class="smt-wl-hook-divider">

					<!-- Hook 2: Wishlist counter -->
					<div class="smt-wl-hook-block">
						<h4 class="smt-wl-hook-name">
							<code>smttool_wishlist_counter</code>
							<span class="smt-wl-hook-type">action</span>
						</h4>
						<p class="smt-wl-hook-desc">
							<?php esc_html_e( 'Renders a button with the current wishlist item count. Clicking it opens the quick-view modal. The counter span updates automatically via JS whenever items are added or removed.', 'smt-toolkit' ); ?>
						</p>

						<p class="smt-wl-hook-subtitle"><?php esc_html_e( 'In header.php (e.g. next to cart icon):', 'smt-toolkit' ); ?></p>
						<pre class="smt-wl-code"><code>&lt;?php
// header.php

do_action( 'smttool_wishlist_counter' );
?&gt;</code></pre>

						<p class="smt-wl-hook-subtitle"><?php esc_html_e( 'Add to a WooCommerce / WordPress nav menu via functions.php:', 'smt-toolkit' ); ?></p>
						<pre class="smt-wl-code"><code>add_filter( 'wp_nav_menu_items', function ( $items, $args ) {
    // Change 'primary' to your menu theme_location
    if ( 'primary' !== $args-&gt;theme_location ) {
        return $items;
    }

    ob_start();
    smttool_wishlist_counter(); // always safe - does nothing if module disabled
    $counter = ob_get_clean();

    $items .= '&lt;li class="menu-item smt-wishlist-menu-item"&gt;'
        . $counter
        . '&lt;/li&gt;';

    return $items;
}, 10, 2 );</code></pre>

						<p class="smt-wl-hook-subtitle"><?php esc_html_e( 'WooCommerce My Account tab URL (for reference):', 'smt-toolkit' ); ?></p>
						<pre class="smt-wl-code"><code>&lt;?php
// My Account -> Wishlist tab URL (endpoint slug: "wl")
echo wc_get_account_endpoint_url( 'wl' );
// e.g. https://yoursite.com/my-account/wl/
?&gt;</code></pre>

						<p class="smt-wl-hook-subtitle"><?php esc_html_e( 'HTML output (for CSS targeting):', 'smt-toolkit' ); ?></p>
						<pre class="smt-wl-code"><code>&lt;!-- Rendered HTML --&gt;
&lt;button class="smt-wl-counter-wrap" type="button"&gt;
    &lt;span class="smt-wl-counter-icon"&gt;&lt;/span&gt;
    &lt;span class="smt-wl-counter"&gt;3&lt;/span&gt;  &lt;!-- hidden when 0 --&gt;
&lt;/button&gt;</code></pre>
					</div>

				</div><!-- /hooks tab -->

			</div><!-- .smt-settings-content -->
		</div><!-- .smt-settings-layout -->
		<?php
	}
}
