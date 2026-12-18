<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Role_Pricing_Admin {

	public static function render_page(): void {

		$configs  = SMTTOOL_Role_Pricing_Engine::get_roles_config();
		$wp_roles = SMTTOOL_Role_Pricing_Engine::get_wp_roles();

		?>
		<!-- HEADER -->
		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e( 'Configure role-based pricing. Each role can have a global % discount or fixed per-product prices. Only applies to logged-in customers.', 'smt-toolkit' ); ?>
			</p>
		</div>

		<div class="smt-rp-layout">

			<!-- ROLE LIST SIDEBAR -->
			<div class="smt-rp-sidebar smt-card">
				<div class="smt-card-title">
					<h3><?php esc_html_e( 'Roles', 'smt-toolkit' ); ?></h3>
				</div>

				<ul class="smt-rp-role-list" id="smt-rp-role-list">
					<?php foreach ( $configs as $key => $cfg ) : ?>
						<li class="smt-rp-role-item"
							data-key="<?php echo esc_attr( $key ); ?>">
							<span class="smt-rp-role-label"><?php echo esc_html( $cfg['label'] ?? $key ); ?></span>
							<span class="smt-rp-role-badge smt-rp-badge-<?php echo esc_attr( $cfg['price_type'] ?? 'fixed' ); ?>">
								<?php echo esc_html( $cfg['price_type'] === 'percent'
									? ( $cfg['percent_value'] ?? '0' ) . '%'
									: __( 'Fixed', 'smt-toolkit' ) ); ?>
							</span>
						</li>
					<?php endforeach; ?>

					<?php if ( empty( $configs ) ) : ?>
						<li class="smt-rp-empty"><?php esc_html_e( 'No roles configured yet.', 'smt-toolkit' ); ?></li>
					<?php endif; ?>
				</ul>

				<button type="button" class="button button-primary smt-rp-add-btn" id="smt-rp-add-btn">
					+ <?php esc_html_e( 'Add Role', 'smt-toolkit' ); ?>
				</button>
			</div>

			<!-- ROLE EDITOR -->
			<div class="smt-rp-editor smt-card" id="smt-rp-editor" style="display:none;">

				<div class="smt-card-title">
					<h3 id="smt-rp-editor-title"><?php esc_html_e( 'Edit Role', 'smt-toolkit' ); ?></h3>
					<button type="button" class="button smt-rp-delete-btn" id="smt-rp-delete-btn">
						<?php esc_html_e( 'Delete', 'smt-toolkit' ); ?>
					</button>
				</div>

				<input type="hidden" id="smt-rp-editing-key" value="">

				<!-- Label -->
				<div class="smt-rp-field">
					<label for="smt-rp-label"><?php esc_html_e( 'Display Label', 'smt-toolkit' ); ?></label>
					<input type="text" id="smt-rp-label" class="regular-text"
						   placeholder="<?php esc_attr_e( 'e.g. Wholesale Customer', 'smt-toolkit' ); ?>">
					<p class="description"><?php esc_html_e( 'Shown to admins only.', 'smt-toolkit' ); ?></p>
				</div>

				<!-- WP Role -->
				<div class="smt-rp-field" id="smt-rp-wp-role-field-new">
					<label for="smt-rp-wp-role"><?php esc_html_e( 'WordPress Role', 'smt-toolkit' ); ?></label>
					<select id="smt-rp-wp-role">
						<option value=""><?php esc_html_e( '- select role -', 'smt-toolkit' ); ?></option>
						<?php foreach ( $wp_roles as $role_key => $role_name ) : ?>
							<option value="<?php echo esc_attr( $role_key ); ?>">
								<?php echo esc_html( $role_name . ' (' . $role_key . ')' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="smt-rp-field" id="smt-rp-wp-role-field-edit" style="display:none;">
					<label><?php esc_html_e( 'WordPress Role', 'smt-toolkit' ); ?></label>
					<span id="smt-rp-wp-role-locked" class="smt-rp-role-locked"></span>
					<p class="description"><?php esc_html_e( 'Role cannot be changed after creation. Delete this profile and create a new one to use a different role.', 'smt-toolkit' ); ?></p>
				</div>

				<!-- Enabled -->
				<div class="smt-rp-field smt-rp-field-row">
					<label><?php esc_html_e( 'Enabled', 'smt-toolkit' ); ?></label>
					<label class="smt-toggle">
						<input type="checkbox" id="smt-rp-enabled" checked>
						<span></span>
					</label>
				</div>

				<!-- Price Type -->
				<div class="smt-rp-field">
					<label><?php esc_html_e( 'Price Type', 'smt-toolkit' ); ?></label>
					<div class="smt-rp-type-switcher">
						<label class="smt-rp-type-opt">
							<input type="radio" name="smttool_rp_price_type" value="percent" checked>
							<span><?php esc_html_e( '% Discount', 'smt-toolkit' ); ?></span>
						</label>
						<label class="smt-rp-type-opt">
							<input type="radio" name="smttool_rp_price_type" value="fixed">
							<span><?php esc_html_e( 'Fixed per-product', 'smt-toolkit' ); ?></span>
						</label>
					</div>
				</div>

				<!-- Percent value -->
				<div class="smt-rp-field" id="smt-rp-percent-field">
					<label for="smt-rp-percent"><?php esc_html_e( 'Discount %', 'smt-toolkit' ); ?></label>
					<div class="smt-rp-slider-wrap">
						<input type="range" id="smt-rp-percent-slider" min="1" max="99" value="10" step="1">
						<input type="number" id="smt-rp-percent" min="1" max="99" value="10" step="0.01" class="small-text">
						<span>%</span>
					</div>
				</div>

				<!-- Priority -->
				<div class="smt-rp-field">
					<label for="smt-rp-priority"><?php esc_html_e( 'Priority vs Discount Module', 'smt-toolkit' ); ?></label>
					<select id="smt-rp-priority">
						<option value="role"><?php esc_html_e( 'Role price always wins', 'smt-toolkit' ); ?></option>
						<option value="lowest"><?php esc_html_e( 'Use lower price', 'smt-toolkit' ); ?></option>
					</select>
				</div>

				<!-- Disable Coupons -->
				<div class="smt-rp-field smt-rp-field-row">
					<label><?php esc_html_e( 'Disable Coupons', 'smt-toolkit' ); ?></label>
					<label class="smt-toggle">
						<input type="checkbox" id="smt-rp-disable-coupons">
						<span></span>
					</label>
					<p class="description"><?php esc_html_e( 'Prevents coupon use for this role.', 'smt-toolkit' ); ?></p>
				</div>

				<div class="smt-rp-editor-actions">
					<button type="button" class="button button-primary" id="smt-rp-save-btn">
						<?php esc_html_e( 'Save Role', 'smt-toolkit' ); ?>
					</button>
					<span class="smt-rp-feedback" id="smt-rp-feedback"></span>
				</div>

			</div>

			<!-- EMPTY STATE -->
			<div class="smt-rp-empty-state smt-card" id="smt-rp-empty-state">
				<span class="dashicons dashicons-groups smt-rp-empty-icon"></span>
				<p><?php esc_html_e( 'Select a role to edit, or add a new one.', 'smt-toolkit' ); ?></p>
			</div>

		</div><!-- .smt-rp-layout -->

		<!-- CREATE WP ROLE SECTION -->
		<div class="smt-card smt-rp-create-role-card" style="margin-top:28px;">
			<div class="smt-card-title">
				<h3><?php esc_html_e( 'Create WordPress Role', 'smt-toolkit' ); ?></h3>
			</div>
			<p class="description">
				<?php esc_html_e( 'Create a new WordPress role that inherits all capabilities from the Customer role. The new role will immediately appear in the selector above.', 'smt-toolkit' ); ?>
			</p>
			<div class="smt-rp-create-role-form">
				<div class="smt-rp-field">
					<label for="smt-rp-new-role-label"><?php esc_html_e( 'Role Name', 'smt-toolkit' ); ?></label>
					<input type="text" id="smt-rp-new-role-label" class="regular-text"
						   placeholder="<?php esc_attr_e( 'e.g. Wholesale Customer', 'smt-toolkit' ); ?>">
					<p class="description"><?php esc_html_e( 'Human-readable name shown in WP admin.', 'smt-toolkit' ); ?></p>
				</div>
				<div class="smt-rp-field">
					<label for="smt-rp-new-role-slug"><?php esc_html_e( 'Role Slug', 'smt-toolkit' ); ?></label>
					<input type="text" id="smt-rp-new-role-slug" class="regular-text"
						   placeholder="<?php esc_attr_e( 'e.g. wholesale_customer', 'smt-toolkit' ); ?>">
					<p class="description"><?php esc_html_e( 'Unique key (lowercase, underscores). Auto-generated from name.', 'smt-toolkit' ); ?></p>
				</div>
				<div class="smt-rp-create-actions">
					<button type="button" class="button button-secondary" id="smt-rp-create-role-btn">
						<?php esc_html_e( 'Create Role', 'smt-toolkit' ); ?>
					</button>
					<span class="smt-rp-feedback" id="smt-rp-create-feedback"></span>
				</div>
				<?php
				$custom_roles = SMTTOOL_Data_Provider::get_rp_custom_roles();
				if ( ! empty( $custom_roles ) ) : ?>
				<div class="smt-rp-custom-roles-list" id="smt-rp-custom-roles-list">
					<h4><?php esc_html_e( 'Created Roles', 'smt-toolkit' ); ?></h4>
					<ul>
						<?php foreach ( $custom_roles as $slug => $name ) : ?>
							<li data-slug="<?php echo esc_attr( $slug ); ?>">
								<strong><?php echo esc_html( $name ); ?></strong>
								<code><?php echo esc_html( $slug ); ?></code>
								<button type="button" class="button-link smt-rp-remove-role-btn"
										data-slug="<?php echo esc_attr( $slug ); ?>">
									<?php esc_html_e( 'Remove', 'smt-toolkit' ); ?>
								</button>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
				<?php endif; ?>
			</div>
		</div>

		<!-- CSV IMPORT HINT -->
		<?php
		$fixed_roles = array_filter(
			SMTTOOL_Role_Pricing_Engine::get_roles_config(),
			fn( $cfg ) => ( $cfg['price_type'] ?? '' ) === 'fixed' && ! empty( $cfg['enabled'] )
		);
		if ( ! empty( $fixed_roles ) ) : ?>
		<div class="smt-card smt-rp-csv-hint" style="margin-top:24px;">
			<strong><?php esc_html_e( 'CSV Import Column Names', 'smt-toolkit' ); ?></strong>
			<p><?php esc_html_e( 'Use these column names in your WooCommerce CSV import (Products -> Import) to set role prices in bulk:', 'smt-toolkit' ); ?></p>
			<ul style="margin:8px 0 0 0; padding-left:18px;">
				<?php foreach ( $fixed_roles as $key => $cfg ) : ?>
					<li>
						<code>smttool_rp_<?php echo esc_html( $key ); ?>_price</code>
						- <?php echo esc_html( $cfg['label'] ?? $key ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php endif; ?>

		<?php
	}
}