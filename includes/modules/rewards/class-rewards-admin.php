<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Rewards_Admin {

	public static function render(): void {

		$settings = SMTTOOL_Data_Provider::get_rewards();

		// Defaults
		$settings = array_merge( [
			'point_name_singular' => 'point',
			'point_name_plural'   => 'points',
			'earning_mode'        => 'percentage',
			'earn_percentage'     => 5,
			'user_roles'          => [ 'customer' ],
			'expiry_days'         => 360,
			'max_pay_percentage'  => 30,
			'emails_per_hour'     => 10,
			'disable_frontend_styles' => 0,
			'auto_actions'        => [],
			'notification'        => [
				'popup_enabled' => 1,
				'email_enabled' => 0,
				'subject'       => __( 'You earned {points} {point_name}!', 'smt-toolkit' ),
				'body'          => '<p>' . __( 'Congratulations! You have earned {points} {point_name}.', 'smt-toolkit' ) . '</p>',
			],
		], $settings );

		$auto_actions_defaults = [
			'registration' => [ 'enabled' => 0, 'points' => 50,  'notify' => 'popup' ],
			'review'       => [ 'enabled' => 0, 'points' => 20,  'notify' => 'popup' ],
			'birthday'     => [ 'enabled' => 0, 'points' => 100, 'notify' => 'popup' ],
			'level_up'     => [ 'enabled' => 0, 'points' => 50,  'notify' => 'popup' ],
		];
		foreach ( $auto_actions_defaults as $k => $def ) {
			if ( empty( $settings['auto_actions'][ $k ] ) ) {
				$settings['auto_actions'][ $k ] = $def;
			} else {
				$settings['auto_actions'][ $k ] = array_merge( $def, $settings['auto_actions'][ $k ] );
			}
		}

		$all_roles   = wp_roles()->get_names();
		$user_roles  = (array) ( $settings['user_roles'] ?? [] );
		$auto        = $settings['auto_actions'];
		$notif       = $settings['notification'];
		$notify_opts = [
			'none'  => __( 'No notification', 'smt-toolkit' ),
			'popup' => __( 'Pop-up',           'smt-toolkit' ),
			'email' => __( 'Email',            'smt-toolkit' ),
			'both'  => __( 'Pop-up + Email',   'smt-toolkit' ),
		];

		$render_switch = static function ( string $class, string $id, bool $checked, string $label, array $data = [] ): void {
			?>
			<label class="smt-inline-switch-row">
				<span class="smt-toggle-title"><?php echo esc_html( $label ); ?></span>
				<span class="smt-switch">
					<input
						type="checkbox"
						<?php echo $id !== '' ? 'id="' . esc_attr( $id ) . '"' : ''; ?>
						<?php echo $class !== '' ? 'class="' . esc_attr( $class ) . '"' : ''; ?>
						<?php foreach ( $data as $attr => $value ) : ?>
							data-<?php echo esc_attr( $attr ); ?>="<?php echo esc_attr( $value ); ?>"
						<?php endforeach; ?>
						<?php checked( $checked ); ?>
					>
					<span class="smt-switch-ui"></span>
				</span>
			</label>
			<?php
		};
		?>

		<!-- HEADER -->
		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e( 'Points-based rewards programme. Customers earn points on completed orders and can redeem them on future purchases.', 'smt-toolkit' ); ?>
			</p>
		</div>

		<!-- LAYOUT -->
		<div class="smt-settings-layout">

			<!-- LEFT NAV -->
			<div class="smt-settings-nav smt-card">
				<ul>
					<li><a href="#" data-tab="settings"><?php esc_html_e( 'Settings', 'smt-toolkit' ); ?></a></li>
					<li><a href="#" data-tab="balance"><?php esc_html_e( 'User Balance', 'smt-toolkit' ); ?></a></li>
					<li><a href="#" data-tab="auto_actions"><?php esc_html_e( 'Auto Actions', 'smt-toolkit' ); ?></a></li>
				</ul>
				<div class="smt-settings-actions">
					<button type="button" class="button button-primary" id="smt-rewards-save-btn">
						<?php esc_html_e( 'Save settings', 'smt-toolkit' ); ?>
					</button>
					<span id="smt-rewards-save-msg" style="display:none;"></span>
				</div>
			</div>

			<!-- CONTENT -->
			<div class="smt-settings-content">

				<!-- TAB: SETTINGS -->
				<div class="smt-card smt-settings-tab" data-tab="settings">
					<div class="smt-card-title">
						<h3><?php esc_html_e( 'Rewards Settings', 'smt-toolkit' ); ?></h3>
					</div>

					<!-- POINT NAME -->
					<div class="smt-rewards-section">
						<h4><?php esc_html_e( 'Point Name', 'smt-toolkit' ); ?></h4>
						<div class="smt-rewards-field-row">
							<label>
								<?php esc_html_e( 'Singular', 'smt-toolkit' ); ?><br>
								<input type="text" id="smt-rw-name-singular"
									value="<?php echo esc_attr( $settings['point_name_singular'] ); ?>"
									class="regular-text" placeholder="e.g. bonus">
							</label>
							<label>
								<?php esc_html_e( 'Plural', 'smt-toolkit' ); ?><br>
								<input type="text" id="smt-rw-name-plural"
									value="<?php echo esc_attr( $settings['point_name_plural'] ); ?>"
									class="regular-text" placeholder="e.g. bonuses">
							</label>
						</div>
					</div>

					<hr>

					<!-- EARNING POINTS -->
					<div class="smt-rewards-section">
						<h4><?php esc_html_e( 'Earning Points', 'smt-toolkit' ); ?></h4>
						<p class="description">
							<?php esc_html_e( 'Points are credited when an order reaches "Completed" status. 1 point = 1 unit of store currency.', 'smt-toolkit' ); ?>
						</p>

						<p>
							<label><?php esc_html_e( 'Earning mode', 'smt-toolkit' ); ?></label><br>
							<select id="smt-rw-earning-mode" class="smt-rewards-select">
								<option value="percentage" <?php selected( $settings['earning_mode'], 'percentage' ); ?>>
									<?php esc_html_e( '% of order total', 'smt-toolkit' ); ?>
								</option>
								<option value="user_level" <?php selected( $settings['earning_mode'], 'user_level' ); ?>>
									<?php esc_html_e( 'Use User Level rate (Discounts module)', 'smt-toolkit' ); ?>
								</option>
							</select>
						</p>

						<p id="smt-rw-earn-pct-row">
							<label><?php esc_html_e( 'Earn percentage (%)', 'smt-toolkit' ); ?></label><br>
							<input type="number" id="smt-rw-earn-pct"
								min="0" max="100" step="0.1"
								value="<?php echo esc_attr( $settings['earn_percentage'] ); ?>"
								class="small-text">
							<span class="description">&nbsp;%&nbsp;<?php esc_html_e( 'of net order total', 'smt-toolkit' ); ?></span>
						</p>
					</div>

					<hr>

					<!-- USER ROLES -->
					<div class="smt-rewards-section" id="smt-rw-user-roles-section">
						<h4><?php esc_html_e( 'User Roles', 'smt-toolkit' ); ?></h4>
						<p class="description"><?php esc_html_e( 'Only users with these roles can participate. Leave all unchecked to allow any role.', 'smt-toolkit' ); ?></p>
						<div class="smt-rewards-roles-grid">
							<?php foreach ( $all_roles as $role_key => $role_label ): ?>
								<label>
									<input type="checkbox"
										class="smt-rw-role"
										value="<?php echo esc_attr( $role_key ); ?>"
										<?php checked( in_array( $role_key, $user_roles, true ) ); ?>>
									<?php echo esc_html( $role_label ); ?>
								</label>
							<?php endforeach; ?>
						</div>
					</div>

					<hr>

					<!-- EXPIRY -->
					<div class="smt-rewards-section">
						<h4><?php esc_html_e( 'Points Expiry', 'smt-toolkit' ); ?></h4>
						<p class="description"><?php esc_html_e( 'Points expire if the user has no completed order within the set period. Counted from the last completed order date.', 'smt-toolkit' ); ?></p>
						<p>
							<input type="number" id="smt-rw-expiry-days" min="0" step="1"
								value="<?php echo esc_attr( $settings['expiry_days'] ); ?>"
								class="small-text">
							<span class="description">&nbsp;<?php esc_html_e( 'days (0 = no expiry)', 'smt-toolkit' ); ?></span>
						</p>
					</div>

					<hr>

					<!-- MAX PAY BY POINTS -->
					<div class="smt-rewards-section">
						<h4><?php esc_html_e( 'Max Payment by Points', 'smt-toolkit' ); ?></h4>
						<p class="description"><?php esc_html_e( 'Maximum percentage of order total that can be paid using points. Applied after all discounts.', 'smt-toolkit' ); ?></p>
						<p>
							<input type="number" id="smt-rw-max-pay-pct" min="0" max="100" step="1"
								value="<?php echo esc_attr( $settings['max_pay_percentage'] ); ?>"
								class="small-text">
							<span class="description">&nbsp;%</span>
						</p>
					</div>

					<hr>

					<!-- EMAILS PER HOUR -->
					<div class="smt-rewards-section">
						<h4><?php esc_html_e( 'Email Rate Limit', 'smt-toolkit' ); ?></h4>
						<p class="description"><?php esc_html_e( 'Maximum reward notification emails sent per hour.', 'smt-toolkit' ); ?></p>
						<p>
							<input type="number" id="smt-rw-emails-per-hour" min="1" step="1"
								value="<?php echo esc_attr( $settings['emails_per_hour'] ); ?>"
								class="small-text">
							<span class="description">&nbsp;<?php esc_html_e( 'emails / hour', 'smt-toolkit' ); ?></span>
						</p>
					</div>

					<hr>

					<!-- FRONTEND STYLES TOGGLE -->
					<div class="smt-rewards-section">
						<h4><?php esc_html_e( 'Frontend appearance', 'smt-toolkit' ); ?></h4>
						<label class="smt-rewards-field-row">
							<input type="checkbox" id="smt-rw-disable-frontend-styles"<?php checked( ! empty( $settings['disable_frontend_styles'] ) ); ?>>
							<span><?php esc_html_e( 'Do not load module CSS on the frontend (theme controls all styling)', 'smt-toolkit' ); ?></span>
						</label>
						<p class="description">
							<?php esc_html_e( 'Enable when your active theme provides its own styles for the rewards UI (balance, redemption form, history table, popups). The module JS still loads — only the bundled stylesheet is skipped.', 'smt-toolkit' ); ?>
						</p>
					</div>

					<hr>

					<!-- HOOK INSTRUCTIONS -->
					<div class="smt-rewards-section">
						<h4><?php esc_html_e( 'Display Balance Hook', 'smt-toolkit' ); ?></h4>
						<p class="description">
							<?php esc_html_e( 'The hook smttool_rewards_display_balance is registered but not auto-inserted. Use the examples below to display the balance wherever you want.', 'smt-toolkit' ); ?>
						</p>
						<div class="smt-rewards-hook-box">
							<p class="smt-rewards-hook-label"><?php esc_html_e( 'Account shortcode:', 'smt-toolkit' ); ?></p>
							<code class="smt-rewards-hook-name">[smttool_rewards_account]</code>
							<p class="smt-rewards-hook-label"><?php esc_html_e( 'Action hook name:', 'smt-toolkit' ); ?></p>
							<code class="smt-rewards-hook-name">smttool_rewards_display_balance</code>
							<p class="smt-rewards-hook-label"><?php esc_html_e( 'Example - display balance in a theme template:', 'smt-toolkit' ); ?></p>
							<pre class="smt-rewards-code">add_action( 'smttool_rewards_display_balance', function( int $user_id, int $balance ) {
    echo '&lt;span class="my-balance"&gt;' . esc_html( $balance ) . ' points&lt;/span&gt;';
}, 10, 2 );

// Then in your template:
do_action( 'smttool_rewards_display_balance', get_current_user_id(),
    SMTTOOL_Rewards_Points::get_balance( get_current_user_id() ) );</pre>
						</div>
					</div>

				</div><!-- /settings tab -->

				<!-- TAB: USER BALANCE -->
				<div class="smt-card smt-settings-tab" data-tab="balance">
					<div class="smt-card-title">
						<h3><?php esc_html_e( 'User Balance', 'smt-toolkit' ); ?></h3>
					</div>

					<div class="smt-rewards-balance-controls">
						<input type="text" id="smt-rw-user-search"
							placeholder="<?php esc_attr_e( 'Search by name or email...', 'smt-toolkit' ); ?>"
							class="regular-text">
						<button type="button" class="button" id="smt-rw-user-search-btn">
							<?php esc_html_e( 'Search', 'smt-toolkit' ); ?>
						</button>
					</div>

					<div id="smt-rw-users-wrap">
						<table class="widefat striped smt-rewards-users-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'ID', 'smt-toolkit' ); ?></th>
									<th><?php esc_html_e( 'Name', 'smt-toolkit' ); ?></th>
									<th><?php esc_html_e( 'Email', 'smt-toolkit' ); ?></th>
									<th><?php esc_html_e( 'Role', 'smt-toolkit' ); ?></th>
									<th><?php esc_html_e( 'Balance', 'smt-toolkit' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'smt-toolkit' ); ?></th>
								</tr>
							</thead>
							<tbody id="smt-rw-users-tbody">
								<tr><td colspan="6" style="text-align:center;">
									<?php esc_html_e( 'Loading...', 'smt-toolkit' ); ?>
								</td></tr>
							</tbody>
						</table>
						<div id="smt-rw-pagination" class="smt-rewards-pagination"></div>
					</div>
				</div><!-- /balance tab -->

				<!-- TAB: AUTO ACTIONS -->
				<div class="smt-card smt-settings-tab" data-tab="auto_actions">
					<div class="smt-card-title">
						<h3><?php esc_html_e( 'Auto Actions', 'smt-toolkit' ); ?></h3>
					</div>

					<p class="description">
						<?php esc_html_e( 'Automatically award points when events occur. Configure the notification method and template at the bottom of this page.', 'smt-toolkit' ); ?>
					</p>

					<?php
					$action_labels = [
						'registration' => [
							'title' => __( 'Registration Bonus', 'smt-toolkit' ),
							'desc'  => __( 'Award points when a new user registers and opts in to the programme.', 'smt-toolkit' ),
						],
						'review' => [
							'title' => __( 'Product Review Bonus', 'smt-toolkit' ),
							'desc'  => __( 'Award points when a user posts an approved product review.', 'smt-toolkit' ),
						],
						'birthday' => [
							'title' => __( 'Birthday Bonus', 'smt-toolkit' ),
							'desc'  => __( 'Award points on the user\'s birthday (checked daily by cron). User must have set their date of birth in My Account.', 'smt-toolkit' ),
						],
						'level_up' => [
							'title' => __( 'Level Up Bonus', 'smt-toolkit' ),
							'desc'  => __( 'Award points when a user reaches a new User Level (requires Discount Engine module).', 'smt-toolkit' ),
						],
					];
					foreach ( $action_labels as $ak => $al ):
						$ac = $auto[ $ak ];
					?>
					<div class="smt-rewards-action-block">
						<h4><?php echo esc_html( $al['title'] ); ?></h4>
						<p class="description"><?php echo esc_html( $al['desc'] ); ?></p>

						<div class="smt-rewards-action-row">
							<?php $render_switch(
								'smt-rw-action-enabled',
								'',
								! empty( $ac['enabled'] ),
								__( 'Enable', 'smt-toolkit' ),
								[ 'action' => $ak ]
							); ?>

							<label>
								<?php esc_html_e( 'Points to award:', 'smt-toolkit' ); ?>
								<input type="number"
									min="0" step="1"
									class="smt-rw-action-points small-text"
									data-action="<?php echo esc_attr( $ak ); ?>"
									value="<?php echo esc_attr( $ac['points'] ); ?>">
							</label>

							<label>
								<?php esc_html_e( 'Notify customer:', 'smt-toolkit' ); ?>
								<select class="smt-rw-action-notify smt-rewards-select" data-action="<?php echo esc_attr( $ak ); ?>">
									<?php foreach ( $notify_opts as $nk => $nl ): ?>
										<option value="<?php echo esc_attr( $nk ); ?>" <?php selected( $ac['notify'] ?? 'popup', $nk ); ?>>
											<?php echo esc_html( $nl ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</label>
						</div>
					</div>
					<hr>
					<?php endforeach; ?>

					<!-- NOTIFICATION TEMPLATE -->
					<div class="smt-rewards-section">
						<h4><?php esc_html_e( 'Notification Template', 'smt-toolkit' ); ?></h4>
						<p class="description">
							<?php esc_html_e( 'Shared template for both popup and email notifications. Available tokens: {points}, {point_name}, {action_name}, {user_name}.', 'smt-toolkit' ); ?>
						</p>

						<p>
							<?php $render_switch(
								'',
								'smt-rw-notif-popup',
								! empty( $notif['popup_enabled'] ),
								__( 'Enable popup notifications', 'smt-toolkit' )
							); ?>
						</p>
						<p>
							<?php $render_switch(
								'',
								'smt-rw-notif-email',
								! empty( $notif['email_enabled'] ),
								__( 'Enable email notifications', 'smt-toolkit' )
							); ?>
						</p>

						<p>
							<label><?php esc_html_e( 'Email subject', 'smt-toolkit' ); ?></label><br>
							<input type="text" id="smt-rw-notif-subject"
								value="<?php echo esc_attr( $notif['subject'] ?? '' ); ?>"
								class="large-text">
						</p>

						<p>
							<label><?php esc_html_e( 'Message body (HTML allowed)', 'smt-toolkit' ); ?></label><br>
							<textarea id="smt-rw-notif-body" rows="8" class="large-text"><?php echo esc_textarea( $notif['body'] ?? '' ); ?></textarea>
						</p>
					</div>

				</div><!-- /auto_actions tab -->

			</div><!-- /.smt-settings-content -->
		</div><!-- /.smt-settings-layout -->

		<!-- MODAL: ADJUST POINTS -->
		<div id="smt-rw-adjust-modal" class="smt-rewards-modal" hidden>
			<div class="smt-rewards-modal-box">
				<button type="button" class="smt-rewards-modal-close" aria-label="Close">✕</button>
				<h3 id="smt-rw-adjust-modal-title"></h3>
				<div style="display:flex;gap:12px;flex-direction:column;">
					<label>
						<?php esc_html_e( 'Points', 'smt-toolkit' ); ?><br>
						<input type="number" id="smt-rw-adjust-amount" min="1" step="1" value="10" class="regular-text">
					</label>
					<label>
						<?php esc_html_e( 'Note (optional)', 'smt-toolkit' ); ?><br>
						<input type="text" id="smt-rw-adjust-note" class="large-text">
					</label>
					<div style="display:flex;gap:8px;">
						<button type="button" id="smt-rw-adjust-confirm" class="button button-primary">
							<?php esc_html_e( 'Confirm', 'smt-toolkit' ); ?>
						</button>
						<button type="button" class="button smt-rewards-modal-close">
							<?php esc_html_e( 'Cancel', 'smt-toolkit' ); ?>
						</button>
					</div>
					<span id="smt-rw-adjust-msg" style="display:none;"></span>
				</div>
			</div>
		</div>

		<!-- MODAL: HISTORY -->
		<div id="smt-rw-history-modal" class="smt-rewards-modal" hidden>
			<div class="smt-rewards-modal-box smt-rewards-modal-wide">
				<button type="button" class="smt-rewards-modal-close" aria-label="Close">✕</button>
				<h3 id="smt-rw-history-modal-title"><?php esc_html_e( 'Transaction History', 'smt-toolkit' ); ?></h3>
				<div id="smt-rw-history-content">
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Date', 'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Type', 'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Points', 'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Order', 'smt-toolkit' ); ?></th>
								<th><?php esc_html_e( 'Note', 'smt-toolkit' ); ?></th>
							</tr>
						</thead>
						<tbody id="smt-rw-history-tbody"></tbody>
					</table>
					<div id="smt-rw-history-pagination" class="smt-rewards-pagination" style="margin-top:12px;"></div>
				</div>
			</div>
		</div>

		<?php
	}
}
