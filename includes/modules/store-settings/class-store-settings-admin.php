<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Store_Settings_Admin {

    public static function render_page() {

        // Read options (raw, without processing)
        $options = SMTTOOL_Data_Provider::get_store_settings();

        // Safe defaults for UI
        $options = is_array($options) ? $options : [];

		$render_switch = static function ( string $name, bool $checked, string $label ): void {
			?>
			<label class="smt-inline-switch-row">
				<span class="smt-toggle-title"><?php echo esc_html( $label ); ?></span>
				<span class="smt-switch">
					<input
						type="checkbox"
						name="<?php echo esc_attr( $name ); ?>"
						value="1"
						<?php checked( $checked ); ?>
					>
					<span class="smt-switch-ui"></span>
				</span>
			</label>
			<?php
		};
		
		?>
        <!-- HEADER CARD -->
        <div class="smt-card smt-module-header">
            <p class="smt-card-desc">
                <?php esc_html_e(
                    'Centralized configuration for store behavior, performance, UI tweaks, badges and checkout fields. Replaces scattered code from functions.php.',
                    'smt-toolkit'
                ); ?>
            </p>
        </div>

        <!-- LAYOUT -->
        <div class="smt-settings-layout">

            <!-- LEFT NAV -->
            <div class="smt-settings-nav smt-card">
                <ul>
                    <li><a href="#" data-tab="assets"><?php esc_html_e('Assets (Dequeue)', 'smt-toolkit'); ?></a></li>
                    <li><a href="#" data-tab="inline"><?php esc_html_e('Inline CSS / JS', 'smt-toolkit'); ?></a></li>
                    <li><a href="#" data-tab="cleanup"><?php esc_html_e('Cleanup', 'smt-toolkit'); ?></a></li>
					<li><a href="#" data-tab="analytics"><?php esc_html_e('Late Load Analytics', 'smt-toolkit'); ?></a></li>
                    <li><a href="#" data-tab="badges"><?php esc_html_e('Badges', 'smt-toolkit'); ?></a></li>
                    <li><a href="#" data-tab="shop"><?php esc_html_e('Shop', 'smt-toolkit'); ?></a></li>
                    <li><a href="#" data-tab="customization"><?php esc_html_e('Customization', 'smt-toolkit'); ?></a></li>
                    <li><a href="#" data-tab="checkout"><?php esc_html_e('Checkout Fields', 'smt-toolkit'); ?></a></li>
                    <li><a href="#" data-tab="custom_fields"><?php esc_html_e('Custom Fields', 'smt-toolkit'); ?></a></li>
                </ul>
				<div class="smt-settings-actions">
					<button
						type="submit"
						class="button button-primary smt-save-btn"
						id="smt-store-settings-save-btn"
					>
						<?php esc_html_e('Save settings', 'smt-toolkit'); ?>
					</button>

				</div>
            </div>

            <!-- CONTENT -->
            <div class="smt-settings-content">

                <div class="smt-card smt-settings-tab" data-tab="customization">
                    <?php SMTTOOL_Store_Settings_Customization::render_admin($options['customization'] ?? [], $render_switch); ?>
                </div>

                <!-- TAB: ASSETS -->
                <div class="smt-card smt-settings-tab" data-tab="assets">
                    <div class="smt-card-title">
                        <h3><?php esc_html_e('Dequeue Styles & Scripts', 'smt-toolkit'); ?></h3>
                    </div>

                    <p class="description">
                        <?php esc_html_e(
                            'Disable unused frontend styles and scripts to improve performance. Scanner and logic are handled by the Store Settings module.',
                            'smt-toolkit'
                        );
						esc_html_e(
							'Scanner detects globally loaded assets. Page-specific assets (cart, checkout) may not appear. Use manual input for those.',
							'smt-toolkit'
						); ?>
                    </p>
					
					<button	type="button" class="button" id="smt-assets-scan-btn">
						<?php esc_html_e('Scan for assets', 'smt-toolkit'); ?>
					</button>

                    <div class="smt-assets-grid">
						<div>
							<h4><?php esc_html_e('Styles', 'smt-toolkit'); ?></h4>
							<div id="smt-assets-styles-list" data-target="smttool_store_settings[dequeue][styles_manual]"></div>

							<textarea
								name="smttool_store_settings[dequeue][styles_manual]"
								placeholder="manual-style-handle"
								rows="4"
								style="width:100%; font-family:monospace;"
							><?php echo esc_textarea($options['dequeue']['styles_manual'] ?? ''); ?></textarea>
							<p class="description">
								<?php esc_html_e(
									'One handle per line. Used if the scanner cannot detect an asset.',
									'smt-toolkit'
								); ?>
							</p>
						</div>

						<div>
							<h4><?php esc_html_e('Scripts', 'smt-toolkit'); ?></h4>
							<div id="smt-assets-scripts-list" data-target="smttool_store_settings[dequeue][scripts_manual]"></div>

							<textarea
								name="smttool_store_settings[dequeue][scripts_manual]"
								placeholder="manual-script-handle"
								rows="4"
								style="width:100%; font-family:monospace;"
							><?php echo esc_textarea($options['dequeue']['scripts_manual'] ?? ''); ?></textarea>
							<p class="description">
								<?php esc_html_e(
									'One handle per line. Used if the scanner cannot detect an asset.',
									'smt-toolkit'
								); ?>
							</p>
						</div>
					</div>
					<hr>

					<h4><?php esc_html_e('Late loaded assets (advanced)', 'smt-toolkit'); ?></h4>

					<p class="description">
						<?php esc_html_e(
							'Assets added too late (via get_footer or similar hooks). Use only if normal dequeue does not work.',
							'smt-toolkit'
						); ?>
					</p>

					<div class="smt-assets-grid">

						<div>
							<h5><?php esc_html_e('Late styles', 'smt-toolkit'); ?></h5>
							<textarea
								name="smttool_store_settings[dequeue][late_styles]"
								rows="4"
								placeholder="one-handle-per-line"
								style="width:100%; font-family:monospace;"
							><?php echo esc_textarea($options['dequeue']['late_styles'] ?? ''); ?></textarea>
						</div>

						<div>
							<h5><?php esc_html_e('Late scripts', 'smt-toolkit'); ?></h5>
							<textarea
								name="smttool_store_settings[dequeue][late_scripts]"
								rows="4"
								placeholder="one-handle-per-line"
								style="width:100%; font-family:monospace;"
							><?php echo esc_textarea($options['dequeue']['late_scripts'] ?? ''); ?></textarea>
						</div>

					</div>
                </div>

                <!-- TAB: INLINE -->
				<div class="smt-card smt-settings-tab" data-tab="inline">
					<div class="smt-card-title">
						<h3><?php esc_html_e('Inline CSS / JS', 'smt-toolkit'); ?></h3>
					</div>

					<p class="description">
						<?php esc_html_e(
							'Temporary or page-specific inline styles and scripts. Useful for quick fixes or experiments without editing theme files.',
							'smt-toolkit'
						); ?>
					</p>

					<?php $contexts = [
								'global'    => __('Entire site', 'smt-toolkit'),
								'frontpage' => __('Front page', 'smt-toolkit'),
								'archive'   => __('Shop / Archives', 'smt-toolkit'),
								'single'    => __('Single product', 'smt-toolkit'),
								'cart'      => __('Cart', 'smt-toolkit'),
								'checkout'  => __('Checkout', 'smt-toolkit'),
								'thankyou'  => __('Thank you page', 'smt-toolkit'),
							];
					
						$last = array_key_last($contexts);
						foreach ($contexts as $key => $label): 
						$ctx = $options['inline'][$key] ?? [];
					?>

						<div class="smt-inline-block">
							<h4><?php echo esc_html($label); ?></h4>

							<p>
								<label><?php esc_html_e('Inline CSS', 'smt-toolkit'); ?></label>
								<textarea
									name="smttool_store_settings[inline][<?php echo esc_attr($key); ?>][css]"
									rows="6"
									style="width:100%; font-family:monospace;"
								><?php echo esc_textarea($ctx['css'] ?? ''); ?></textarea>
							</p>

							<p>
								<label><?php esc_html_e('Inline JavaScript', 'smt-toolkit'); ?></label>
								<textarea
									name="smttool_store_settings[inline][<?php echo esc_attr($key); ?>][js]"
									rows="6"
									style="width:100%; font-family:monospace;"
								><?php echo esc_textarea($ctx['js'] ?? ''); ?></textarea>
							</p>

							<p>
								<label>
									<input
										type="checkbox"
										name="smttool_store_settings[inline][<?php echo esc_attr($key); ?>][js_in_footer]"
										value="1"
										<?php checked(!empty($ctx['js_in_footer'])); ?>
									>
									<?php esc_html_e('Print JavaScript in footer', 'smt-toolkit'); ?>
								</label>
							</p>

							<?php if ($key !== $last) echo '<hr>'; ?>
						</div>

					<?php endforeach; ?>
				</div>

                <!-- TAB: CLEANUP -->
				<div class="smt-card smt-settings-tab" data-tab="cleanup">
					<div class="smt-card-title">
						<h3><?php esc_html_e('Cleanup & Performance', 'smt-toolkit'); ?></h3>
					</div>

					<p class="description">
						<?php esc_html_e(
							'Disable unnecessary WordPress and WooCommerce features to improve performance and reduce attack surface. Nothing is changed unless explicitly enabled.',
							'smt-toolkit'
						); ?>
					</p>

					<?php
					$cleanup = $options['cleanup'] ?? [];

					$groups = [

						'wordpress' => [
							'title' => __('WordPress', 'smt-toolkit'),
							'items' => [
								'wp_generator'      => __('Remove WordPress version meta', 'smt-toolkit'),
								'feed_links'        => __('Remove RSS feed links', 'smt-toolkit'),
								'feed_links_extra'  => __('Remove extra RSS links', 'smt-toolkit'),
								'wlwmanifest_link'  => __('Remove Windows Live Writer link', 'smt-toolkit'),
								'disable_emojis'    => __('Disable emojis (JS & CSS)', 'smt-toolkit'),
								'disable_oembed'    => __('Disable oEmbed discovery & host JS', 'smt-toolkit'),
								'disable_rest_link' => __('Remove REST API link from head', 'smt-toolkit'),
								'disable_shortlink' => __('Remove shortlink', 'smt-toolkit'),
								'disable_rsd'       => __('Remove RSD link (XML-RPC)', 'smt-toolkit'),
							],
						],

						'woocommerce' => [
							'title' => __('WooCommerce', 'smt-toolkit'),
							'items' => [
								'woo_version' => __('Remove WooCommerce version meta', 'smt-toolkit'),
								'woocommerce_brands' => __('Disable WooCommerce Brands feature', 'smt-toolkit'),
								'disable_wc_cart_fragments' => __('Disable cart fragments (advanced)', 'smt-toolkit'),
								'disable_wc_styles' => __('Disable WooCommerce styles', 'smt-toolkit'),
								'disable_wc_blocks' => __('Disable WooCommerce block assets (advanced)', 'smt-toolkit'),
							],
						],
					];
					?>

					<?php foreach ($groups as $group): ?>
						<div class="smt-cleanup-group">
							<h4><?php echo esc_html($group['title']); ?></h4>

							<?php foreach ($group['items'] as $key => $label): ?>
								<p>
									<label>
										<input
											type="checkbox"
											name="smttool_store_settings[cleanup][<?php echo esc_attr($key); ?>]"
											value="1"
											<?php checked(!empty($cleanup[$key])); ?>
										>
										<?php echo esc_html($label); ?>
									</label>
								</p>
							<?php endforeach; ?>
						</div>
					<?php endforeach; ?>
				</div>
				
				<!-- TAB: LATE LOAD ANALYTICS -->
				<div class="smt-card smt-settings-tab" data-tab="analytics">
					<div class="smt-card-title">
						<h3><?php esc_html_e('Late Load Analytics', 'smt-toolkit'); ?></h3>
					</div>

					<p class="description">
						<?php esc_html_e(
							'Delay loading of analytics scripts until user interaction or a short delay. Applied only for non-logged-in visitors to improve initial render performance and reduce third-party load on first paint.',
							'smt-toolkit'
						); ?>
					</p>

					<hr>

					<h4><?php esc_html_e('Google', 'smt-toolkit'); ?></h4>

					<p>
						<?php $render_switch(
							'smttool_store_settings[analytics][google_enabled]',
							! empty( $options['analytics']['google_enabled'] ),
							__( 'Enable late load for Google Analytics / Google Ads', 'smt-toolkit' )
						); ?>
					</p>

					<p>
						<label for="smt-analytics-google-id"><?php esc_html_e('Google Measurement ID', 'smt-toolkit'); ?></label><br>
						<input
							id="smt-analytics-google-id"
							type="text"
							name="smttool_store_settings[analytics][google_measurement_id]"
							value="<?php echo esc_attr($options['analytics']['google_measurement_id'] ?? ''); ?>"
							class="regular-text"
							placeholder="G-XXXXXXXXXX"
						>
					</p>

					<p>
						<label for="smt-analytics-google-ads-id"><?php esc_html_e('Google Ads ID', 'smt-toolkit'); ?></label><br>
						<input
							id="smt-analytics-google-ads-id"
							type="text"
							name="smttool_store_settings[analytics][google_ads_id]"
							value="<?php echo esc_attr($options['analytics']['google_ads_id'] ?? ''); ?>"
							class="regular-text"
							placeholder="AW-XXXXXXXXX"
						>
					</p>

					<p class="description">
						<?php esc_html_e(
							'If Google for WooCommerce tracking is disabled by SMT filters, SMT can later initialize Google scripts using these IDs.',
							'smt-toolkit'
						); ?>
					</p>

					<hr>

					<h4><?php esc_html_e('Meta / Facebook', 'smt-toolkit'); ?></h4>

					<p>
						<?php $render_switch(
							'smttool_store_settings[analytics][facebook_enabled]',
							! empty( $options['analytics']['facebook_enabled'] ),
							__( 'Enable late load for Meta Pixel', 'smt-toolkit' )
						); ?>
					</p>

					<p>
						<label for="smt-analytics-facebook-pixel"><?php esc_html_e('Meta Pixel ID', 'smt-toolkit'); ?></label><br>
						<input
							id="smt-analytics-facebook-pixel"
							type="text"
							name="smttool_store_settings[analytics][facebook_pixel_id]"
							value="<?php echo esc_attr($options['analytics']['facebook_pixel_id'] ?? ''); ?>"
							class="regular-text"
							placeholder="123456789012345"
						>
					</p>

					<h4><?php esc_html_e('Facebook background tasks', 'smt-toolkit'); ?></h4>

					<p class="description">
						<?php esc_html_e(
							'Disable selected Facebook for WooCommerce heartbeat tasks. Existing WP-Cron and pending Action Scheduler entries for the selected intervals are removed automatically.',
							'smt-toolkit'
						); ?>
					</p>

					<?php
					$disabled_facebook_heartbeats = (array) ( $options['analytics']['facebook_disabled_heartbeats'] ?? [ '5_minute', 'hourly' ] );
					$facebook_heartbeat_options   = [
						'5_minute' => __( 'Every 5 minutes: process diagnostic log batches', 'smt-toolkit' ),
						'hourly'   => __( 'Hourly: maintain product feeds, business configuration and plugin configuration', 'smt-toolkit' ),
						'daily'    => __( 'Daily: sync product categories and refresh installation, version and feed information', 'smt-toolkit' ),
					];
					foreach ( $facebook_heartbeat_options as $heartbeat => $label ) :
						?>
						<p>
							<label>
								<input
									type="checkbox"
									name="smttool_store_settings[analytics][facebook_disabled_heartbeats][]"
									value="<?php echo esc_attr( $heartbeat ); ?>"
									<?php checked( in_array( $heartbeat, $disabled_facebook_heartbeats, true ) ); ?>
								>
								<?php echo esc_html( $label ); ?>
							</label>
						</p>
					<?php endforeach; ?>

					<p class="description">
						<?php esc_html_e(
							'For a rarely changing catalog, disabling the 5-minute and hourly tasks while keeping the daily task is the balanced option. Daily tasks do not replace hourly feed maintenance.',
							'smt-toolkit'
						); ?>
					</p>

					<hr>

					<h4><?php esc_html_e('Trigger', 'smt-toolkit'); ?></h4>

					<p>
						<label for="smt-analytics-trigger"><?php esc_html_e('Trigger mode', 'smt-toolkit'); ?></label><br>
						<select id="smt-analytics-trigger" name="smttool_store_settings[analytics][trigger]">
							<option value="interaction" <?php selected(($options['analytics']['trigger'] ?? 'interaction'), 'interaction'); ?>>
								<?php esc_html_e('First interaction', 'smt-toolkit'); ?>
							</option>
							<option value="delay" <?php selected(($options['analytics']['trigger'] ?? ''), 'delay'); ?>>
								<?php esc_html_e('Delay only', 'smt-toolkit'); ?>
							</option>
						</select>
					</p>

					<p>
						<label for="smt-analytics-delay"><?php esc_html_e('Delay (ms)', 'smt-toolkit'); ?></label><br>
						<input
							id="smt-analytics-delay"
							type="number"
							min="0"
							step="100"
							name="smttool_store_settings[analytics][delay]"
							value="<?php echo esc_attr($options['analytics']['delay'] ?? '3000'); ?>"
							class="small-text"
						>
					</p>

					<hr>

					<h4><?php esc_html_e('Safety', 'smt-toolkit'); ?></h4>

					<p>
						<label>
							<input
								type="checkbox"
								name="smttool_store_settings[analytics][exclude_pages]"
								value="1"
								<?php checked(!empty($options['analytics']['exclude_pages'])); ?>
							>
							<?php esc_html_e('Exclude Account, Cart, Checkout, Thank you pages', 'smt-toolkit'); ?>
						</label>
					</p>
					
				</div>

                <!-- TAB: BADGES -->
				<div class="smt-card smt-settings-tab" data-tab="badges">

					<div class="smt-card-title">
						<h3><?php esc_html_e('Product Badges', 'smt-toolkit'); ?></h3>
					</div>

					<p class="description">
						<?php esc_html_e(
							'Enable product badges. You may use simple text/emoji or SVG background (configured in Centralized SVG Registry).',
							'smt-toolkit'
						); ?>
					</p>
					<p class="description">
						<?php esc_html_e( 'Theme hook:', 'smt-toolkit' ); ?>
						<code>smttool_product_badges_render</code>
					</p>

					<?php $badges = $options['badges'] ?? []; ?>

					<?php
					$render_badge_row = function($key, $label, $badges) use ( $render_switch ) {

						$data = $badges[$key] ?? [];
						?>
						<hr>

						<div class="smt-badge-block">

							<h4><?php echo esc_html($label); ?></h4>

							<div class="smt-badge-toggle">
								<?php $render_switch(
									"smttool_store_settings[badges][{$key}][enabled]",
									! empty( $data['enabled'] ),
									__( 'Enable', 'smt-toolkit' )
								); ?>
							</div>

							<div class="smt-badge-settings-row">

								<input
									type="text"
									name="smttool_store_settings[badges][<?php echo esc_attr($key); ?>][badge]"
									value="<?php echo esc_attr($data['badge'] ?? ''); ?>"
									placeholder="Sale / New / 🔥"
									class="regular-text smt-badge-input"
								>

								<label>
									<input
										type="checkbox"
										name="smttool_store_settings[badges][<?php echo esc_attr($key); ?>][use_svg]"
										value="1"
										<?php checked(!empty($data['use_svg'])); ?>
									>
									<?php esc_html_e('Use SVG background', 'smt-toolkit'); ?>
								</label>

							</div>

						</div>
						<?php
					};
					?>

					<?php $render_badge_row('onsale', __('Sale products', 'smt-toolkit'), $badges); ?>
					<?php $render_badge_row('new', __('New products', 'smt-toolkit'), $badges); ?>

					<?php if (!empty($badges['new'])): ?>
					<div class="smt-badge-extra">
						<label><?php esc_html_e('Number of days for “New” badge', 'smt-toolkit'); ?></label><br>
						<input
							type="number"
							min="1"
							name="smttool_store_settings[badges][new][days]"
							value="<?php echo esc_attr($badges['new']['days'] ?? ''); ?>"
						>
					</div>

					<?php endif; ?>

					<?php $render_badge_row('sold_out',    __('Sold out', 'smt-toolkit'), $badges); ?>
					<?php $render_badge_row('featured',    __('Featured', 'smt-toolkit'), $badges); ?>

					<?php $render_badge_row('best_seller', __('Best sellers', 'smt-toolkit'), $badges); ?>

					<?php if (!empty($badges['best_seller'])): ?>
					<div class="smt-badge-extra">
						<label><?php esc_html_e('Top products by sales', 'smt-toolkit'); ?></label><br>
						<input
							type="number"
							min="1"
							name="smttool_store_settings[badges][best_seller][limit]"
							value="<?php echo esc_attr($badges['best_seller']['limit'] ?? ''); ?>"
						>
					</div>
					<?php endif; ?>

					<?php
					// ATTRIBUTE BADGE
					$attr_badge     = $badges['attribute'] ?? [];
					$wc_attr_taxons = function_exists('wc_get_attribute_taxonomies') ? wc_get_attribute_taxonomies() : [];
					$saved_attr_tax = $attr_badge['attribute_name'] ?? '';
					$saved_attr_val = $attr_badge['attribute_value'] ?? '';
					?>

					<hr>

					<div class="smt-badge-block">
						<h4><?php esc_html_e('Attribute', 'smt-toolkit'); ?></h4>
						<p class="description"><?php esc_html_e('Show a badge when a product has a specific attribute value.', 'smt-toolkit'); ?></p>

						<div class="smt-badge-toggle">
							<?php $render_switch(
								'smttool_store_settings[badges][attribute][enabled]',
								! empty( $attr_badge['enabled'] ),
								__( 'Enable', 'smt-toolkit' )
							); ?>
						</div>

						<div class="smt-badge-settings-row">
							<input
								type="text"
								name="smttool_store_settings[badges][attribute][badge]"
								value="<?php echo esc_attr($attr_badge['badge'] ?? ''); ?>"
								placeholder="Eco / Organic / 🌱"
								class="regular-text smt-badge-input"
							>
							<label>
								<input
									type="checkbox"
									name="smttool_store_settings[badges][attribute][use_svg]"
									value="1"
									<?php checked(!empty($attr_badge['use_svg'])); ?>
								>
								<?php esc_html_e('Use SVG background', 'smt-toolkit'); ?>
							</label>
						</div>

						<div class="smt-badge-extra">
							<label><?php esc_html_e('Attribute', 'smt-toolkit'); ?></label><br>
							<select
								name="smttool_store_settings[badges][attribute][attribute_name]"
								id="smt-attr-badge-taxonomy"
								class="smt-attr-select"
							>
								<option value=""><?php esc_html_e('- Select attribute -', 'smt-toolkit'); ?></option>
								<?php foreach ($wc_attr_taxons as $wc_at):
									$tax_slug = 'pa_' . $wc_at->attribute_name;
								?>
									<option value="<?php echo esc_attr($tax_slug); ?>" <?php selected($saved_attr_tax, $tax_slug); ?>>
										<?php echo esc_html($wc_at->attribute_label); ?>
									</option>
								<?php endforeach; ?>
							</select>

							<br><br>

							<label><?php esc_html_e('Attribute Value', 'smt-toolkit'); ?></label><br>
							<select
								name="smttool_store_settings[badges][attribute][attribute_value]"
								id="smt-attr-badge-value"
								class="smt-attr-value-select"
							>
								<option value=""><?php esc_html_e('- Select value -', 'smt-toolkit'); ?></option>
								<?php if ($saved_attr_tax):
									$attr_terms = get_terms(['taxonomy' => $saved_attr_tax, 'hide_empty' => false]);
									if (!is_wp_error($attr_terms)):
										foreach ($attr_terms as $aterm): ?>
											<option value="<?php echo esc_attr($aterm->slug); ?>" <?php selected($saved_attr_val, $aterm->slug); ?>>
												<?php echo esc_html($aterm->name); ?>
											</option>
										<?php endforeach;
									endif;
								endif; ?>
							</select>
						</div>
					</div>

				</div>

				<!-- TAB: SHOP -->
				<div class="smt-card smt-settings-tab" data-tab="shop">
					<div class="smt-card-title">
						<h3><?php esc_html_e('Shop Settings', 'smt-toolkit'); ?></h3>
					</div>

					<?php
					$shop       = $options['shop'] ?? [];
					$sorting    = $shop['custom_sorting'] ?? [];
					$shop_popup = $shop['popup'] ?? [];
					$wc_attr_taxons_shop = function_exists('wc_get_attribute_taxonomies') ? wc_get_attribute_taxonomies() : [];
					?>

					<!-- NO CSS -->
					<div class="smt-shop-block">
						<h4><?php esc_html_e('Module Styles', 'smt-toolkit'); ?></h4>
						<p class="description"><?php esc_html_e('When enabled, the plugin does not load its own frontend stylesheet. Use this if your theme provides all necessary styles for badges, popup, and attribute display.', 'smt-toolkit'); ?></p>
						<p>
							<?php $render_switch(
								'smttool_store_settings[shop][no_css]',
								! empty( $shop['no_css'] ),
								__( 'Disable plugin frontend styles (theme controls the appearance)', 'smt-toolkit' )
							); ?>
						</p>
					</div>

					<hr>

					<!-- CUSTOM SORTING -->
					<div class="smt-shop-block">
						<h4><?php esc_html_e('Custom Sorting', 'smt-toolkit'); ?></h4>
						<p class="description"><?php esc_html_e('Add extra sort options to the WooCommerce catalog orderby dropdown.', 'smt-toolkit'); ?></p>

						<p><label>
							<input type="checkbox"
								name="smttool_store_settings[shop][custom_sorting][]"
								value="discount"
								<?php checked(in_array('discount', $sorting, true)); ?>>
							<?php esc_html_e('Sort by Discount (biggest % off first)', 'smt-toolkit'); ?>
						</label></p>

						<p><label>
							<input type="checkbox"
								name="smttool_store_settings[shop][custom_sorting][]"
								value="name_az"
								<?php checked(in_array('name_az', $sorting, true)); ?>>
							<?php esc_html_e('Sort by Name: A -> Z', 'smt-toolkit'); ?>
						</label></p>

						<p><label>
							<input type="checkbox"
								name="smttool_store_settings[shop][custom_sorting][]"
								value="best_selling"
								<?php checked(in_array('best_selling', $sorting, true)); ?>>
							<?php esc_html_e('Sort by Best Selling', 'smt-toolkit'); ?>
						</label></p>
					</div>

					<hr>

					<!-- SHOW QUICK VIEW ON SELECT OPTIONS -->
					<div class="smt-shop-block">
						<h4><?php esc_html_e('Show Quick View on Select Options', 'smt-toolkit'); ?></h4>
						<p class="description"><?php esc_html_e('Opens the Quick View modal when clicking "Select options" on variable products in archive pages and widgets. Requires the Ajax Engine module with Quick View enabled.', 'smt-toolkit'); ?></p>
						<p>
							<?php $render_switch(
								'smttool_store_settings[shop][show_variations]',
								! empty( $shop['show_variations'] ),
								__( 'Enable', 'smt-toolkit' )
							); ?>
						</p>
					</div>

					<hr>

					<!-- DISPLAY ATTRIBUTE ON ARCHIVE -->
					<div class="smt-shop-block">
						<h4><?php esc_html_e('Display Attribute on Archive Pages', 'smt-toolkit'); ?></h4>
						<p class="description"><?php esc_html_e('Prepares selected attribute values for theme placement.', 'smt-toolkit'); ?></p>
						<p class="description">
							<?php esc_html_e( 'Theme hook:', 'smt-toolkit' ); ?>
							<code>smttool_product_display_attribute</code>
						</p>
						<p>
							<?php $render_switch(
								'smttool_store_settings[shop][display_attribute_enabled]',
								! empty( $shop['display_attribute_enabled'] ),
								__( 'Enable', 'smt-toolkit' )
							); ?>
						</p>
						<p>
							<select name="smttool_store_settings[shop][display_attribute]" class="smt-attr-select">
								<option value=""><?php esc_html_e('- Select attribute -', 'smt-toolkit'); ?></option>
								<?php foreach ($wc_attr_taxons_shop as $wc_at_s):
									$tax_s = 'pa_' . $wc_at_s->attribute_name;
								?>
									<option value="<?php echo esc_attr($tax_s); ?>" <?php selected(($shop['display_attribute'] ?? ''), $tax_s); ?>>
										<?php echo esc_html($wc_at_s->attribute_label); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</p>
					</div>

					<hr>

					<!-- POP-UP -->
					<div class="smt-shop-block">
						<h4><?php esc_html_e('Add Pop-Up on Page', 'smt-toolkit'); ?></h4>
						<p class="description"><?php esc_html_e('Display a promotional popup on selected page contexts. Shown once per session (hidden for 7 days after dismissal).', 'smt-toolkit'); ?></p>

						<p>
							<?php $render_switch(
								'smttool_store_settings[shop][popup][enabled]',
								! empty( $shop_popup['enabled'] ),
								__( 'Enable popup', 'smt-toolkit' )
							); ?>
						</p>

						<div class="smt-popup-config">
							<p><strong><?php esc_html_e('Show on pages:', 'smt-toolkit'); ?></strong></p>
							<div class="smt-popup-pages">
								<?php $popup_page_opts = [
									'home'      => __('Home page', 'smt-toolkit'),
									'archive'   => __('Archive / Shop', 'smt-toolkit'),
									'cart'      => __('Cart', 'smt-toolkit'),
									'checkout'  => __('Checkout', 'smt-toolkit'),
									'thank_you' => __('Thank You page', 'smt-toolkit'),
								]; ?>
								<?php foreach ($popup_page_opts as $pkey => $plabel): ?>
									<label>
										<input type="checkbox"
											name="smttool_store_settings[shop][popup][pages][]"
											value="<?php echo esc_attr($pkey); ?>"
											<?php checked(in_array($pkey, $shop_popup['pages'] ?? [], true)); ?>>
										<?php echo esc_html($plabel); ?>
									</label>
								<?php endforeach; ?>
							</div>

							<p>
								<label><?php esc_html_e('Delay before showing (seconds)', 'smt-toolkit'); ?></label><br>
								<input type="number" min="0" step="1"
									name="smttool_store_settings[shop][popup][delay]"
									value="<?php echo esc_attr($shop_popup['delay'] ?? '3'); ?>"
									class="small-text">
							</p>

							<p>
								<label><?php esc_html_e('Content (text or HTML)', 'smt-toolkit'); ?></label><br>
								<textarea
									name="smttool_store_settings[shop][popup][content]"
									rows="6"
									class="large-text"
								><?php echo esc_textarea($shop_popup['content'] ?? ''); ?></textarea>
							</p>

							<div class="smt-popup-buttons-grid">
								<div>
									<p><strong><?php esc_html_e('Button 1 (action)', 'smt-toolkit'); ?></strong></p>
									<p>
										<label><?php esc_html_e('Text', 'smt-toolkit'); ?></label><br>
										<input type="text"
											name="smttool_store_settings[shop][popup][btn1_text]"
											value="<?php echo esc_attr($shop_popup['btn1_text'] ?? ''); ?>"
											placeholder="<?php esc_attr_e('e.g. Add Review', 'smt-toolkit'); ?>"
											class="regular-text">
									</p>
									<p>
										<label><?php esc_html_e('URL', 'smt-toolkit'); ?></label><br>
										<input type="url"
											name="smttool_store_settings[shop][popup][btn1_url]"
											value="<?php echo esc_attr($shop_popup['btn1_url'] ?? ''); ?>"
											placeholder="https://..."
											class="regular-text">
									</p>
								</div>
								<div>
									<p><strong><?php esc_html_e('Button 2 (dismiss)', 'smt-toolkit'); ?></strong></p>
									<p>
										<label><?php esc_html_e('Text', 'smt-toolkit'); ?></label><br>
										<input type="text"
											name="smttool_store_settings[shop][popup][btn2_text]"
											value="<?php echo esc_attr($shop_popup['btn2_text'] ?? ''); ?>"
											placeholder="<?php esc_attr_e('e.g. No thanks, maybe next time', 'smt-toolkit'); ?>"
											class="regular-text">
									</p>
								</div>
							</div>
						</div>
					</div>
					<hr>
					<div class="smt-shop-block">
						<h4><?php esc_html_e( 'Out of stock products', 'smt-toolkit' ); ?></h4>
						<p><?php $render_switch(
							'smttool_store_settings[shop][out_of_stock_noindex]',
							! empty( $shop['out_of_stock_noindex'] ),
							__( 'Add noindex to product pages', 'smt-toolkit' )
						); ?></p>
						<p><?php $render_switch(
							'smttool_store_settings[shop][out_of_stock_sitemap]',
							! empty( $shop['out_of_stock_sitemap'] ),
							__( 'Remove from the XML sitemap', 'smt-toolkit' )
						); ?></p>
					</div>
				</div>

                <!-- TAB: CHECKOUT -->
                <div class="smt-card smt-settings-tab" data-tab="checkout">
                    <div class="smt-card-title">
                        <h3><?php esc_html_e('Checkout Fields', 'smt-toolkit'); ?></h3>
                    </div>

					<?php if (function_exists('WC')):
						// --- Checkout helpers (work for Classic + JS layer also catches Blocks) ---
						$helpers     = $options['checkout_helpers'] ?? [];
						$phone_mask  = !empty($helpers['phone_mask_enabled']);
						$np_enabled  = !empty($helpers['np_enabled']);
						$hide_zero_flat_rate_email_cost = !empty($helpers['hide_zero_flat_rate_email_cost']);
						$np_key      = (string) ($helpers['np_api_key'] ?? '');
						$np_target   = (string) ($helpers['np_target_field'] ?? 'billing_address_2');
						$np_city     = (string) ($helpers['np_city_field'] ?? 'billing_city');

						// Known WC checkout fields for the dropdowns.
						$field_choices = [
							'billing_address_1' => 'billing_address_1',
							'billing_address_2' => 'billing_address_2',
							'billing_city'      => 'billing_city',
							'billing_postcode'  => 'billing_postcode',
							'billing_state'     => 'billing_state',
							'shipping_address_1'=> 'shipping_address_1',
							'shipping_address_2'=> 'shipping_address_2',
							'shipping_city'     => 'shipping_city',
							'shipping_postcode' => 'shipping_postcode',
							'order_comments'    => 'order_comments',
						];
						?>
						<div class="smt-card smt-checkout-helpers">
							<h4><?php esc_html_e('Checkout helpers', 'smt-toolkit'); ?></h4>

							<!-- Phone mask toggle -->
							<p>
								<label>
									<input
										type="checkbox"
										name="smttool_store_settings[checkout_helpers][phone_mask_enabled]"
										value="1"
										<?php checked($phone_mask); ?>
									>
									<strong><?php esc_html_e('Enable phone-number mask on checkout', 'smt-toolkit'); ?></strong>
								</label>
							</p>
							<p class="description">
								<?php esc_html_e('Formats any <input type="tel"> on checkout to "+38 050 123 45 67". "00" prefix is replaced with "+", short 10-digit "0XX..." is prefixed with "+38". Invalid length (≠ 13) is highlighted but allowed (foreign numbers).', 'smt-toolkit'); ?>
							</p>

							<hr style="margin: 18px 0;">

							<!-- Nova Poshta -->
							<p>
								<label>
									<input
										type="checkbox"
										name="smttool_store_settings[checkout_helpers][np_enabled]"
										value="1"
										<?php checked($np_enabled); ?>
									>
									<strong><?php esc_html_e('Enable Nova Poshta warehouse picker', 'smt-toolkit'); ?></strong>
								</label>
							</p>
							<p class="description">
								<?php esc_html_e('Adds a city-aware dropdown of Nova Poshta branches and parcel lockers. Bound to any checkout field — does not enforce a specific shipping method.', 'smt-toolkit'); ?>
							</p>

							<table class="form-table" style="max-width: 720px;">
								<tr>
									<th><label for="smt-np-api-key"><?php esc_html_e('API key', 'smt-toolkit'); ?></label></th>
									<td>
										<input
											type="password"
											id="smt-np-api-key"
											name="smttool_store_settings[checkout_helpers][np_api_key]"
											value="<?php echo esc_attr($np_key); ?>"
											autocomplete="new-password"
											class="regular-text"
											placeholder="<?php esc_attr_e('xxxxxxxxxxxxxxxxxxxxxxxxxxxxxx', 'smt-toolkit'); ?>"
										>
										<p class="description">
											<?php
											echo wp_kses(
												__('Get a free key in your Nova Poshta personal cabinet → Settings → API keys. <a href="https://developers.novaposhta.ua/" target="_blank" rel="noopener">developers.novaposhta.ua</a>', 'smt-toolkit'),
												[ 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ] ]
											);
											?>
										</p>
									</td>
								</tr>
								<tr>
									<th><label for="smt-np-target-field"><?php esc_html_e('Bind warehouse picker to field', 'smt-toolkit'); ?></label></th>
									<td>
										<select id="smt-np-target-field" name="smttool_store_settings[checkout_helpers][np_target_field]">
											<?php foreach ($field_choices as $value => $label): ?>
												<option value="<?php echo esc_attr($value); ?>" <?php selected($np_target, $value); ?>>
													<?php echo esc_html($label); ?>
												</option>
											<?php endforeach; ?>
										</select>
										<p class="description"><?php esc_html_e('Default: billing_address_2. The selected warehouse text is written into this field; a hidden warehouse_ref is saved with the order.', 'smt-toolkit'); ?></p>
									</td>
								</tr>
								<tr>
									<th><label for="smt-np-city-field"><?php esc_html_e('City source field', 'smt-toolkit'); ?></label></th>
									<td>
										<select id="smt-np-city-field" name="smttool_store_settings[checkout_helpers][np_city_field]">
											<?php foreach ($field_choices as $value => $label): ?>
												<option value="<?php echo esc_attr($value); ?>" <?php selected($np_city, $value); ?>>
													<?php echo esc_html($label); ?>
												</option>
											<?php endforeach; ?>
										</select>
										<p class="description"><?php esc_html_e('Default: billing_city. If empty at type-time, the picker prepends "НП: " to the target field and shows a hint to fill the city first.', 'smt-toolkit'); ?></p>
									</td>
								</tr>
							</table>
						</div>

						<div class="smt-card smt-checkout-helpers">
							<h4><?php esc_html_e('Delivery in emails', 'smt-toolkit'); ?></h4>
							<p>
								<label>
									<input
										type="checkbox"
										name="smttool_store_settings[checkout_helpers][hide_zero_flat_rate_email_cost]"
										value="1"
										<?php checked($hide_zero_flat_rate_email_cost); ?>
									>
									<strong><?php esc_html_e('Hide zero for flat rate delivery', 'smt-toolkit'); ?></strong>
								</label>
							</p>
							<p class="description">
								<?php esc_html_e('For zero-cost flat rate delivery, leaves the shipping cost empty in customer and admin emails instead of showing “Free!”.', 'smt-toolkit'); ?>
							</p>
						</div>
					<?php endif; ?>

					<?php if (!function_exists('WC')): ?>

						<p class="description">
							<?php esc_html_e('WooCommerce is not active.', 'smt-toolkit'); ?>
						</p>

					<?php elseif (self::is_blocks_checkout()): ?>

						<div class="notice notice-warning inline">
							<p><strong>SMT Toolkit:</strong>
								<?php esc_html_e('Blocks checkout detected! Checkout field customization works only with Classic WooCommerce checkout (shortcode).', 'smt-toolkit'); ?>
							</p>
						</div>

					<?php else: ?>

						<p class="description">
							<?php esc_html_e('Control visibility, required state and labels of WooCommerce checkout fields. Note: full control for checkout fields will require unset of Country or dequeue script wc-checkout', 'smt-toolkit'); ?>
						</p>

                        <?php 
												
						$checkout_cfg = $options['checkout'] ?? [];

						if (empty($checkout_cfg)) {
							
							$fields = WC()->checkout()->get_checkout_fields();
							
							foreach ($fields as $group => &$group_fields) {
								foreach ($group_fields as &$field) {
									$field['label'] = '';
									$field['label_class'] = '';
									$field['placeholder'] = '';
									$field['priority'] = null;
								}
								unset($field);
							}
							unset($group_fields);

						} else {

							$fields = $checkout_cfg;
						}

						$field_groups = [
							'billing'  => __('Billing fields', 'smt-toolkit'),
							'shipping' => __('Shipping fields', 'smt-toolkit'),
							'order'    => __('Order notes', 'smt-toolkit'),
						];

						foreach ($field_groups as $group_key => $group_label):

							if (empty($fields[$group_key])) {
								continue;
							}
						?>

							<h4><?php echo esc_html($group_label); ?></h4>

							<table class="widefat striped smt-checkout-table">
								<thead>
									<tr>
										<th><?php esc_html_e('Field', 'smt-toolkit'); ?></th>
										<th><?php esc_html_e('Unset', 'smt-toolkit'); ?></th>
										<th><?php esc_html_e('Optional', 'smt-toolkit'); ?></th>
										<th><?php esc_html_e('Label', 'smt-toolkit'); ?></th>
										<th><?php esc_html_e('Label Class', 'smt-toolkit'); ?></th>
										<th><?php esc_html_e('Placeholder', 'smt-toolkit'); ?></th>
										<th><?php esc_html_e('Priority', 'smt-toolkit'); ?></th>
									</tr>
								</thead>
								<tbody>

								<?php foreach ($fields[$group_key] as $field_key => $field): 

								?>
								<tr>
									<td>
										<code><?php echo esc_html($field_key); ?></code>
									</td>

									<!-- SHOW -->
									<td>
										<input
											type="checkbox"
											name="smttool_store_settings[checkout][<?php echo esc_attr($group_key); ?>][<?php echo esc_attr($field_key); ?>][unset]"
											value="1"
											<?php checked(!empty($field['unset'])); ?>
										>
									</td>

									<!-- REQUIRED -->
									<td>
										<input
											type="checkbox"
											name="smttool_store_settings[checkout][<?php echo esc_attr($group_key); ?>][<?php echo esc_attr($field_key); ?>][optional]"
											value="1"
											<?php checked(!empty($field['optional'])); ?>
										>
									</td>
									
									<!-- LABEL -->
									<td>
										<input
											type="text"
											name="smttool_store_settings[checkout][<?php echo esc_attr($group_key); ?>][<?php echo esc_attr($field_key); ?>][label]"
											value="<?php echo esc_attr($field['label'] ?? ''); ?>"
										>
									</td>
									
									<!-- LABEL CLASS-->
									<td>
										<input
											type="text"
											name="smttool_store_settings[checkout][<?php echo esc_attr($group_key); ?>][<?php echo esc_attr($field_key); ?>][label_class]"
											value="<?php $lc = $field['label_class'] ?? ''; echo esc_attr(is_array($lc) ? implode(' ', $lc) : $lc); ?>"
										>
									</td>

									<!-- PLACEHOLDER -->
									<td>
										<input
											type="text"
											name="smttool_store_settings[checkout][<?php echo esc_attr($group_key); ?>][<?php echo esc_attr($field_key); ?>][placeholder]"
											value="<?php echo esc_attr($field['placeholder'] ?? ''); ?>"
										>
									</td>

									<!-- PRIORITY -->
									<td>
										<input
											type="number"
											name="smttool_store_settings[checkout][<?php echo esc_attr($group_key); ?>][<?php echo esc_attr($field_key); ?>][priority]"
											value="<?php echo esc_attr($field['priority'] ?? ''); ?>"
											style="width:70px;"
										>
									</td>
								</tr>
								<?php endforeach; ?>
								</tbody>
							</table>

							<br>

						<?php endforeach; ?>
						<p>
							<button
								type="button"
								class="button button-secondary"
								id="smt-checkout-rollback-btn"
								data-confirm="<?php esc_attr_e(
									'This will reset all checkout field customizations and restore WooCommerce defaults. Continue?',
									'smt-toolkit'
								); ?>"
							>
								<?php esc_html_e('Reset checkout fields to defaults', 'smt-toolkit'); ?>
							</button>
						</p>
					<?php endif; ?>
				</div>

				<!-- TAB: CUSTOM FIELDS -->
				<div class="smt-card smt-settings-tab" data-tab="custom_fields">
					<div class="smt-card-title">
						<h3><?php esc_html_e('Custom Fields', 'smt-toolkit'); ?></h3>
					</div>

					<p class="description">
						<?php esc_html_e('Define custom product fields. Each field appears as a wp_editor box on the product edit page and as a separate tab on the frontend (only if the value is not empty).', 'smt-toolkit'); ?>
					</p>

					<div style="margin: 16px 0;">
						<button type="button" class="button button-secondary" id="smt-cf-add-btn">
							+ <?php esc_html_e('Add Field', 'smt-toolkit'); ?>
						</button>
					</div>

					<div id="smt-cf-list">
						<?php
						$smttool_cf_fields = SMTTOOL_Data_Provider::get_custom_fields();
						if ( empty( $smttool_cf_fields ) ) :
						?>
							<p class="description" id="smt-cf-empty"><?php esc_html_e('No custom fields defined yet.', 'smt-toolkit'); ?></p>
						<?php else : foreach ( $smttool_cf_fields as $smttool_cf_field ) : ?>
							<div class="smt-cf-row" data-key="<?php echo esc_attr($smttool_cf_field['key']); ?>">
								<div class="smt-cf-row-info">
									<strong><?php echo esc_html($smttool_cf_field['label']); ?></strong>
									<code><?php echo esc_html($smttool_cf_field['key']); ?></code>
									<small style="color:#aaa;"><?php echo esc_html('_smttool_cf_' . $smttool_cf_field['key']); ?></small>
								</div>
								<div class="smt-cf-row-actions">
									<button type="button" class="button smt-cf-edit-btn"
											data-key="<?php echo esc_attr($smttool_cf_field['key']); ?>"
											data-label="<?php echo esc_attr($smttool_cf_field['label']); ?>">
										<?php esc_html_e('Edit label', 'smt-toolkit'); ?>
									</button>
									<button type="button" class="button smt-cf-delete-btn"
											data-key="<?php echo esc_attr($smttool_cf_field['key']); ?>">
										<?php esc_html_e('Delete', 'smt-toolkit'); ?>
									</button>
								</div>
							</div>
						<?php endforeach; endif; ?>
					</div>

					<div id="smt-cf-form" style="display:none; margin-top:16px; padding:16px; background:#f9f9f9; border:1px solid #ddd; border-radius:8px;">
						<input type="hidden" id="smt-cf-editing-key">
						<table class="form-table" style="margin:0;">
							<tr>
								<th style="width:140px;"><label for="smt-cf-label"><?php esc_html_e('Field Label', 'smt-toolkit'); ?></label></th>
								<td>
									<input type="text" id="smt-cf-label" class="regular-text"
										placeholder="<?php esc_attr_e('e.g. Application, Ingredients', 'smt-toolkit'); ?>">
									<p class="description"><?php esc_html_e('Shown as tab title on frontend and meta box title in admin.', 'smt-toolkit'); ?></p>
								</td>
							</tr>
							<tr id="smt-cf-key-row">
								<th><label for="smt-cf-key"><?php esc_html_e('Field Key', 'smt-toolkit'); ?></label></th>
								<td>
									<input type="text" id="smt-cf-key" class="regular-text"
										placeholder="<?php esc_attr_e('e.g. application (auto-generated)', 'smt-toolkit'); ?>">
									<p class="description"><?php esc_html_e('Unique slug. Auto-generated from label. Cannot be changed after creation.', 'smt-toolkit'); ?></p>
								</td>
							</tr>
						</table>
						<div style="margin-top:12px; display:flex; gap:8px; align-items:center;">
							<button type="button" class="button button-primary" id="smt-cf-save-btn"><?php esc_html_e('Save Field', 'smt-toolkit'); ?></button>
							<button type="button" class="button" id="smt-cf-cancel-btn"><?php esc_html_e('Cancel', 'smt-toolkit'); ?></button>
							<span id="smt-cf-feedback" style="font-size:13px;"></span>
						</div>
					</div>
				</div>

            </div>
        </div>
        <?php
    }
	
	public static function is_blocks_checkout(): bool {

		if (!function_exists('has_block')) {
			return false;
		}

		$checkout_id = wc_get_page_id('checkout');
		if (!$checkout_id) {
			return false;
		}

		$post = get_post($checkout_id);
		if (!$post) {
			return false;
		}

		return has_block('woocommerce/checkout', $post->post_content);
	}
}
