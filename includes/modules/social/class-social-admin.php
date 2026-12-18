<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Social_Admin {

	public static function render_page(): void {

		$s = SMTTOOL_Data_Provider::get_social();

		$ps  = $s['post_share']   ?? [];
		$ss  = $s['social_share'] ?? [];
		$sl  = $s['social_login'] ?? [];
		$ig  = $s['instagram']    ?? [];
		$cta = $s['cta']          ?? [];

		$ps_enabled = $ps['enabled'] ?? [];
		$ss_enabled = $ss['enabled'] ?? [];
		$sl_enabled = $sl['enabled'] ?? [];

		?>
		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e( 'Configure automatic post sharing, social share buttons, social login, Instagram feed widget and floating CTA channels.', 'smt-toolkit' ); ?>
			</p>
		</div>

		<div class="smt-settings-layout">

			<!-- LEFT NAV -->
			<div class="smt-settings-nav smt-card">
				<ul>
					<li><a href="#" data-tab="post_share"><?php esc_html_e( 'Post Share', 'smt-toolkit' ); ?></a></li>
					<li><a href="#" data-tab="social_share"><?php esc_html_e( 'Social Share', 'smt-toolkit' ); ?></a></li>
					<li><a href="#" data-tab="social_login"><?php esc_html_e( 'Social Login', 'smt-toolkit' ); ?></a></li>
					<li><a href="#" data-tab="instagram"><?php esc_html_e( 'Instagram', 'smt-toolkit' ); ?></a></li>
					<li><a href="#" data-tab="cta"><?php esc_html_e( 'CTA', 'smt-toolkit' ); ?></a></li>
				</ul>
			</div>

			<!-- CONTENT -->
			<div class="smt-settings-content">

				<!-- =====================================================
				     TAB: POST SHARE
				     ===================================================== -->
				<div class="smt-card smt-settings-tab" data-tab="post_share">

					<div class="smt-card-title">
						<h3><?php esc_html_e( 'Automatic Post / Product Share', 'smt-toolkit' ); ?></h3>
					</div>
					<div class="smt-card-body smt-form">

						<p class="smt-card-desc">
							<?php esc_html_e( 'Automatically publish posts and products to social networks when they are first published.', 'smt-toolkit' ); ?>
						</p>

						<?php
						$ps_providers = [
							'facebook' => [
								'label'  => 'Facebook',
								'fields' => [
									'app_id'       => __( 'App ID', 'smt-toolkit' ),
									'app_secret'   => __( 'App Secret', 'smt-toolkit' ),
									'page_id'      => __( 'Page ID', 'smt-toolkit' ),
									'access_token' => __( 'Page Access Token', 'smt-toolkit' ),
								],
							],
							'twitter'  => [
								'label'  => 'X / Twitter',
								'fields' => [
									'client_id'     => __( 'Client ID', 'smt-toolkit' ),
									'client_secret' => __( 'Client Secret', 'smt-toolkit' ),
									'access_token'  => __( 'Access Token', 'smt-toolkit' ),
									'refresh_token' => __( 'Refresh Token', 'smt-toolkit' ),
								],
							],
							'threads'  => [
								'label'  => 'Threads',
								'fields' => [
									'user_id'      => __( 'User ID', 'smt-toolkit' ),
									'access_token' => __( 'Access Token', 'smt-toolkit' ),
								],
							],
							'linkedin' => [
								'label'  => 'LinkedIn',
								'fields' => [
									'client_id'     => __( 'Client ID', 'smt-toolkit' ),
									'client_secret' => __( 'Client Secret', 'smt-toolkit' ),
									'access_token' => __( 'Access Token', 'smt-toolkit' ),
									'refresh_token' => __( 'Refresh Token', 'smt-toolkit' ),
									'author_urn'   => __( 'Author URN', 'smt-toolkit' ),
								],
							],
							'tumblr'   => [
								'label'  => 'Tumblr',
								'fields' => [
									'consumer_key'    => __( 'Consumer Key', 'smt-toolkit' ),
									'consumer_secret' => __( 'Consumer Secret', 'smt-toolkit' ),
									'access_token'    => __( 'OAuth2 Access Token', 'smt-toolkit' ),
									'refresh_token'   => __( 'OAuth2 Refresh Token', 'smt-toolkit' ),
									'oauth_token'     => __( 'OAuth Token', 'smt-toolkit' ),
									'oauth_secret'    => __( 'OAuth Secret', 'smt-toolkit' ),
									'blog_name'       => __( 'Blog Name', 'smt-toolkit' ),
								],
							],
							'mastodon' => [
								'label'  => 'Mastodon',
								'fields' => [
									'instance_url' => __( 'Instance URL', 'smt-toolkit' ),
									'access_token' => __( 'Access Token', 'smt-toolkit' ),
								],
							],
						];

						foreach ( $ps_providers as $provider_key => $provider ) :
							$is_enabled = ! empty( $ps_enabled[ $provider_key ] );
							$creds      = $ps[ $provider_key ] ?? [];
						?>
						<div class="smt-social-provider-block">
							<div class="smt-toggle-row">
								<label class="smt-switch">
									<input
										type="checkbox"
										class="smt-ps-toggle"
										data-provider="<?php echo esc_attr( $provider_key ); ?>"
										value="1"
										<?php checked( $is_enabled ); ?>
									>
									<span class="smt-switch-ui"></span>
								</label>
								<div class="smt-toggle-text">
									<span class="smt-toggle-title"><?php echo esc_html( $provider['label'] ); ?></span>
									<?php if ( ! empty( $creds['token_refresh_status'] ) ) : ?>
										<span class="smt-toggle-hint">
											<?php
											printf(
												/* translators: 1: token refresh status, 2: token refresh message. */
												esc_html__( 'Token refresh: %1$s. %2$s', 'smt-toolkit' ),
												esc_html( $creds['token_refresh_status'] ),
												esc_html( $creds['token_refresh_message'] ?? '' )
											);
											?>
										</span>
									<?php endif; ?>
								</div>
							</div>

							<div class="smt-social-credentials<?php echo $is_enabled ? ' smt-visible' : ''; ?>" data-creds="<?php echo esc_attr( $provider_key ); ?>">
								<?php foreach ( $provider['fields'] as $field_key => $field_label ) : ?>
								<div class="smt-field smt-field-inline">
									<label for="smttool_ps_<?php echo esc_attr( $provider_key . '_' . $field_key ); ?>">
										<?php echo esc_html( $field_label ); ?>
									</label>
									<input
										type="<?php echo ( strpos( $field_key, 'token' ) !== false || strpos( $field_key, 'secret' ) !== false ) ? 'password' : 'text'; ?>"
										id="smttool_ps_<?php echo esc_attr( $provider_key . '_' . $field_key ); ?>"
										class="regular-text"
										data-ps-field="<?php echo esc_attr( $provider_key . '.' . $field_key ); ?>"
										value="<?php echo esc_attr( $creds[ $field_key ] ?? '' ); ?>"
										autocomplete="off"
									>
								</div>
								<?php endforeach; ?>
							</div>
						</div>
						<?php endforeach; ?>

						<div class="smt-actions">
							<button type="button" class="button button-primary smt-social-save" data-tab="post_share">
								<?php esc_html_e( 'Save', 'smt-toolkit' ); ?>
							</button>
							<span class="smt-save-feedback"></span>
						</div>

					</div>
				</div>

				<!-- =====================================================
				     TAB: SOCIAL SHARE
				     ===================================================== -->
				<div class="smt-card smt-settings-tab" data-tab="social_share">

					<div class="smt-card-title">
						<h3><?php esc_html_e( 'Social Share Buttons', 'smt-toolkit' ); ?></h3>
					</div>
					<div class="smt-card-body smt-form">

						<p class="smt-card-desc">
							<?php esc_html_e( 'Display a share button on single posts and product pages. Clicking it opens a modal with a post preview and share options. Styling is handled by the theme.', 'smt-toolkit' ); ?>
						</p>

						<?php
						$ss_providers = [
							'facebook'  => 'Facebook',
							'twitter'   => 'X / Twitter',
							'pinterest' => 'Pinterest',
							'viber'     => 'Viber',
							'whatsapp'  => 'WhatsApp',
							'telegram'  => 'Telegram',
						];

						foreach ( $ss_providers as $provider_key => $provider_label ) :
							$is_enabled = ! empty( $ss_enabled[ $provider_key ] );
						?>
						<div class="smt-toggle-row">
							<label class="smt-switch">
								<input
									type="checkbox"
									data-ss-provider="<?php echo esc_attr( $provider_key ); ?>"
									value="1"
									<?php checked( $is_enabled ); ?>
								>
								<span class="smt-switch-ui"></span>
							</label>
							<div class="smt-toggle-text">
								<span class="smt-toggle-title"><?php echo esc_html( $provider_label ); ?></span>
							</div>
						</div>
						<?php endforeach; ?>

						<div class="smt-qv-hook-info">
							<p class="smt-qv-hook-title">
								<?php esc_html_e( 'Shortcode:', 'smt-toolkit' ); ?>
								<code>[smttool_social_share]</code>
							</p>
						</div>

						<div class="smt-actions">
							<button type="button" class="button button-primary smt-social-save" data-tab="social_share">
								<?php esc_html_e( 'Save', 'smt-toolkit' ); ?>
							</button>
							<span class="smt-save-feedback"></span>
						</div>

					</div>
				</div>

				<!-- =====================================================
				     TAB: SOCIAL LOGIN
				     ===================================================== -->
				<div class="smt-card smt-settings-tab" data-tab="social_login">

					<div class="smt-card-title">
						<h3><?php esc_html_e( 'Social Login', 'smt-toolkit' ); ?></h3>
					</div>
					<div class="smt-card-body smt-form">
						<p class="smt-card-desc">
							<?php esc_html_e( 'Display shortcode:', 'smt-toolkit' ); ?>
							<code>[smttool_social_login]</code>
						</p>

						<p class="smt-card-desc">
							<?php esc_html_e( 'Allow customers to log in using their social accounts. Add the callback URL below into each app\'s settings.', 'smt-toolkit' ); ?>
						</p>

						<?php
						$sl_providers = [
							'facebook' => [
								'label'  => 'Facebook',
								'fields' => [
									'app_id'     => __( 'App ID', 'smt-toolkit' ),
									'app_secret' => __( 'App Secret', 'smt-toolkit' ),
								],
							],
							'google'   => [
								'label'  => 'Google',
								'fields' => [
									'client_id'     => __( 'Client ID', 'smt-toolkit' ),
									'client_secret' => __( 'Client Secret', 'smt-toolkit' ),
								],
							],
						];

						foreach ( $sl_providers as $provider_key => $provider ) :
							$is_enabled = ! empty( $sl_enabled[ $provider_key ] );
							$creds      = $sl[ $provider_key ] ?? [];
							$callback   = home_url( '/?smttool_social_login=' . $provider_key );
						?>
						<div class="smt-social-provider-block">
							<div class="smt-toggle-row">
								<label class="smt-switch">
									<input
										type="checkbox"
										class="smt-sl-toggle"
										data-provider="<?php echo esc_attr( $provider_key ); ?>"
										value="1"
										<?php checked( $is_enabled ); ?>
									>
									<span class="smt-switch-ui"></span>
								</label>
								<div class="smt-toggle-text">
									<span class="smt-toggle-title"><?php echo esc_html( $provider['label'] ); ?></span>
									<span class="smt-toggle-hint">
										<?php esc_html_e( 'Callback URL:', 'smt-toolkit' ); ?>
										<code><?php echo esc_html( $callback ); ?></code>
									</span>
								</div>
							</div>

							<div class="smt-social-credentials<?php echo $is_enabled ? ' smt-visible' : ''; ?>" data-creds="<?php echo esc_attr( $provider_key . '_login' ); ?>">
								<?php foreach ( $provider['fields'] as $field_key => $field_label ) : ?>
								<div class="smt-field smt-field-inline">
									<label for="smttool_sl_<?php echo esc_attr( $provider_key . '_' . $field_key ); ?>">
										<?php echo esc_html( $field_label ); ?>
									</label>
									<input
										type="<?php echo ( strpos( $field_key, 'secret' ) !== false ) ? 'password' : 'text'; ?>"
										id="smttool_sl_<?php echo esc_attr( $provider_key . '_' . $field_key ); ?>"
										class="regular-text"
										data-sl-field="<?php echo esc_attr( $provider_key . '.' . $field_key ); ?>"
										value="<?php echo esc_attr( $creds[ $field_key ] ?? '' ); ?>"
										autocomplete="off"
									>
								</div>
								<?php endforeach; ?>
							</div>
						</div>
						<?php endforeach; ?>

						<div class="smt-actions">
							<button type="button" class="button button-primary smt-social-save" data-tab="social_login">
								<?php esc_html_e( 'Save', 'smt-toolkit' ); ?>
							</button>
							<span class="smt-save-feedback"></span>
						</div>

					</div>
				</div>

				<!-- =====================================================
				     TAB: INSTAGRAM
				     ===================================================== -->
				<div class="smt-card smt-settings-tab" data-tab="instagram">

					<div class="smt-card-title">
						<h3><?php esc_html_e( 'Instagram Feed', 'smt-toolkit' ); ?></h3>
					</div>
					<div class="smt-card-body smt-form">
						<p class="smt-card-desc">
							<?php esc_html_e( 'Display your latest Instagram posts via the "SMT Instagram Feed" widget. Instagram uses the Facebook Page Access Token configured in Post Share -> Facebook.', 'smt-toolkit' ); ?>
						</p>

						<div class="smt-field smt-field-inline">
							<label for="smttool_ig_user_id"><?php esc_html_e( 'Instagram Business Account ID', 'smt-toolkit' ); ?></label>
							<input
								type="text"
								id="smttool_ig_user_id"
								class="regular-text"
								value="<?php echo esc_attr( $ig['user_id'] ?? '' ); ?>"
								autocomplete="off"
							>
						</div>

						<div class="smt-field smt-field-inline">
							<label for="smttool_ig_count"><?php esc_html_e( 'Number of photos', 'smt-toolkit' ); ?></label>
							<input
								type="number"
								id="smttool_ig_count"
								class="small-text"
								min="1"
								max="30"
								value="<?php echo esc_attr( $ig['count'] ?? 6 ); ?>"
							>
						</div>

						<div class="smt-toggle-row">
							<label class="smt-switch">
								<input
									type="checkbox"
									id="smttool_ig_show_text"
									value="1"
									<?php checked( ! empty( $ig['show_text'] ) ); ?>
								>
								<span class="smt-switch-ui"></span>
							</label>
							<div class="smt-toggle-text">
								<span class="smt-toggle-title"><?php esc_html_e( 'Show caption text below images', 'smt-toolkit' ); ?></span>
							</div>
						</div>

						<div class="smt-actions">
							<button type="button" class="button button-primary smt-social-save" data-tab="instagram">
								<?php esc_html_e( 'Save', 'smt-toolkit' ); ?>
							</button>
							<span class="smt-save-feedback"></span>
						</div>

					</div>
				</div>

				<!-- =====================================================
				     TAB: CTA
				     ===================================================== -->
				<div class="smt-card smt-settings-tab" data-tab="cta">

					<div class="smt-card-title">
						<h3><?php esc_html_e( 'Floating CTA Channels', 'smt-toolkit' ); ?></h3>
					</div>
					<div class="smt-card-body smt-form">

						<p class="smt-card-desc">
							<?php esc_html_e( 'A floating contact widget shown on all frontend pages. Add as many channels as needed - multiple entries of the same type are supported.', 'smt-toolkit' ); ?>
						</p>
						<p class="smt-card-desc">
							<?php esc_html_e( 'Display shortcode:', 'smt-toolkit' ); ?>
							<code>[smttool_social_cta]</code>
						</p>

						<div class="smt-toggle-row">
							<label class="smt-switch">
								<input
									type="checkbox"
									id="smttool_cta_wp_facebook"
									value="1"
									<?php checked( ! empty( $cta['whatsapp_facebook'] ) ); ?>
								>
								<span class="smt-switch-ui"></span>
							</label>
							<div class="smt-toggle-text">
								<span class="smt-toggle-title"><?php esc_html_e( 'Use WhatsApp from Facebook plugin', 'smt-toolkit' ); ?></span>
								<span class="smt-toggle-hint"><?php esc_html_e( 'When active, routes WhatsApp links through Facebook for WooCommerce plugin if available.', 'smt-toolkit' ); ?></span>
							</div>
						</div>

						<div class="smt-divider"></div>

						<h4><?php esc_html_e( 'Channels', 'smt-toolkit' ); ?></h4>

						<div id="smt-cta-channels">
							<?php
							$channels = $cta['channels'] ?? [];
							foreach ( $channels as $channel ) :
								$ch_type  = esc_attr( $channel['type']  ?? 'phone' );
								$ch_label = esc_attr( $channel['label'] ?? '' );
								$ch_value = esc_attr( $channel['value'] ?? '' );
							?>
							<div class="smt-cta-channel">
								<select class="smt-cta-type">
									<option value="phone"     <?php selected( $ch_type, 'phone' ); ?>><?php esc_html_e( 'Phone', 'smt-toolkit' ); ?></option>
									<option value="email"     <?php selected( $ch_type, 'email' ); ?>><?php esc_html_e( 'Email', 'smt-toolkit' ); ?></option>
									<option value="viber"     <?php selected( $ch_type, 'viber' ); ?>><?php esc_html_e( 'Viber', 'smt-toolkit' ); ?></option>
									<option value="telegram"  <?php selected( $ch_type, 'telegram' ); ?>><?php esc_html_e( 'Telegram', 'smt-toolkit' ); ?></option>
									<option value="whatsapp"  <?php selected( $ch_type, 'whatsapp' ); ?>><?php esc_html_e( 'WhatsApp', 'smt-toolkit' ); ?></option>
									<option value="instagram" <?php selected( $ch_type, 'instagram' ); ?>><?php esc_html_e( 'Instagram', 'smt-toolkit' ); ?></option>
								</select>
								<input type="text" class="smt-cta-label" placeholder="<?php esc_attr_e( 'Label (optional)', 'smt-toolkit' ); ?>" value="<?php echo $ch_label; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already esc_attr'd above ?>">
								<input type="text" class="smt-cta-value" placeholder="<?php esc_attr_e( 'Value', 'smt-toolkit' ); ?>" value="<?php echo $ch_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already esc_attr'd above ?>">
								<button type="button" class="button smt-cta-remove"><?php esc_html_e( 'Remove', 'smt-toolkit' ); ?></button>
							</div>
							<?php endforeach; ?>
						</div>

						<div class="smt-cta-actions">
							<button type="button" class="button" id="smt-cta-add-channel">
								+ <?php esc_html_e( 'Add Channel', 'smt-toolkit' ); ?>
							</button>
						</div>

						<script type="text/template" id="smt-cta-channel-tpl">
							<div class="smt-cta-channel">
								<select class="smt-cta-type">
									<option value="phone"><?php esc_html_e( 'Phone', 'smt-toolkit' ); ?></option>
									<option value="email"><?php esc_html_e( 'Email', 'smt-toolkit' ); ?></option>
									<option value="viber"><?php esc_html_e( 'Viber', 'smt-toolkit' ); ?></option>
									<option value="telegram"><?php esc_html_e( 'Telegram', 'smt-toolkit' ); ?></option>
									<option value="whatsapp"><?php esc_html_e( 'WhatsApp', 'smt-toolkit' ); ?></option>
									<option value="instagram"><?php esc_html_e( 'Instagram', 'smt-toolkit' ); ?></option>
								</select>
								<input type="text" class="smt-cta-label" placeholder="<?php esc_attr_e( 'Label (optional)', 'smt-toolkit' ); ?>">
								<input type="text" class="smt-cta-value" placeholder="<?php esc_attr_e( 'Value', 'smt-toolkit' ); ?>">
								<button type="button" class="button smt-cta-remove"><?php esc_html_e( 'Remove', 'smt-toolkit' ); ?></button>
							</div>
						</script>

						<div class="smt-actions">
							<button type="button" class="button button-primary smt-social-save" data-tab="cta">
								<?php esc_html_e( 'Save', 'smt-toolkit' ); ?>
							</button>
							<span class="smt-save-feedback"></span>
						</div>

					</div>
				</div>

			</div><!-- /.smt-settings-content -->

		</div><!-- /.smt-settings-layout -->
		<?php
	}
}
