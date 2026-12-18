<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Abandon_Cart_Admin {

	public static function render_page(): void {

		$s = SMTTOOL_Data_Provider::get_abandon_cart();

		$track_roles     = array_filter( array_map( 'sanitize_key', $s['track_roles'] ?? [] ) );
		$abandon_minutes = absint( $s['abandon_minutes'] ?? 30 );
		$rate_limit      = max( 1, absint( $s['rate_limit'] ?? 10 ) );
		$from_name       = $s['from_name']    ?? get_bloginfo( 'name' );
		$from_address    = $s['from_address'] ?? get_option( 'admin_email' );
		$logo_url        = $s['logo_url']     ?? '';
		$footer          = $s['footer']       ?? '';
		$reminders       = array_values( $s['reminders'] ?? [] );

		// Convert stored minutes into value + unit for the UI.
		$abandon_unit  = 'minutes';
		$abandon_value = $abandon_minutes;
		if ( $abandon_minutes > 0 && $abandon_minutes % ( 24 * 60 ) === 0 ) {
			$abandon_unit  = 'days';
			$abandon_value = intdiv( $abandon_minutes, 24 * 60 );
		} elseif ( $abandon_minutes > 0 && $abandon_minutes % 60 === 0 ) {
			$abandon_unit  = 'hours';
			$abandon_value = intdiv( $abandon_minutes, 60 );
		}

		global $wp_roles;
		$all_roles = $wp_roles->get_names();

		$placeholders = [
			'{{username}}'          => __( 'Username',          'smt-toolkit' ),
			'{{user_display_name}}' => __( 'Display name',      'smt-toolkit' ),
			'{{user_first_name}}'   => __( 'First name',        'smt-toolkit' ),
			'{{user_email}}'        => __( 'Email',             'smt-toolkit' ),
			'{{site_name}}'         => __( 'Site name',         'smt-toolkit' ),
			'{{cart_items}}'        => __( 'Cart items',        'smt-toolkit' ),
			'{{cart_total}}'        => __( 'Cart total',        'smt-toolkit' ),
			'{{restore_url}}'       => __( 'Restore cart link', 'smt-toolkit' ),
			'{{checkout_url}}'      => __( 'Checkout URL',      'smt-toolkit' ),
			'{{current_year}}'      => __( 'Current year',      'smt-toolkit' ),
		];
		?>

		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e( 'Automatically remind customers who left items in their cart. Each reminder can have its own personalised template and delay.', 'smt-toolkit' ); ?>
			</p>
		</div>

		<!-- Inner tab nav (JS-driven, no page reloads) -->
		<div class="smt-ac-nav smt-tabs">
			<a href="#" class="smt-tab active" data-tab="settings">
				<?php esc_html_e( 'Settings', 'smt-toolkit' ); ?>
			</a>
			<a href="#" class="smt-tab" data-tab="reminders">
				<?php esc_html_e( 'Reminders', 'smt-toolkit' ); ?>
				<span class="smt-ac-tab-count"><?php echo count( $reminders ); ?></span>
			</a>
			<a href="#" class="smt-tab" data-tab="carts">
				<?php esc_html_e( 'Abandoned Carts', 'smt-toolkit' ); ?>
			</a>
		</div>

		<!-- ============================================================
		     PANEL: SETTINGS
		     ============================================================ -->
		<div class="smt-ac-panel" id="smt-ac-panel-settings">

			<div class="smt-card">
				<div class="smt-card-title">
					<h3><?php esc_html_e( 'Tracking', 'smt-toolkit' ); ?></h3>
				</div>
				<div class="smt-card-body smt-form">

					<div class="smt-ac-field">
						<label><?php esc_html_e( 'Track these roles', 'smt-toolkit' ); ?></label>
						<div class="smt-nl-roles-grid">
							<?php foreach ( $all_roles as $role_key => $role_name ) : ?>
							<label class="smt-nl-role-cb">
								<input type="checkbox"
								       name="smttool_ac_track_role[]"
								       value="<?php echo esc_attr( $role_key ); ?>"
								       <?php checked( in_array( $role_key, $track_roles, true ) ); ?>>
								<?php echo esc_html( translate_user_role( $role_name ) ); ?>
							</label>
							<?php endforeach; ?>
						</div>
						<p class="description"><?php esc_html_e( 'Guest carts are not tracked or reminded.', 'smt-toolkit' ); ?></p>
					</div>

					<div class="smt-ac-field">
						<label for="smttool_ac_abandon_value">
							<?php esc_html_e( 'Cart abandoned after', 'smt-toolkit' ); ?>
						</label>
						<div class="smt-ac-inline-group">
							<input type="number" id="smttool_ac_abandon_value"
							       class="small-text" min="1" max="9999"
							       value="<?php echo esc_attr( $abandon_value ); ?>">
							<select id="smttool_ac_abandon_unit">
								<option value="minutes" <?php selected( $abandon_unit, 'minutes' ); ?>><?php esc_html_e( 'minutes', 'smt-toolkit' ); ?></option>
								<option value="hours"   <?php selected( $abandon_unit, 'hours' ); ?>>  <?php esc_html_e( 'hours',   'smt-toolkit' ); ?></option>
								<option value="days"    <?php selected( $abandon_unit, 'days' ); ?>>   <?php esc_html_e( 'days',    'smt-toolkit' ); ?></option>
							</select>
							<span class="description"><?php esc_html_e( 'Inactivity period before a cart is treated as abandoned.', 'smt-toolkit' ); ?></span>
						</div>
					</div>

					<div class="smt-ac-field">
						<label for="smttool_ac_rate_limit">
							<?php esc_html_e( 'Max emails per hour', 'smt-toolkit' ); ?>
						</label>
						<div class="smt-ac-inline-group">
							<input type="number" id="smttool_ac_rate_limit"
							       class="small-text" min="1" max="10000"
							       value="<?php echo esc_attr( $rate_limit ); ?>">
							<span class="description"><?php esc_html_e( 'Emails sent per cron run (runs hourly). Separate from the Newsletter limit.', 'smt-toolkit' ); ?></span>
						</div>
					</div>

				</div>
			</div>

			<div class="smt-card" style="margin-top:20px">
				<div class="smt-card-title">
					<h3><?php esc_html_e( 'Email Branding', 'smt-toolkit' ); ?></h3>
				</div>
				<div class="smt-card-body smt-form">

					<div class="smt-ac-field">
						<label for="smttool_ac_logo_url"><?php esc_html_e( 'Logo URL', 'smt-toolkit' ); ?></label>
						<input type="url" id="smttool_ac_logo_url" class="regular-text"
						       value="<?php echo esc_attr( $logo_url ); ?>" placeholder="https://...">
					</div>

					<div class="smt-ac-field">
						<label for="smttool_ac_from_name"><?php esc_html_e( 'From / Reply-To Name', 'smt-toolkit' ); ?></label>
						<input type="text" id="smttool_ac_from_name" class="regular-text"
						       value="<?php echo esc_attr( $from_name ); ?>">
					</div>

					<div class="smt-ac-field">
						<label for="smttool_ac_from_address"><?php esc_html_e( 'From / Reply-To Address', 'smt-toolkit' ); ?></label>
						<input type="email" id="smttool_ac_from_address" class="regular-text"
						       value="<?php echo esc_attr( $from_address ); ?>">
					</div>

					<div class="smt-ac-field">
						<label for="smttool_ac_footer"><?php esc_html_e( 'Email Footer', 'smt-toolkit' ); ?></label>
						<textarea id="smttool_ac_footer" class="large-text" rows="3"><?php echo esc_textarea( $footer ); ?></textarea>
					</div>

					<div class="smt-ac-save-row">
						<button type="button" class="button button-primary smt-ac-save-settings">
							<?php esc_html_e( 'Save Settings', 'smt-toolkit' ); ?>
						</button>
						<span class="smt-save-feedback" id="smt-ac-settings-feedback"></span>
					</div>

				</div>
			</div>

		</div><!-- /panel settings -->

		<!-- ============================================================
		     PANEL: REMINDERS
		     ============================================================ -->
		<div class="smt-ac-panel" id="smt-ac-panel-reminders" style="display:none">

			<div class="smt-card">
				<div class="smt-card-title">
					<h3><?php esc_html_e( 'Reminder Emails', 'smt-toolkit' ); ?></h3>
				</div>
				<div class="smt-card-body">

					<p class="description" style="margin-bottom:16px">
						<?php esc_html_e( 'Each reminder is sent once, when its delay has elapsed after abandonment. Reminders are sent in order.', 'smt-toolkit' ); ?>
					</p>

					<!-- Placeholders toolbar -->
					<div class="smt-ac-ph-toolbar">
						<span class="smt-ac-ph-label"><?php esc_html_e( 'Insert placeholder:', 'smt-toolkit' ); ?></span>
						<div class="smt-ac-ph-btns">
							<?php foreach ( $placeholders as $tag => $label ) : ?>
							<button type="button" class="smt-nl-ph-btn smt-ac-ph-btn"
							        data-placeholder="<?php echo esc_attr( $tag ); ?>"
							        title="<?php echo esc_attr( $tag ); ?>">
								<?php echo esc_html( $label ); ?>
							</button>
							<?php endforeach; ?>
						</div>
					</div>

					<!-- Reminder list -->
					<div id="smt-ac-reminders">
						<?php foreach ( $reminders as $idx => $reminder ) :
							$delay_minutes = absint( $reminder['delay_minutes'] ?? 60 );
							$delay_unit    = 'minutes';
							$delay_value   = $delay_minutes;
							if ( $delay_minutes > 0 && $delay_minutes % ( 24 * 60 ) === 0 ) {
								$delay_unit  = 'days';
								$delay_value = intdiv( $delay_minutes, 24 * 60 );
							} elseif ( $delay_minutes > 0 && $delay_minutes % 60 === 0 ) {
								$delay_unit  = 'hours';
								$delay_value = intdiv( $delay_minutes, 60 );
							}
							$editor_id = 'smttool_ac_body_' . $idx;
						?>
						<div class="smt-ac-reminder" data-editor-id="<?php echo esc_attr( $editor_id ); ?>">
							<div class="smt-ac-reminder-header">
								<span class="smt-ac-reminder-num">
									<?php /* translators: %d: reminder number (1-based) */ printf( esc_html__( 'Reminder #%d', 'smt-toolkit' ), absint( $idx ) + 1 ); ?>
								</span>
								<div class="smt-ac-delay-wrap">
									<span><?php esc_html_e( 'Send after', 'smt-toolkit' ); ?></span>
									<input type="number" class="smt-ac-delay-value small-text"
									       min="1" max="9999"
									       value="<?php echo esc_attr( $delay_value ); ?>">
									<select class="smt-ac-delay-unit">
										<option value="minutes" <?php selected( $delay_unit, 'minutes' ); ?>><?php esc_html_e( 'minutes', 'smt-toolkit' ); ?></option>
										<option value="hours"   <?php selected( $delay_unit, 'hours' ); ?>>  <?php esc_html_e( 'hours',   'smt-toolkit' ); ?></option>
										<option value="days"    <?php selected( $delay_unit, 'days' ); ?>>   <?php esc_html_e( 'days',    'smt-toolkit' ); ?></option>
									</select>
									<span><?php esc_html_e( 'after abandonment', 'smt-toolkit' ); ?></span>
								</div>
								<button type="button" class="button smt-danger-btn smt-ac-remove-reminder">
									<?php esc_html_e( 'Remove', 'smt-toolkit' ); ?>
								</button>
							</div>
							<div class="smt-ac-reminder-body">
								<div class="smt-ac-field">
									<label><?php esc_html_e( 'Subject', 'smt-toolkit' ); ?></label>
									<input type="text" class="smt-ac-subject large-text"
									       value="<?php echo esc_attr( $reminder['subject'] ?? '' ); ?>"
									       placeholder="<?php esc_attr_e( 'Email subject...', 'smt-toolkit' ); ?>">
								</div>
								<div class="smt-ac-editor-wrap">
									<textarea
										id="<?php echo esc_attr( $editor_id ); ?>"
										class="smt-ac-editor"
										style="width:100%"
									><?php echo esc_textarea( $reminder['body'] ?? '' ); ?></textarea>
								</div>
							</div>
						</div>
						<?php endforeach; ?>
					</div>

					<!-- Add reminder button -->
					<div class="smt-ac-add-row">
						<button type="button" id="smt-ac-add-reminder" class="button">
							+ <?php esc_html_e( 'Add Reminder', 'smt-toolkit' ); ?>
						</button>
					</div>

					<!-- Save -->
					<div class="smt-ac-save-row" style="margin-top:8px">
						<button type="button" class="button button-primary smt-ac-save-reminders">
							<?php esc_html_e( 'Save Reminders', 'smt-toolkit' ); ?>
						</button>
						<span class="smt-save-feedback" id="smt-ac-reminders-feedback"></span>
					</div>

				</div>
			</div>

		</div><!-- /panel reminders -->

		<!-- ============================================================
		     PANEL: CARTS
		     ============================================================ -->
		<div class="smt-ac-panel" id="smt-ac-panel-carts" style="display:none">

			<div class="smt-card">
				<div class="smt-card-title">
					<h3><?php esc_html_e( 'Abandoned Carts', 'smt-toolkit' ); ?></h3>
				</div>
				<div class="smt-card-body">

					<div class="smt-ac-filter-bar">
						<label><?php esc_html_e( 'Status:', 'smt-toolkit' ); ?></label>
						<select id="smt-ac-status-filter">
							<option value="all">      <?php esc_html_e( 'All',       'smt-toolkit' ); ?></option>
							<option value="active">   <?php esc_html_e( 'Active',    'smt-toolkit' ); ?></option>
							<option value="recovered"><?php esc_html_e( 'Recovered', 'smt-toolkit' ); ?></option>
						</select>
						<button type="button" id="smt-ac-refresh" class="button">
							<?php esc_html_e( 'Refresh', 'smt-toolkit' ); ?>
						</button>
					</div>

					<table class="wp-list-table widefat fixed striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'User',          'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Email',         'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Total',         'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Items',         'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Last Activity', 'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Status',        'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Reminders',     'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Actions',       'smt-toolkit' ); ?></th>
							</tr>
						</thead>
						<tbody id="smt-ac-carts-body">
							<tr><td colspan="8" class="smt-ac-loading">
								<?php esc_html_e( 'Loading...', 'smt-toolkit' ); ?>
							</td></tr>
						</tbody>
					</table>
					<div id="smt-ac-pagination" class="smt-ac-pagination"></div>

				</div>
			</div>

		</div><!-- /panel carts -->

		<?php
	}
}
