<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Newsletter_Admin {

	public static function render_page(): void {

		$s = SMTTOOL_Data_Provider::get_newsletter();

		$logo_url     = $s['logo_url']     ?? '';
		$from_name    = $s['from_name']    ?? get_bloginfo( 'name' );
		$from_address = $s['from_address'] ?? get_option( 'admin_email' );
		$footer       = $s['footer']       ?? '';
		$rate_limit   = absint( $s['rate_limit'] ?? 50 );
		$rate_limit   = $rate_limit > 0 ? $rate_limit : 50;

		// All available WP roles
		global $wp_roles;
		$all_roles = $wp_roles->get_names();

		$placeholders = [
			'{{username}}'          => __( 'Username',      'smt-toolkit' ),
			'{{user_display_name}}' => __( 'Display name',  'smt-toolkit' ),
			'{{user_first_name}}'   => __( 'First name',    'smt-toolkit' ),
			'{{user_last_name}}'    => __( 'Last name',     'smt-toolkit' ),
			'{{user_email}}'        => __( 'Email',         'smt-toolkit' ),
			'{{unsubscribe}}'       => __( 'Unsubscribe link', 'smt-toolkit' ),
			'{{site_name}}'         => __( 'Site name',     'smt-toolkit' ),
			'{{site_url}}'          => __( 'Site URL',      'smt-toolkit' ),
			'{{date}}'              => __( 'Today\'s date', 'smt-toolkit' ),
			'{{current_year}}'      => __( 'Current year',  'smt-toolkit' ),
			'{{from_name}}'         => __( 'Sender name',   'smt-toolkit' ),
		];
		?>

		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e( 'Compose and send HTML newsletters to your customers by role or individually. All registered users are subscribed by default.', 'smt-toolkit' ); ?>
			</p>
		</div>

		<!-- ============================================================
		     SETTINGS CARD
		     ============================================================ -->
		<div class="smt-card smt-nl-settings-card">
			<div class="smt-card-title">
				<h3><?php esc_html_e( 'Email Settings', 'smt-toolkit' ); ?></h3>
			</div>
			<div class="smt-card-body smt-form">
				<div class="smt-nl-settings-grid">

					<div class="smt-field smt-field-inline">
						<label for="smttool_nl_logo_url"><?php esc_html_e( 'Logo URL', 'smt-toolkit' ); ?></label>
						<input type="url" id="smttool_nl_logo_url" class="regular-text" value="<?php echo esc_attr( $logo_url ); ?>" placeholder="https://...">
					</div>

					<div class="smt-field smt-field-inline">
						<label for="smttool_nl_from_name"><?php esc_html_e( 'From / Reply-To Name', 'smt-toolkit' ); ?></label>
						<input type="text" id="smttool_nl_from_name" class="regular-text" value="<?php echo esc_attr( $from_name ); ?>">
					</div>

					<div class="smt-field smt-field-inline">
						<label for="smttool_nl_from_address"><?php esc_html_e( 'From / Reply-To Address', 'smt-toolkit' ); ?></label>
						<input type="email" id="smttool_nl_from_address" class="regular-text" value="<?php echo esc_attr( $from_address ); ?>">
					</div>

					<div class="smt-field smt-field-inline">
						<label for="smttool_nl_rate_limit"><?php esc_html_e( 'Max emails per hour', 'smt-toolkit' ); ?></label>
						<input type="number" id="smttool_nl_rate_limit" class="small-text" min="1" max="10000" value="<?php echo esc_attr( $rate_limit ); ?>">
						<span class="description"><?php esc_html_e( 'Emails are sent in hourly batches of this size; remaining recipients stay queued.', 'smt-toolkit' ); ?></span>
					</div>

					<div class="smt-field smt-field-inline smt-field-footer">
						<label for="smttool_nl_footer"><?php esc_html_e( 'Email Footer', 'smt-toolkit' ); ?></label>
						<textarea id="smttool_nl_footer" class="large-text" rows="2"><?php echo esc_textarea( $footer ); ?></textarea>
					</div>

				</div>
				<div class="smt-actions">
					<button type="button" class="button button-secondary smt-nl-save-settings">
						<?php esc_html_e( 'Save Settings', 'smt-toolkit' ); ?>
					</button>
					<span class="smt-save-feedback"></span>
				</div>
			</div>
		</div>

		<!-- ============================================================
		     COMPOSE CARD
		     ============================================================ -->
		<div class="smt-card smt-nl-compose-card">
			<div class="smt-card-title">
				<h3><?php esc_html_e( 'Compose', 'smt-toolkit' ); ?></h3>
			</div>
			<div class="smt-card-body">

				<!-- Subject -->
				<div class="smt-nl-subject-row">
					<label for="smttool_nl_subject"><strong><?php esc_html_e( 'Subject', 'smt-toolkit' ); ?></strong></label>
					<input
						type="text"
						id="smttool_nl_subject"
						class="large-text"
						placeholder="<?php esc_attr_e( 'Email subject...', 'smt-toolkit' ); ?>"
					>
				</div>

				<!-- Placeholders toolbar -->
				<div class="smt-nl-toolbar">
					<span class="smt-nl-toolbar-label"><?php esc_html_e( 'Insert:', 'smt-toolkit' ); ?></span>
					<div class="smt-nl-placeholders">
						<?php foreach ( $placeholders as $tag => $label ) : ?>
						<button
							type="button"
							class="smt-nl-ph-btn"
							data-placeholder="<?php echo esc_attr( $tag ); ?>"
							title="<?php echo esc_attr( $tag ); ?>"
						><?php echo esc_html( $label ); ?></button>
						<?php endforeach; ?>
					</div>
					<div class="smt-nl-insert-btns">
						<div class="smt-nl-search-wrap" data-type="product">
							<button type="button" class="button smt-nl-insert-trigger" data-type="product">
								&#128722; <?php esc_html_e( 'Insert Product', 'smt-toolkit' ); ?>
							</button>
							<div class="smt-nl-search-popover" style="display:none">
								<input type="text" class="smt-nl-search-input" placeholder="<?php esc_attr_e( 'Search products...', 'smt-toolkit' ); ?>">
								<ul class="smt-nl-search-results"></ul>
							</div>
						</div>
						<div class="smt-nl-search-wrap" data-type="category">
							<button type="button" class="button smt-nl-insert-trigger" data-type="category">
								&#128194; <?php esc_html_e( 'Insert Category', 'smt-toolkit' ); ?>
							</button>
							<div class="smt-nl-search-popover" style="display:none">
								<input type="text" class="smt-nl-search-input" placeholder="<?php esc_attr_e( 'Search categories...', 'smt-toolkit' ); ?>">
								<ul class="smt-nl-search-results"></ul>
							</div>
						</div>
					</div>
				</div>

				<!-- WP Rich Text Editor -->
				<div class="smt-nl-editor-wrap">
					<?php
					wp_editor( '', 'smttool_newsletter_body', [
						'textarea_name' => 'smttool_newsletter_body',
						'media_buttons' => true,
						'textarea_rows' => 22,
						'editor_class'  => 'smt-newsletter-editor',
						'tinymce'       => [
							'toolbar1'              => 'formatselect bold italic underline strikethrough | forecolor backcolor | alignleft aligncenter alignright | bullist numlist | link unlink | image | hr | removeformat',
							'toolbar2'              => '',
							// Preserve absolute URLs - critical so image src stays intact in email
							'relative_urls'         => false,
							'remove_script_host'    => false,
							'convert_urls'          => false,
							// Allow email-safe table/image markup from product/category blocks
							'extended_valid_elements' =>
								'img[src|alt|title|width|height|style|class|border],'
								. 'table[width|cellpadding|cellspacing|style|border|align|bgcolor],'
								. 'tbody[*],tr[*],'
								. 'td[width|height|style|valign|align|colspan|rowspan|bgcolor],'
								. 'a[href|style|target|rel|name|title],'
								. 'div[style|class],span[style|class],'
								. 'h1[style],h2[style],h3[style],h4[style],'
								. 'p[style|class],strong[style],em[style]',
						],
					] );
					?>
				</div>

			</div>
		</div>

		<!-- ============================================================
		     RECIPIENTS CARD
		     ============================================================ -->
		<div class="smt-card smt-nl-recipients-card">
			<div class="smt-card-title">
				<h3><?php esc_html_e( 'Recipients', 'smt-toolkit' ); ?></h3>
			</div>
			<div class="smt-card-body smt-form">

				<!-- Type toggle -->
				<div class="smt-nl-type-toggle">
					<label class="smt-nl-type-opt">
						<input type="radio" name="smttool_nl_recipient_type" value="role" checked>
						<?php esc_html_e( 'By role', 'smt-toolkit' ); ?>
					</label>
					<label class="smt-nl-type-opt">
						<input type="radio" name="smttool_nl_recipient_type" value="individual">
						<?php esc_html_e( 'Individual users', 'smt-toolkit' ); ?>
					</label>
				</div>

				<!-- By role -->
				<div id="smt-nl-by-role">
					<div class="smt-nl-roles-grid">
						<?php foreach ( $all_roles as $role_key => $role_name ) : ?>
						<label class="smt-nl-role-cb">
							<input type="checkbox" name="smttool_nl_role[]" value="<?php echo esc_attr( $role_key ); ?>">
							<?php echo esc_html( translate_user_role( $role_name ) ); ?>
						</label>
						<?php endforeach; ?>
					</div>
				</div>

				<!-- Individual -->
				<div id="smt-nl-individual" style="display:none">
					<div class="smt-nl-user-search-wrap">
						<input
							type="text"
							id="smt-nl-user-search"
							class="regular-text"
							placeholder="<?php esc_attr_e( 'Search by name or email...', 'smt-toolkit' ); ?>"
						>
						<ul id="smt-nl-user-results" class="smt-nl-search-results" style="display:none"></ul>
					</div>
					<div id="smt-nl-selected-users" class="smt-nl-selected-users"></div>
				</div>

				<!-- Subscribed-only filter -->
				<div class="smt-nl-subscribed-row">
					<label>
						<input type="checkbox" id="smttool_nl_subscribed_only" checked>
						<?php esc_html_e( 'Send only to subscribed users (recommended)', 'smt-toolkit' ); ?>
					</label>
				</div>

			</div>
		</div>

		<!-- ============================================================
		     SEND BAR
		     ============================================================ -->
		<div class="smt-card smt-nl-send-bar">
			<div class="smt-card-body">
				<div class="smt-nl-send-row">
					<button type="button" id="smt-nl-send" class="button button-primary smt-nl-send-btn">
						&#9993; <?php esc_html_e( 'Send Newsletter', 'smt-toolkit' ); ?>
					</button>
					<span id="smt-nl-send-status" class="smt-nl-send-status"></span>
				</div>
			</div>
		</div>

		<?php
	}
}
