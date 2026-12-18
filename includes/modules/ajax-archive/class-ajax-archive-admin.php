<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_Ajax_Archive_Admin {

	/**
	 * Render module page
	 */
	public static function render_page() {

		$options = SMTTOOL_Data_Provider::get_ajax_archive_settings();

		$ajax_pagination      = ! empty( $options['ajax_pagination'] );
		$ajax_sorting         = ! empty( $options['ajax_sorting'] );
		$custom_sidebar       = ! empty( $options['custom_sidebar'] );
		$ajaxify_blocks       = ! empty( $options['ajaxify_blocks'] );
		$floating             = ! empty( $options['floating'] );
		$wrapper_selector     = $options['wrapper_selector'] ?? '.smt-archive-content';
		$ajaxify_my_account   = ! empty( $options['ajaxify_my_account'] );
		$ajax_single_cart     = ! empty( $options['ajax_single_cart'] );
		$quick_view           = ! empty( $options['quick_view'] );
		$quick_view_no_css    = ! empty( $options['quick_view_no_css'] );
		?>

		<!-- ==========================
		      HEADER CARD
		=========================== -->
		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e(
					'AJAX-powered WooCommerce engine: archive filters, pagination, sorting, My Account tabs, single-page add-to-cart and Quick View modal. All styling taken from theme.',
					'smt-toolkit'
				); ?>
			</p>
		</div>


		<!-- ==========================
		      SETTINGS CARD
		=========================== -->
		<div class="smt-card">

			<div class="smt-card-title">
				<h3><?php esc_html_e('Archive Engine Settings', 'smt-toolkit'); ?></h3>
			</div>

			<div class="smt-card-body smt-form">

				<!-- Ajax Pagination -->
				<div class="smt-toggle-row">
					<div class="smt-toggle-text">
						<p class="smt-toggle-title">
							<?php esc_html_e('Enable Ajax Pagination', 'smt-toolkit'); ?>
						</p>
						<p class="smt-toggle-hint">
							<?php esc_html_e('Activates Ajax pagination on product pages.', 'smt-toolkit'); ?>
						</p>
					</div>

					<label class="smt-switch">
						<input type="checkbox" id="smttool_ajax_pagination" <?php checked( $ajax_pagination ); ?>>
						<span class="smt-switch-ui"></span>
					</label>
				</div>

				<!-- Ajax Sorting -->
				<div class="smt-toggle-row">
					<div class="smt-toggle-text">
						<p class="smt-toggle-title">
							<?php esc_html_e('Enable Ajax Sorting', 'smt-toolkit'); ?>
						</p>
						<p class="smt-toggle-hint">
							<?php esc_html_e('Activates Ajax sorting for products.', 'smt-toolkit'); ?>
						</p>
					</div>

					<label class="smt-switch">
						<input type="checkbox" id="smttool_ajax_sorting" <?php checked( $ajax_sorting ); ?>>
						<span class="smt-switch-ui"></span>
					</label>
				</div>

				<!-- Wrapper Selector -->
				<div class="smt-field">
					<label for="smttool_ajax_wrapper">
						<?php esc_html_e('Archive Wrapper Selector', 'smt-toolkit'); ?>
						<p class="smt-toggle-hint">
							<?php esc_html_e(
								'Must wrap sorting, products and pagination. Example: .smt-archive-content or #archive-wrapper',
								'smt-toolkit'
							); ?>
						</p>
					</label>
					<input
						type="text"
						id="smttool_ajax_wrapper"
						value="<?php echo esc_attr( $wrapper_selector ); ?>"
						placeholder=".smt-archive-content"
					>
				</div>
				
				<!-- Custom Sidebar -->
				<div class="smt-section-divider">
					<span><?php esc_html_e( 'Sidebar', 'smt-toolkit' ); ?></span>
				</div>
				
				<div class="smt-toggle-row">
					<div class="smt-toggle-text">
						<p class="smt-toggle-title">
							<?php esc_html_e('Custom Archive Sidebar', 'smt-toolkit'); ?>
						</p>
						<p class="smt-toggle-hint">
							<?php esc_html_e('Create custom widget area for product filters with ID - smttool_ajax_sidebar.', 'smt-toolkit'); ?>
						</p>
					</div>

					<label class="smt-switch">
						<input type="checkbox" id="smttool_custom_sidebar" <?php checked( $custom_sidebar ); ?>>
						<span class="smt-switch-ui"></span>
					</label>
				</div>
				
				<!-- Position -->
				<div class="smt-toggle-row">
					<div class="smt-toggle-text">
						<p class="smt-toggle-title">
							<?php esc_html_e('Filters Button', 'smt-toolkit'); ?>
						</p>
						<p class="smt-toggle-hint">
							<?php esc_html_e('Requires Custom Archive Sidebar. Place it with shortcode [smttool_filter_button].', 'smt-toolkit'); ?>
						</p>
					</div>

					<label class="smt-switch">
						<input type="checkbox" id="smttool_floating" <?php checked( $floating ); ?>>
						<span class="smt-switch-ui"></span>
					</label>
				</div>
				
				<!-- Ajaxify woo blocks -->
				<div class="smt-toggle-row">
					<div class="smt-toggle-text">
						<p class="smt-toggle-title">
							<?php esc_html_e('Ajaxify and Optimise Filters', 'smt-toolkit'); ?>
						</p>
						<p class="smt-toggle-hint">
							<?php esc_html_e('Requires Woo Product Filters Block, Filters Button and Custom Archive Sidebar. Place the panel with shortcode [smttool_filter_panel]. Full control over product filter: lazy load, interactivity, styling and Ajax.', 'smt-toolkit'); ?>
						</p>
					</div>

					<label class="smt-switch">
						<input type="checkbox" id="smttool_ajaxify_blocks" <?php checked( $ajaxify_blocks ); ?>>
						<span class="smt-switch-ui"></span>
					</label>
				</div>

				<!-- ===========================
				     MY ACCOUNT AJAX TABS
				=========================== -->
				<div class="smt-section-divider">
					<span><?php esc_html_e( 'My Account', 'smt-toolkit' ); ?></span>
				</div>

				<div class="smt-toggle-row">
					<div class="smt-toggle-text">
						<p class="smt-toggle-title">
							<?php esc_html_e( 'Ajaxify My Account Tabs', 'smt-toolkit' ); ?>
						</p>
						<p class="smt-toggle-hint">
							<?php esc_html_e( 'Navigate between My Account tabs (Orders, Addresses, etc.) without full page reload.', 'smt-toolkit' ); ?>
						</p>
					</div>
					<label class="smt-switch">
						<input type="checkbox" id="smttool_ajaxify_my_account" <?php checked( $ajaxify_my_account ); ?>>
						<span class="smt-switch-ui"></span>
					</label>
				</div>

				<!-- ===========================
				     SINGLE PRODUCT AJAX ATC
				=========================== -->
				<div class="smt-section-divider">
					<span><?php esc_html_e( 'Single Product Page', 'smt-toolkit' ); ?></span>
				</div>

				<div class="smt-toggle-row">
					<div class="smt-toggle-text">
						<p class="smt-toggle-title">
							<?php esc_html_e( 'Ajaxify Add to Cart on Single Page', 'smt-toolkit' ); ?>
						</p>
						<p class="smt-toggle-hint">
							<?php esc_html_e( 'Submits the Add to Cart form via AJAX and refreshes the mini-cart without reloading the page. Supports simple and variable products.', 'smt-toolkit' ); ?>
						</p>
					</div>
					<label class="smt-switch">
						<input type="checkbox" id="smttool_ajax_single_cart" <?php checked( $ajax_single_cart ); ?>>
						<span class="smt-switch-ui"></span>
					</label>
				</div>

				<!-- ===========================
				     QUICK VIEW
				=========================== -->
				<div class="smt-section-divider">
					<span><?php esc_html_e( 'Quick View', 'smt-toolkit' ); ?></span>
				</div>

				<div class="smt-toggle-row">
					<div class="smt-toggle-text">
						<p class="smt-toggle-title">
							<?php esc_html_e( 'Enable Quick View', 'smt-toolkit' ); ?>
						</p>
						<p class="smt-toggle-hint">
							<?php esc_html_e( 'Registers the Quick View REST endpoint and modal. The trigger button is NOT added automatically - use the hook below to place it.', 'smt-toolkit' ); ?>
						</p>
					</div>
					<label class="smt-switch">
						<input type="checkbox" id="smttool_quick_view" <?php checked( $quick_view ); ?>>
						<span class="smt-switch-ui"></span>
					</label>
				</div>

				<?php if ( $quick_view ) : ?>

				<!-- Quick View: No CSS option -->
				<div class="smt-toggle-row smt-toggle-row--sub">
					<div class="smt-toggle-text">
						<p class="smt-toggle-title">
							<?php esc_html_e( 'Do not load Quick View styles', 'smt-toolkit' ); ?>
						</p>
						<p class="smt-toggle-hint">
							<?php esc_html_e( 'Disable the built-in Quick View CSS. Use when your theme fully controls the modal styling.', 'smt-toolkit' ); ?>
						</p>
					</div>
					<label class="smt-switch">
						<input type="checkbox" id="smttool_quick_view_no_css" <?php checked( $quick_view_no_css ); ?>>
						<span class="smt-switch-ui"></span>
					</label>
				</div>

				<div class="smt-qv-hook-info">
					<p class="smt-qv-hook-title">
						<?php esc_html_e( 'Hook name:', 'smt-toolkit' ); ?>
						<code>smttool_quick_view_button</code>
					</p>
					<p class="smt-qv-hook-label"><?php esc_html_e( 'Add to functions.php to place the button in shop loops:', 'smt-toolkit' ); ?></p>
					<pre class="smt-qv-hook-example">add_action( 'woocommerce_after_shop_loop_item', function() {
    do_action( 'smttool_quick_view_button', get_the_ID() );
}, 15 );</pre>
					<p class="smt-qv-hook-label"><?php esc_html_e( 'Or use the button markup directly in a custom template:', 'smt-toolkit' ); ?></p>
					<pre class="smt-qv-hook-example">&lt;button class="smt-quick-view-btn" data-product-id="&lt;?= get_the_ID(); ?&gt;" type="button" aria-label="&lt;?php esc_attr_e( 'Quick View', 'smt-toolkit' ); ?&gt;"&gt;
    &lt;span class="smt-quick-view-icon" aria-hidden="true"&gt;&lt;/span&gt;
    &lt;span class="smt-quick-view-text"&gt;&lt;?php esc_html_e( 'Quick View', 'smt-toolkit' ); ?&gt;&lt;/span&gt;
&lt;/button&gt;</pre>
				</div>
				<?php endif; ?>

				<!-- Save -->
				<div class="smt-actions">
					<button class="button button-primary" id="smttool_ajax_save">
						<?php esc_html_e('Save Settings', 'smt-toolkit'); ?>
					</button>
					<span id="smttool_ajax_saved" style="display:none;">
						<?php esc_html_e('Saved', 'smt-toolkit'); ?>
					</span>
				</div>

			</div>
		</div>

		<?php
	}
}
