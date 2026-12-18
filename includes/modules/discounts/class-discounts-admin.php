<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Discounts_Admin {

    private static function status_switch(array $profile, string $kind): void {
        $expired = SMTTOOL_Discounts_Cron::expired($profile);
        ?>
        <label class="smt-switch">
            <input type="checkbox" role="switch" data-profile-kind="<?php echo esc_attr($kind); ?>"
                aria-label="<?php echo esc_attr(__('Enable profile', 'smt-toolkit') . ' ' . $profile['title']); ?>"
                <?php checked(!$expired && !empty($profile['enabled'])); ?> <?php disabled($expired); ?>>
            <span class="smt-switch-ui"></span>
        </label>
        <?php if ($expired) : ?><span class="smt-status smt-off"><?php esc_html_e('Expired', 'smt-toolkit'); ?></span><?php endif;
    }

    /**
     * Discount Engine
     */
    public static function render_page() {

		global $wpdb;

		$table = SMTTOOL_Discounts_Module::get_profiles_table();

		// Safety check
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$table
			)
		);

		if ( $exists !== $table ) {
			echo '<div class="smt-error-box">';
			esc_html_e(
				'Discount tables are not installed. Please re-activate the module.',
				'smt-toolkit'
			);
			echo '</div>';
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$profiles = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY priority DESC, id DESC", ARRAY_A );

		// Promo profiles
		$promo_profiles = [];
		if ( class_exists( 'SMTTOOL_Discounts_Promo' ) ) {
			$promo_profiles = SMTTOOL_Discounts_Promo::get_all_profiles( false );
		}

		// User levels config
		$user_levels_config = [ 'enabled' => false, 'period_days' => 365, 'levels' => [] ];
		if ( class_exists( 'SMTTOOL_Discounts_User_Levels' ) ) {
			$user_levels_config = SMTTOOL_Discounts_User_Levels::get_config();
		}
		?>
		
		<!-- ==========================
			 HEADER CARD
		=========================== -->
		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e(
					'Advanced discount engine for WooCommerce. Create scheduled discount profiles with priorities, rules by category, attributes or products, coupon control and visual badges.',
					'smt-toolkit'
				); ?>
			</p>
		</div>

		<!-- ==========================
			 TAB NAV
		=========================== -->
		<div class="smt-tabs-wrap">
			<div class="smt-tabs">
				<button class="smt-tab active" data-tab="general">
					<?php esc_html_e('General Settings', 'smt-toolkit'); ?>
				</button>
				<button class="smt-tab" data-tab="discounts">
					<?php esc_html_e('Discounts', 'smt-toolkit'); ?>
				</button>
				<button class="smt-tab" data-tab="promo">
					<?php esc_html_e('Promo', 'smt-toolkit'); ?>
				</button>
			</div>
		</div>

		<!-- ==========================
			 TAB: GENERAL SETTINGS
		=========================== -->
		<div class="smt-tab-panel" id="smt-tab-general">

			<div class="smt-card">
				<div class="smt-card-title">
					<h3><?php esc_html_e('General Discount Settings', 'smt-toolkit'); ?></h3>
				</div>
				<p class="description">
					<?php esc_html_e( 'Product promo info theme hook:', 'smt-toolkit' ); ?>
					<code>smttool_product_promo_info</code>
				</p>

				<div class="smt-discounts-global-options">
					<div class="smt-inline-switch-row">
						<span><?php esc_html_e('Disable coupons for products with active discounts', 'smt-toolkit'); ?></span>
						<label class="smt-switch" aria-label="<?php esc_attr_e('Disable coupons for discounted products', 'smt-toolkit'); ?>">
							<input type="checkbox" id="smt-disable-coupons"
								   <?php checked( SMTTOOL_Data_Provider::get_option( 'smttool_discounts_disable_coupons' ), 1 ); ?>>
							<span class="smt-switch-ui"></span>
						</label>
					</div>

					<div class="smt-inline-switch-row">
						<span><?php esc_html_e('Show discount savings in cart and checkout', 'smt-toolkit'); ?></span>
						<label class="smt-switch" aria-label="<?php esc_attr_e('Show discount savings in cart and checkout', 'smt-toolkit'); ?>">
							<input type="checkbox" id="smt-show-savings"
								   <?php checked( SMTTOOL_Data_Provider::get_option( 'smttool_discounts_show_savings' ), 1 ); ?>>
							<span class="smt-switch-ui"></span>
						</label>
					</div>

					<div class="smt-inline-switch-row">
						<span><?php esc_html_e('Do not load plugin frontend styles (theme controls all styling)', 'smt-toolkit'); ?></span>
						<label class="smt-switch" aria-label="<?php esc_attr_e('Do not load plugin frontend styles', 'smt-toolkit'); ?>">
							<input type="checkbox" id="smt-no-frontend-css"
								   <?php checked( SMTTOOL_Data_Provider::get_option( 'smttool_discounts_no_frontend_css' ), 1 ); ?>>
							<span class="smt-switch-ui"></span>
						</label>
					</div>
				</div>
			</div>

			<!-- USER LEVEL DISCOUNTS -->
			<div class="smt-card">
				<div class="smt-card-title">
					<h3><?php esc_html_e('User Level Discounts', 'smt-toolkit'); ?></h3>
				</div>

				<div class="smt-ul-admin-block">

					<div class="smt-toggle-row">
						<div class="smt-toggle-text">
							<div class="smt-toggle-title"><?php esc_html_e('Enable User Level Discounts', 'smt-toolkit'); ?></div>
							<div class="smt-toggle-hint"><?php esc_html_e('Assign discount tiers based on customer order totals. Applied in cart after Promo and Discount profiles.', 'smt-toolkit'); ?></div>
							<div class="smt-toggle-hint"><?php esc_html_e('Display shortcode:', 'smt-toolkit'); ?> <code>[smttool_user_level]</code></div>
						</div>
						<label class="smt-switch">
							<input type="checkbox" id="smt-ul-enabled" <?php checked( ! empty( $user_levels_config['enabled'] ) ); ?>>
							<span class="smt-switch-ui"></span>
						</label>
					</div>

					<div class="smt-ul-admin-body" <?php echo empty($user_levels_config['enabled']) ? 'style="display:none"' : ''; ?>>

						<label class="smt-ul-admin-label"><?php esc_html_e('Calculation period (days). 0 = all time.', 'smt-toolkit'); ?></label>
						<input type="number" id="smt-ul-period-days" value="<?php echo esc_attr($user_levels_config['period_days'] ?? 365); ?>" min="0" class="smt-ul-period-input">

						<div class="smt-ul-levels-header">
							<span><?php esc_html_e('Level Name', 'smt-toolkit'); ?></span>
							<span><?php esc_html_e('User Role', 'smt-toolkit'); ?></span>
							<span><?php esc_html_e('Min. Order Total', 'smt-toolkit'); ?></span>
							<span><?php esc_html_e('Discount %', 'smt-toolkit'); ?></span>
							<span><?php esc_html_e('Bonus Points %', 'smt-toolkit'); ?></span>
							<span></span>
						</div>

						<div id="smt-ul-levels-rows">
							<?php foreach ($user_levels_config['levels'] ?? [] as $lvl) : ?>
							<div class="smt-ul-level-row-admin">
								<input type="text"   class="smt-ul-level-name"      placeholder="<?php esc_attr_e('e.g. Silver', 'smt-toolkit'); ?>" value="<?php echo esc_attr($lvl['name'] ?? ''); ?>">
								<select class="smt-ul-level-role">
									<option value=""><?php esc_html_e('All roles', 'smt-toolkit'); ?></option>
									<?php foreach (wp_roles()->get_names() as $role_key => $role_name) : ?>
									<option value="<?php echo esc_attr($role_key); ?>" <?php selected($lvl['role'] ?? '', $role_key); ?>><?php echo esc_html(translate_user_role($role_name)); ?></option>
									<?php endforeach; ?>
								</select>
								<input type="number" class="smt-ul-level-threshold" placeholder="0" value="<?php echo esc_attr($lvl['threshold']       ?? 0); ?>" min="0" step="0.01">
								<input type="number" class="smt-ul-level-discount"  placeholder="0" value="<?php echo esc_attr($lvl['discount_percent'] ?? 0); ?>" min="0" max="100" step="0.1">
								<input type="number" class="smt-ul-level-bonus"     placeholder="0" value="<?php echo esc_attr($lvl['bonus_percent']    ?? 0); ?>" min="0" max="100" step="0.1">
								<button type="button" class="button smt-ul-remove-level">Remove</button>
							</div>
							<?php endforeach; ?>
						</div>

						<div class="smt-ul-levels-actions">
							<button type="button" class="button" id="smt-ul-add-level">
								<?php esc_html_e('Add Level', 'smt-toolkit'); ?>
							</button>
							<button type="button" class="button button-primary" id="smt-ul-save">
								<span class="smt-save-text"><?php esc_html_e('Save Levels', 'smt-toolkit'); ?></span>
								<span class="smt-save-spinner" style="display:none;"></span>
							</button>
						</div>

						<p class="smt-ul-admin-hint">
							<?php esc_html_e('Levels are applied in cart after Promo (priority 5) and Discount Profiles (priority 20). Level discount is applied on top of any existing price at priority 30.', 'smt-toolkit'); ?>
						</p>
					</div>
				</div>
			</div>

		</div>

		<!-- ==========================
			 TAB: DISCOUNTS
		=========================== -->
		<div class="smt-tab-panel" id="smt-tab-discounts" style="display:none;">

			<div class="smt-card">
				<div class="smt-card-title">
					<h3><?php esc_html_e('Discount Profiles', 'smt-toolkit'); ?></h3>
					<button class="button button-primary" id="smt-discounts-add-profile">
						<?php esc_html_e('Add profile', 'smt-toolkit'); ?>
					</button>
				</div>

				<table class="widefat striped smt-discounts-table">
					<thead>
						<tr>
							<th><?php esc_html_e('Title', 'smt-toolkit'); ?></th>
							<th><?php esc_html_e('Date range', 'smt-toolkit'); ?></th>
							<th><?php esc_html_e('Time', 'smt-toolkit'); ?></th>
							<th><?php esc_html_e('Discount', 'smt-toolkit'); ?></th>
							<th style="text-align:center"><?php esc_html_e('Priority', 'smt-toolkit'); ?></th>
							<th><?php esc_html_e('Status', 'smt-toolkit'); ?></th>
							<th style="text-align:center"><?php esc_html_e('Actions', 'smt-toolkit'); ?></th>
						</tr>
					</thead>
					<tbody id="smt-discounts-table-body">
					<?php if (!empty($profiles)) : foreach ($profiles as $p) : ?>
						<tr data-id="<?php echo esc_attr($p['id']); ?>">
							<td><strong><?php echo esc_html($p['title']); ?></strong></td>
							<td><?php echo esc_html(($p['date_start'] ?: 'always') . ' -> ' . ($p['date_end'] ?: 'always')); ?></td>
							<td><?php echo esc_html($p['time_start'] ?: '00:00:00'); ?> - <?php echo esc_html($p['time_end'] ?: '23:59:59'); ?></td>
							<td>
								<?php
								echo $p['discount_type'] === 'percent'
									? esc_html($p['discount_value'] . '%')
									: wp_kses_post( wc_price( $p['discount_value'] ) );
								?>
							</td>
							<td style="text-align:center"><?php echo (int) $p['priority']; ?></td>
							<td>
								<?php
								self::status_switch($p, 'discount');
								?>
							</td>
							<td class="smt-discounts-actions">
								<button type="button" class="button smt-discounts-edit smt-edit-btn"><?php esc_html_e('Edit', 'smt-toolkit'); ?></button>
								<button type="button" class="button smt-discounts-delete"><?php esc_html_e('Delete', 'smt-toolkit'); ?></button>
							</td>
						</tr>
					<?php endforeach; else : ?>
						<tr><td colspan="7"><?php esc_html_e('No discount profiles yet.', 'smt-toolkit'); ?></td></tr>
					<?php endif; ?>
					</tbody>
				</table>
			</div>

		</div>

		<!-- ==========================
			 TAB: PROMO
		=========================== -->
		<div class="smt-tab-panel" id="smt-tab-promo" style="display:none;">

			<!-- BADGE SETTINGS -->
			<div class="smt-card">
				<div class="smt-card-title">
					<h3><?php esc_html_e('Global Promo Badge', 'smt-toolkit'); ?></h3>
				</div>

				<?php
				$badge = ['text' => '', 'text_color' => '#ffffff', 'bg_color' => '#e63946'];
				if (class_exists('SMTTOOL_Discounts_Promo')) {
					$badge = SMTTOOL_Discounts_Promo::get_badge();
				}
				?>

				<div class="smt-promo-badge-settings">
					<p class="smt-ul-admin-hint"><?php esc_html_e('One badge shown on all products matched by any active promo profile.', 'smt-toolkit'); ?></p>

					<div class="smt-inline-switch-row" style="margin-bottom:12px;">
						<span><?php esc_html_e('Use SVG as background image. Setup in Centralized SVG Module.', 'smt-toolkit'); ?></span>
						<label class="smt-switch" aria-label="<?php esc_attr_e('Use SVG as background image', 'smt-toolkit'); ?>">
							<input type="checkbox" id="smt-promo-badge-use-svg" <?php checked(!empty($badge['use_svg'])); ?>>
							<span class="smt-switch-ui"></span>
						</label>
					</div>

					<div class="smt-promo-badge-row">
						<div>
							<label><?php esc_html_e('Badge text', 'smt-toolkit'); ?></label>
							<input type="text" id="smt-promo-badge-text" value="<?php echo esc_attr($badge['text']); ?>" placeholder="<?php esc_attr_e('Promo', 'smt-toolkit'); ?>">
						</div>
						<div class="smt-promo-badge-color-field">
							<label><?php esc_html_e('Text color', 'smt-toolkit'); ?></label>
							<input type="text" id="smt-promo-badge-text-color" value="<?php echo esc_attr($badge['text_color']); ?>" placeholder="#ffffff">
						</div>
						<div class="smt-promo-badge-color-field">
							<label><?php esc_html_e('Background color', 'smt-toolkit'); ?></label>
							<input type="text" id="smt-promo-badge-bg-color" value="<?php echo esc_attr($badge['bg_color']); ?>" placeholder="#e63946">
						</div>
						<div>
							<label><?php esc_html_e('Preview', 'smt-toolkit'); ?></label>
							<span class="smt-badge smt-promo-badge-preview" id="smt-promo-badge-preview" style="color:<?php echo esc_attr($badge['text_color']); ?>;background:<?php echo esc_attr($badge['bg_color']); ?>">
								<?php echo esc_html($badge['text'] ?: __('Promo', 'smt-toolkit')); ?>
							</span>
						</div>
					</div>
					<button class="button button-primary" id="smt-promo-save-badge">
						<?php esc_html_e('Save Badge', 'smt-toolkit'); ?>
					</button>
				</div>
			</div>

			<!-- PROMO PROFILES TABLE -->
			<div class="smt-card">
				<div class="smt-card-title">
					<h3><?php esc_html_e('Promo Profiles (BOGO / Conditional Rewards)', 'smt-toolkit'); ?></h3>
					<button class="button button-primary" id="smt-promo-add-profile">
						<?php esc_html_e('Add Promo Profile', 'smt-toolkit'); ?>
					</button>
				</div>

				<table class="widefat striped smt-discounts-table">
					<thead>
						<tr>
							<th><?php esc_html_e('Title', 'smt-toolkit'); ?></th>
							<th><?php esc_html_e('Date range', 'smt-toolkit'); ?></th>
							<th style="text-align:center"><?php esc_html_e('Priority', 'smt-toolkit'); ?></th>
							<th><?php esc_html_e('Status', 'smt-toolkit'); ?></th>
							<th style="text-align:center"><?php esc_html_e('Actions', 'smt-toolkit'); ?></th>
						</tr>
					</thead>
					<tbody id="smt-promo-table-body">
					<?php if (!empty($promo_profiles)) : foreach ($promo_profiles as $pp) : ?>
						<tr data-id="<?php echo esc_attr($pp['id']); ?>">
							<td><strong><?php echo esc_html($pp['title']); ?></strong></td>
							<td><?php
								$ds = $pp['date_start'] ?? '';
								$de = $pp['date_end']   ?? '';
								if ($ds || $de) {
									echo esc_html( ($ds ?: 'always') . ' -> ' . ($de ?: 'always') );
								} else {
									esc_html_e('Always', 'smt-toolkit');
								}
							?></td>
							<td style="text-align:center"><?php echo (int) $pp['priority']; ?></td>
							<td>
								<?php
								self::status_switch($pp, 'promo');
								?>
							</td>
							<td class="smt-discounts-actions">
								<button type="button" class="button smt-promo-edit smt-edit-btn"><?php esc_html_e('Edit', 'smt-toolkit'); ?></button>
								<button type="button" class="button smt-discounts-delete smt-promo-delete"><?php esc_html_e('Delete', 'smt-toolkit'); ?></button>
							</td>
						</tr>
					<?php endforeach; else : ?>
						<tr><td colspan="5"><?php esc_html_e('No promo profiles yet.', 'smt-toolkit'); ?></td></tr>
					<?php endif; ?>
					</tbody>
				</table>
			</div>

		</div>

		<!-- ==========================
			 DISCOUNT PROFILE MODAL
		=========================== -->
		<div id="smt-discounts-modal" class="smt-modal" style="display:none;">
			<div class="smt-modal-inner">
				<h2 id="smt-discounts-modal-title"><?php esc_html_e('Discount Profile', 'smt-toolkit'); ?></h2>
				<form id="smt-discounts-form">
					<input type="hidden" name="id" id="smt-id">

					<label><?php esc_html_e('Profile title & Priority (lowest = higher prio)', 'smt-toolkit'); ?></label>
					<div class="smt-row">
						<input type="text" name="title" id="smt-title" required>
						<input type="number" name="priority" value="0" class="smt-input-priority">
					</div>

					<label><?php esc_html_e('Date range (From - To)', 'smt-toolkit'); ?></label>
					<div class="smt-row">
						<input type="date" name="date_start">
						<input type="date" name="date_end">
					</div>

					<label><?php esc_html_e('Daily time window (From - To)', 'smt-toolkit'); ?></label>
					<div class="smt-row">
						<input type="time" name="time_start" value="00:00:00" step="1">
						<input type="time" name="time_end" value="23:59:59" step="1">
					</div>

					<label><?php esc_html_e('Discount (% or fixed amount)', 'smt-toolkit'); ?></label>
					<div class="smt-row">
						<select name="discount_type">
							<option value="percent"><?php esc_html_e('Percent', 'smt-toolkit'); ?></option>
							<option value="fixed"><?php esc_html_e('Fixed', 'smt-toolkit'); ?></option>
						</select>
						<input type="number" name="discount_value" step="0.1">
					</div>

					<label><?php esc_html_e('Badge (Text, emoji)', 'smt-toolkit'); ?></label>
					<div class="smt-badge-text">
						<input type="text" name="badge_text" placeholder="Promo / Hot / Black Friday">
					</div>

					<label><?php esc_html_e('Text & Background colors', 'smt-toolkit'); ?></label>
					<div class="smt-row">
						<input type="text" name="badge_text_color" placeholder="#ffffff">
						<input type="text" name="badge_bg_color" placeholder="#000000">
					</div>

					<div class="smt-badge-preview-wrap">
						<span><?php esc_html_e('Badge Preview:', 'smt-toolkit'); ?></span>
						<span class="smt-badge-preview" id="smt-badge-preview"></span>
					</div>

					<div class="smt-inline-switch-row">
						<span><?php esc_html_e('Use SVG as background image. Setup in Centralized SVG Module.', 'smt-toolkit'); ?></span>
						<label class="smt-switch" aria-label="<?php esc_attr_e('Use SVG as background image', 'smt-toolkit'); ?>">
							<input type="checkbox" id="smt-svg-css" name="use_svg_css" value="1">
							<span class="smt-switch-ui"></span>
						</label>
					</div>

					<label><?php esc_html_e('Rules', 'smt-toolkit'); ?></label>
					<div id="smt-discounts-rules"></div>
					<button type="button" class="button" id="smt-discounts-add-rule">
						<?php esc_html_e('Add rule', 'smt-toolkit'); ?>
					</button>

					<div class="smt-toggle-row">
						<div class="smt-toggle-text">
							<div class="smt-toggle-title"><?php esc_html_e('Enabled / Disabled', 'smt-toolkit'); ?></div>
							<div class="smt-toggle-hint"><?php esc_html_e('Turn this profile on or off', 'smt-toolkit'); ?></div>
						</div>
						<label class="smt-switch" aria-label="<?php esc_attr_e('Enable profile', 'smt-toolkit'); ?>">
							<input type="checkbox" name="enabled" value="1">
							<span class="smt-switch-ui"></span>
						</label>
					</div>

					<div class="smt-modal-footer">
						<button type="button" class="button" id="smt-discounts-cancel"><?php esc_html_e('Cancel', 'smt-toolkit'); ?></button>
						<button type="submit" class="button button-primary" id="smt-discounts-save">
							<span class="smt-save-text"><?php esc_html_e('Save', 'smt-toolkit'); ?></span>
							<span class="smt-save-spinner" style="display:none;"></span>
						</button>
					</div>
				</form>
			</div>
		</div>

		<!-- ==========================
			 PROMO PROFILE MODAL
		=========================== -->
		<div id="smt-promo-modal" class="smt-modal" style="display:none;">
			<div class="smt-modal-inner smt-modal-inner--wide">
				<h2 id="smt-promo-modal-title"><?php esc_html_e('Promo Profile', 'smt-toolkit'); ?></h2>
				<form id="smt-promo-form">
					<input type="hidden" name="id" id="smt-promo-id">

					<label><?php esc_html_e('Profile title & Priority (lowest = higher prio)', 'smt-toolkit'); ?></label>
					<div class="smt-row">
						<input type="text" name="title" id="smt-promo-title" required placeholder="<?php esc_attr_e('e.g. Buy 2 Get 1 Free', 'smt-toolkit'); ?>">
						<input type="number" name="priority" value="0" class="smt-input-priority">
					</div>

					<label><?php esc_html_e('Date range (From - To, leave blank = always active)', 'smt-toolkit'); ?></label>
					<div class="smt-row">
						<input type="date" name="date_start" id="smt-promo-date-start">
						<input type="date" name="date_end" id="smt-promo-date-end">
					</div>

					<label><?php esc_html_e('Requirement: by quantity or by total amount of qualifying items', 'smt-toolkit'); ?></label>
					<div class="smt-row">
						<select name="condition_value_type" id="smt-promo-value-type">
							<option value="qty"><?php esc_html_e('Quantity (pcs)', 'smt-toolkit'); ?></option>
							<option value="sum"><?php esc_html_e('Amount (sum)', 'smt-toolkit'); ?></option>
						</select>
						<input type="number" name="condition_threshold" id="smt-promo-threshold" value="1" min="0" step="0.01" placeholder="1">
					</div>

					<div class="smt-promo-section-header">
						<label><?php esc_html_e('Conditions (what to buy)', 'smt-toolkit'); ?></label>
						<button type="button" class="button" id="smt-promo-add-condition"><?php esc_html_e('Add condition', 'smt-toolkit'); ?></button>
					</div>
					<p class="smt-ul-admin-hint">
						<?php esc_html_e('Conditions are combined with AND — a product must match EVERY condition to qualify (e.g. attribute "Paint" AND category "Nook"). Within one condition, multiple values work as OR.', 'smt-toolkit'); ?>
					</p>
					<div id="smt-promo-conditions"></div>

					<div class="smt-promo-section-header">
						<label><?php esc_html_e('Rewards (what customer gets)', 'smt-toolkit'); ?></label>
						<select name="reward_logic" id="smt-promo-reward-logic">
							<option value="and"><?php esc_html_e('All rewards (AND)', 'smt-toolkit'); ?></option>
							<option value="or"><?php esc_html_e('One reward, customer chooses (OR)', 'smt-toolkit'); ?></option>
						</select>
						<button type="button" class="button" id="smt-promo-add-reward-row"><?php esc_html_e('Add reward', 'smt-toolkit'); ?></button>
					</div>
					<div id="smt-promo-rewards"></div>

					<div class="smt-toggle-row" style="margin-top:16px;">
						<div class="smt-toggle-text">
							<div class="smt-toggle-title"><?php esc_html_e('Enabled', 'smt-toolkit'); ?></div>
						</div>
						<label class="smt-switch">
							<input type="checkbox" name="enabled" value="1">
							<span class="smt-switch-ui"></span>
						</label>
					</div>

					<div class="smt-modal-footer">
						<button type="button" class="button" id="smt-promo-cancel"><?php esc_html_e('Cancel', 'smt-toolkit'); ?></button>
						<button type="submit" class="button button-primary" id="smt-promo-save">
							<span class="smt-save-text"><?php esc_html_e('Save', 'smt-toolkit'); ?></span>
							<span class="smt-save-spinner" style="display:none;"></span>
						</button>
					</div>
				</form>
			</div>
		</div>

		<!-- ==========================
			 TEMPLATES
		=========================== -->
		<template id="smt-rule-template">
			<div class="smt-discount-rule-row">
				<div class="smt-rule-main">
					<select name="rules[][condition_type]">
						<option value="all"><?php esc_html_e('All products','smt-toolkit'); ?></option>
						<option value="category"><?php esc_html_e('Category','smt-toolkit'); ?></option>
						<option value="attribute"><?php esc_html_e('Attribute','smt-toolkit'); ?></option>
						<option value="product"><?php esc_html_e('Product','smt-toolkit'); ?></option>
						<option value="price"><?php esc_html_e('Price','smt-toolkit'); ?></option>
						<option value="in_stock"><?php esc_html_e('In stock','smt-toolkit'); ?></option>
					</select>
					<select name="rules[][operator]">
						<option value="in"><?php esc_html_e('IN','smt-toolkit'); ?></option>
						<option value="not_in"><?php esc_html_e('NOT IN','smt-toolkit'); ?></option>
						<option value="min"><?php esc_html_e('MIN','smt-toolkit'); ?></option>
						<option value="max"><?php esc_html_e('MAX','smt-toolkit'); ?></option>
					</select>
					<input type="text" class="smt-rule-autocomplete" placeholder="<?php esc_attr_e('Type to search...','smt-toolkit'); ?>">
					<button type="button" class="button smt-discounts-remove-rule">Remove</button>
				</div>
				<div class="smt-rule-tags"></div>
				<input type="hidden" name="rules[][values]" class="smt-rule-values" value="">
				<div class="smt-rule-logic" style="display:none;">
					<span><?php esc_html_e('Next rule:','smt-toolkit'); ?></span>
					<select name="rules[][logic_op]">
						<option value="and"><?php esc_html_e('AND','smt-toolkit'); ?></option>
						<option value="or"><?php esc_html_e('OR','smt-toolkit'); ?></option>
					</select>
				</div>
			</div>
		</template>

		<template id="smt-promo-condition-template">
			<div class="smt-promo-condition-row">
				<div class="smt-promo-row-header">
					<select class="smt-promo-cond-type">
						<option value="product"><?php esc_html_e('Product', 'smt-toolkit'); ?></option>
						<option value="category"><?php esc_html_e('Category', 'smt-toolkit'); ?></option>
						<option value="attribute"><?php esc_html_e('Attribute', 'smt-toolkit'); ?></option>
					</select>
					<select class="smt-promo-match-type">
						<option value="any"><?php esc_html_e('Any of', 'smt-toolkit'); ?></option>
						<option value="all"><?php esc_html_e('All of', 'smt-toolkit'); ?></option>
					</select>
					<button type="button" class="button smt-promo-remove-row">Remove</button>
				</div>
				<input type="text" class="smt-promo-autocomplete" placeholder="<?php esc_attr_e('Type to search...', 'smt-toolkit'); ?>">
				<div class="smt-promo-tags"></div>
				<input type="hidden" class="smt-promo-values" value="[]">
			</div>
		</template>

		<template id="smt-promo-reward-template">
			<div class="smt-promo-reward-row">
				<div class="smt-promo-row-header">
					<select class="smt-promo-reward-type">
						<option value="product"><?php esc_html_e('Free / Discounted product', 'smt-toolkit'); ?></option>
						<option value="category_discount"><?php esc_html_e('Category discount', 'smt-toolkit'); ?></option>
						<option value="attribute_discount"><?php esc_html_e('Attribute discount', 'smt-toolkit'); ?></option>
					</select>
					<label><?php esc_html_e('Discount %', 'smt-toolkit'); ?></label>
					<input type="number" class="smt-promo-discount-pct" value="100" min="0" max="100" step="0.1" style="width:70px;">
					<button type="button" class="button smt-promo-remove-row">Remove</button>
				</div>
				<input type="text" class="smt-promo-autocomplete" placeholder="<?php esc_attr_e('Type to search...', 'smt-toolkit'); ?>">
				<div class="smt-promo-tags"></div>
				<input type="hidden" class="smt-promo-values" value="[]">
			</div>
		</template>
		
	<?php
	}
}
