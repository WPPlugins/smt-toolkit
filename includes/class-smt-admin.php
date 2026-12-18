<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Admin {

    public static function init() {
        add_action('admin_menu',           [__CLASS__, 'menu']);
        add_action('admin_enqueue_scripts',[__CLASS__, 'enqueue_assets']);
    }

    /**
     * Register main WooStore Manager menu + submenu per module
     */
    public static function menu() {

        add_menu_page(
            __('SMT Toolkit', 'smt-toolkit'),
            __('SMT Toolkit', 'smt-toolkit'),
            SMTTOOL_CAPABILITY,
            'smt-toolkit',
            [__CLASS__, 'render_page'],
            'dashicons-admin-tools',
            56
        );

        // First submenu item mirrors the parent (Modules overview)
        add_submenu_page(
            'smt-toolkit',
            __('Modules', 'smt-toolkit'),
            __('Modules', 'smt-toolkit'),
            SMTTOOL_CAPABILITY,
            'smt-toolkit',
            [__CLASS__, 'render_page']
        );

        // One submenu item per enabled module
        $all_modules     = SMTTOOL_Module_Loader::get_modules();
        $enabled_modules = self::get_enabled_modules();

        foreach ( $enabled_modules as $key => $instance ) {
            $title = $all_modules[ $key ]['title'] ?? ucfirst( $key );
            $icon  = $all_modules[ $key ]['icon']  ?? '';

            add_submenu_page(
                'smt-toolkit',
                $title . ' - SMT Toolkit',
                $title,
                SMTTOOL_CAPABILITY,
                'smt-toolkit-' . $key,
                [__CLASS__, 'render_page']
            );
        }
    }

    /**
     * Load admin styles only on WooStore Manager page
     */
    public static function enqueue_assets($hook) {

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset($_GET['page']) ? sanitize_key($_GET['page']) : '';

		// Accept both main page and submenu pages (smt-toolkit-{key})
		if ( $page !== 'smt-toolkit' && ! str_starts_with( $page, 'smt-toolkit-' ) ) {
			return;
		}
		
		wp_enqueue_style(
            'smttool-admin',
            SMTTOOL_URL . 'assets/css/admin.css',
            [],
            SMTTOOL_VERSION
        );
		wp_enqueue_script(
            'smttool-admin',
            SMTTOOL_URL . 'assets/js/admin.js',
            ['jquery'],
            SMTTOOL_VERSION,
            true
        );

		// Detect tab from ?tab= or from submenu page slug
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';
		if ( ! $tab && str_starts_with( $page, 'smt-toolkit-' ) ) {
			$tab = substr( $page, strlen( 'smt-toolkit-' ) );
		}
		// Main page without tab -> modules tab assets
		if ( ! $tab ) {
			$tab = $page === 'smt-toolkit' ? 'modules' : self::get_default_tab( self::get_enabled_modules() );
		}
		self::enqueue_tab_assets( $tab );
    }
	
	private static function enqueue_tab_assets($tab) {

		switch ($tab) {

			case 'product_feeds':
				if ( ! function_exists( 'WC' ) || ! SMTTOOL_Module_Loader::is_enabled( 'product_feeds' ) ) break;
				wp_enqueue_style( 'smttool-feed-select', WC()->plugin_url() . '/assets/css/select2.css', [], WC_VERSION );
				wp_enqueue_script( 'smttool-product-feeds', SMTTOOL_URL . 'includes/modules/product-feeds/admin.js', [ 'wc-enhanced-select' ], SMTTOOL_VERSION, true );
				break;

			case 'modules':
				wp_localize_script(
					'smttool-admin',
					'SMTTOOL_Modules_Utils',
					[
						'ajaxurl' => admin_url('admin-ajax.php'),
						'nonce'   => wp_create_nonce('smttool_toggle_module'),
						'labels'  => [
							'enabled'  => __('Enabled', 'smt-toolkit'),
							'disabled' => __('Disabled', 'smt-toolkit'),
							'open'     => __('Open module', 'smt-toolkit'),
							'enabled_notice' => __('Module enabled', 'smt-toolkit'),
							'disabled_notice' => __('Module disabled', 'smt-toolkit'),
							'update_error' => __('Error updating module', 'smt-toolkit'),
							'network_error' => __('Network error', 'smt-toolkit'),
						],
					]
				);
				break;
			
			case 'translit':
				wp_enqueue_style(
					'smttool-translit-css',
					SMTTOOL_URL . 'includes/modules/transliteration/assets/css/translit-admin.css',
					['smttool-admin'],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-translit-js',
					SMTTOOL_URL . 'includes/modules/transliteration/assets/js/translit-admin.js',
					['jquery', 'smttool-admin'],
					SMTTOOL_VERSION,
					true
				);
				
				wp_localize_script('smttool-translit-js', 'smttool_translit_ajax', [
					'ajaxurl' => admin_url('admin-ajax.php'),
					'nonce'   => wp_create_nonce('smttool_translit_nonce'),
					'i18n'    => [
						'confirm_convert'  => __( 'Run bulk slug & filename conversion? A database backup is recommended.', 'smt-toolkit' ),
						'confirm_rollback' => __( 'Restore ALL slugs and filenames from the last CSV backup?', 'smt-toolkit' ),
						'request_failed'   => __( 'Request failed. Please try again.', 'smt-toolkit' ),
						'ajax_error'       => __( 'AJAX error. Please try again.', 'smt-toolkit' ),
					],
				]);
				break;

			case 'discounts':
				wp_enqueue_style(
					'smttool-discounts-css',
					SMTTOOL_URL . 'includes/modules/discounts/assets/css/discounts-admin.css',
					['smttool-admin'],
					SMTTOOL_VERSION
				);

				wp_enqueue_script('jquery-ui-autocomplete');
				wp_enqueue_style('jquery-ui-autocomplete');
				wp_enqueue_script(
					'smttool-discounts-js',
					SMTTOOL_URL . 'includes/modules/discounts/assets/js/discounts-admin.js',
					['jquery', 'smttool-admin'],
					filemtime( SMTTOOL_PATH . 'includes/modules/discounts/assets/js/discounts-admin.js' ),
					true
				);
				
				wp_localize_script('smttool-discounts-js', 'SMTTOOL_DISCOUNTS', [
					'ajax_url' => admin_url('admin-ajax.php'),
					'nonce'    => wp_create_nonce('smttool_discounts_nonce'),
					'i18n'     => [
						'delete_confirm'       => __( 'Delete this profile?',       'smt-toolkit' ),
						'confirm_delete_promo' => __( 'Delete this promo profile?', 'smt-toolkit' ),
						'error_generic'        => __( 'Error processing request.',  'smt-toolkit' ),
						'save_error'           => __( 'Error. Please try again.',   'smt-toolkit' ),
						'search'               => __( 'Type to search...',          'smt-toolkit' ),
						'price'                => __( 'Price',                      'smt-toolkit' ),
						'level_name'           => __( 'e.g. Silver',               'smt-toolkit' ),
						'save_levels'          => __( 'Save Levels',               'smt-toolkit' ),
						'saved'                => __( 'Saved!',                    'smt-toolkit' ),
						'any_role'             => __( 'Any role',                  'smt-toolkit' ),
					],
					'currency' => function_exists('get_woocommerce_currency_symbol')
						? get_woocommerce_currency_symbol()
						: '$',
					'roles'    => wp_roles()->get_names(),
				]);
				break;
				
			case 'store_settings':
				wp_enqueue_style(
					'smttool-store-settings-admin',
					SMTTOOL_URL . 'includes/modules/store-settings/assets/css/store-settings-admin.css',
					['smttool-admin'],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-store-settings-admin',
					SMTTOOL_URL . 'includes/modules/store-settings/assets/js/store-settings-admin.js',
					['smttool-admin'],
					SMTTOOL_VERSION,
					true
				);

				wp_localize_script(
					'smttool-store-settings-admin',
					'SMTTOOL_STORE_SETTINGS',
					[
						'ajax' => [
							'url'   => admin_url('admin-ajax.php'),
							'nonce' => wp_create_nonce('smttool_store_settings_nonce'),
						],
						'i18n' => [
							'settings_saved'        => __( 'Settings saved.', 'smt-toolkit' ),
							'save_failed'           => __( 'Save failed.', 'smt-toolkit' ),
							'scan_failed'           => __( 'Scan failed.', 'smt-toolkit' ),
							'no_assets'             => __( 'No assets detected.', 'smt-toolkit' ),
							'inline_note'           => __( 'inline (cannot be dequeued)', 'smt-toolkit' ),
							'checkout_reset_failed' => __( 'Failed to reset checkout fields.', 'smt-toolkit' ),
							'select_value'          => __( '- Select value -', 'smt-toolkit' ),
						],
					]
				);

				wp_localize_script(
					'smttool-store-settings-admin',
					'SMTTOOL_CF_I18N',
					[
						'delete_confirm' => __( 'Delete this field? All product values will also be deleted.', 'smt-toolkit' ),
						'no_fields'      => __( 'No custom fields defined yet.', 'smt-toolkit' ),
						'label_required' => __( 'Label is required.', 'smt-toolkit' ),
						'key_required'   => __( 'Key is required.', 'smt-toolkit' ),
						'key_exists'     => __( 'A field with this key already exists.', 'smt-toolkit' ),
						'saved'          => __( 'Saved!', 'smt-toolkit' ),
						'error'          => __( 'An error occurred.', 'smt-toolkit' ),
						'edit'           => __( 'Edit label', 'smt-toolkit' ),
						'delete_btn'     => __( 'Delete', 'smt-toolkit' ),
					]
				);
				break;

			case 'gdi':
				wp_enqueue_style(
					'smttool-gdi-css',
					SMTTOOL_URL . 'includes/modules/google-drive-importer/assets/css/gdi-admin.css',
					['smttool-admin'],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-gdi-js',
					SMTTOOL_URL . 'includes/modules/google-drive-importer/assets/js/gdi-admin.js',
					['jquery', 'smttool-admin'],
					SMTTOOL_VERSION,
					true
				);

				wp_localize_script('smttool-gdi-js', 'smttool_gdi_ajax', [
					'ajaxurl'    => admin_url('admin-ajax.php'),
					'nonce_run'  => wp_create_nonce('smttool_gdi_run'),
					'nonce_save' => wp_create_nonce('smttool_gdi_save'),
					'i18n'     => [
						'starting'          => __( 'Starting...', 'smt-toolkit' ),
						'loading_profiles'  => __( 'Loading profiles...', 'smt-toolkit' ),
						'loading_log'       => __( 'Loading log...', 'smt-toolkit' ),
						'import_finished'   => __( 'Import completed!', 'smt-toolkit' ),
						'import_warnings'   => __( 'Import completed with errors. See the log for details.', 'smt-toolkit' ),
						/* translators: 1: successful rows, 2: skipped rows, 3: failed rows. */
						'import_counts'     => __( 'Successful: %1$d, skipped: %2$d, failed: %3$d.', 'smt-toolkit' ),
						'import_error'      => __( 'Error during import (see log)', 'smt-toolkit' ),
						'profile_error'     => __( 'Error loading profile', 'smt-toolkit' ),
						'save_error'        => __( 'Error saving profile', 'smt-toolkit' ),
						'delete_confirm'    => __( 'Delete this profile?', 'smt-toolkit' ),
						'delete_error'      => __( 'Error deleting profile', 'smt-toolkit' ),
						'start_error'       => __( 'Error starting import', 'smt-toolkit' ),
						'new_profile'       => __( 'New Profile', 'smt-toolkit' ),
						'edit_profile'      => __( 'Edit Profile', 'smt-toolkit' ),
						/* translators: 1: current, 2: total */
						'processed' 		=> __( 'Processed %1$d of %2$d', 'smt-toolkit' ),
						'running' 			=> __( 'Running...', 'smt-toolkit' ),
					],
				]);
				break;
				
			case 'ajax_archive':

				wp_enqueue_style(
					'smttool-ajax-archive-admin',
					SMTTOOL_URL . 'includes/modules/ajax-archive/assets/css/ajax-archive-admin.css',
					['smttool-admin'],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-ajax-archive-admin',
					SMTTOOL_URL . 'includes/modules/ajax-archive/assets/js/ajax-archive-admin.js',
					['smttool-admin'],
					SMTTOOL_VERSION,
					true
				);

				wp_localize_script(
					'smttool-ajax-archive-admin',
					'SMTTOOL_AJAX_ARCHIVE',
					[
						'ajax' => [
							'url'   => admin_url( 'admin-ajax.php' ),
							'nonce' => wp_create_nonce( 'smttool_ajax_archive_nonce' ),
						],
						'i18n' => [
							'save_error' => __( 'Error. Please try again.', 'smt-toolkit' ),
						],
					]
				);

				break;
				
			case 'svg_registry':

				wp_enqueue_style(
					'smttool-svg-registry-admin',
					SMTTOOL_URL . 'includes/modules/svg-registry/assets/css/svg-registry-admin.css',
					['smttool-admin'],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-svg-registry-admin',
					SMTTOOL_URL . 'includes/modules/svg-registry/assets/js/svg-registry-admin.js',
					['smttool-admin'],
					SMTTOOL_VERSION,
					true
				);

				wp_localize_script(
					'smttool-svg-registry-admin',
					'SMTTOOL_SVG_REGISTRY',
					[
						'ajax' => [
							'url'   => admin_url('admin-ajax.php'),
							'nonce' => wp_create_nonce('smttool_svg_registry_nonce'),
						],
						'i18n' => [
							'duplicate_selectors' => __( 'Duplicate selectors found. Please fix before saving.', 'smt-toolkit' ),
							'confirm_clear'       => __( 'No items to save. Clear all SVG rules?', 'smt-toolkit' ),
							'save_failed'         => __( 'Save failed.', 'smt-toolkit' ),
							'ajax_error'          => __( 'Ajax error.', 'smt-toolkit' ),
							'saved'               => __( 'SVG Registry saved successfully.', 'smt-toolkit' ),
							'remove'              => __( 'Remove', 'smt-toolkit' ),
						],
					]
				);

				break;
				
			case 'role_pricing':

				if ( ! class_exists( 'SMTTOOL_Role_Pricing_Engine' ) ) break;

				wp_enqueue_style(
					'smttool-role-pricing-admin',
					SMTTOOL_URL . 'includes/modules/role-pricing/assets/css/role-pricing-admin.css',
					['smttool-admin'],
					SMTTOOL_VERSION
				);
 
				wp_enqueue_script(
					'smttool-role-pricing-admin',
					SMTTOOL_URL . 'includes/modules/role-pricing/assets/js/role-pricing-admin.js',
					['jquery', 'smttool-admin'],
					SMTTOOL_VERSION,
					true
				);
 
				wp_localize_script(
					'smttool-role-pricing-admin',
					'SMTTOOL_RP',
					[
						'ajaxurl' => admin_url( 'admin-ajax.php' ),
						'nonce'   => wp_create_nonce( 'smttool_rp_nonce' ),
						'configs' => SMTTOOL_Role_Pricing_Engine::get_roles_config(),
						'i18n'    => [
							'saved'          => __( 'Saved!', 'smt-toolkit' ),
							'error'          => __( 'Error saving role.', 'smt-toolkit' ),
							'delete_confirm' => __( 'Delete this role configuration?', 'smt-toolkit' ),
							'no_roles'       => __( 'No roles configured yet.', 'smt-toolkit' ),
							'fixed'          => __( 'Fixed', 'smt-toolkit' ),
							'new_role'       => __( 'New Role', 'smt-toolkit' ),
							'select_role'    => __( 'Please select a WordPress role.', 'smt-toolkit' ),
							'role_created'   => __( 'Role created successfully!', 'smt-toolkit' ),
							'fill_required'  => __( 'Please fill in name and slug.', 'smt-toolkit' ),
							'created_roles'  => __( 'Created Roles', 'smt-toolkit' ),
							'remove'         => __( 'Remove', 'smt-toolkit' ),
						],
					]
				);
 
				break;
				
			case 'social':
 
				wp_enqueue_style(
					'smttool-social-admin',
					SMTTOOL_URL . 'includes/modules/social/assets/css/social-admin.css',
					[],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-social-admin',
					SMTTOOL_URL . 'includes/modules/social/assets/js/social-admin.js',
					[ 'jquery' ],
					SMTTOOL_VERSION,
					true
				);

				wp_localize_script( 'smttool-social-admin', 'SMTTOOL_Social', [
					'ajaxurl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'smttool_social_nonce' ),
					'i18n'    => [
						'saved'       => __( 'Saved',         'smt-toolkit' ),
						'saving'      => __( 'Saving...',     'smt-toolkit' ),
						'error'       => __( 'Error saving.', 'smt-toolkit' ),
						'add_channel' => __( 'Add Channel',   'smt-toolkit' ),
						'remove'      => __( 'Remove',        'smt-toolkit' ),
					],
				] );
 
				break;
				
			case 'newsletter':
 
				// Load WP editor (TinyMCE) dependencies
				wp_enqueue_editor();
				wp_enqueue_media();

				wp_enqueue_style(
					'smttool-newsletter-admin',
					SMTTOOL_URL . 'includes/modules/newsletter/assets/css/newsletter-admin.css',
					[],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-newsletter-admin',
					SMTTOOL_URL . 'includes/modules/newsletter/assets/js/newsletter-admin.js',
					[ 'jquery' ],
					SMTTOOL_VERSION,
					true
				);

				$nl_settings = SMTTOOL_Data_Provider::get_newsletter();

				wp_localize_script( 'smttool-newsletter-admin', 'SMTTOOL_NL', [
					'ajaxurl'    => admin_url( 'admin-ajax.php' ),
					'nonce'      => wp_create_nonce( 'smttool_newsletter_nonce' ),
					'editor'     => 'smttool_newsletter_body',
					'rate_limit' => max( 1, absint( $nl_settings['rate_limit'] ?? 50 ) ),
					'i18n'       => [
						'saving'           => __( 'Saving...', 'smt-toolkit' ),
						'saved'            => __( 'Saved', 'smt-toolkit' ),
						'sending'          => __( 'Sending...', 'smt-toolkit' ),
						/* translators: %d: number of users the newsletter was sent to */
						'sent'             => __( 'Sent to %d users', 'smt-toolkit' ),
						/* translators: %d: number of failed emails */
						'failed'           => __( '%d failed', 'smt-toolkit' ),
						/* translators: %d: number of emails queued for later sending */
						'queued'           => __( '%d queued', 'smt-toolkit' ),
						'error'            => __( 'Error.', 'smt-toolkit' ),
						'no_recipients'    => __( 'No recipients selected.', 'smt-toolkit' ),
						'no_results'       => __( 'No results.', 'smt-toolkit' ),
						'searching'        => __( 'Searching...', 'smt-toolkit' ),
						'subject_required' => __( 'Subject is required.', 'smt-toolkit' ),
						'body_required'    => __( 'Body is required.', 'smt-toolkit' ),
						'insert'           => __( 'Insert', 'smt-toolkit' ),
						'products'         => __( 'products', 'smt-toolkit' ),
					],
				] );
 
				break;
				
			case 'wishlist':

				wp_enqueue_style(
					'smttool-wishlist-admin',
					SMTTOOL_URL . 'includes/modules/wishlist/assets/css/wishlist-admin.css',
					[],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-wishlist-admin',
					SMTTOOL_URL . 'includes/modules/wishlist/assets/js/wishlist-admin.js',
					[ 'jquery' ],
					SMTTOOL_VERSION,
					true
				);

				wp_localize_script( 'smttool-wishlist-admin', 'SMTTOOL_WL_ADMIN', [
					'ajaxurl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'smttool_wishlist_admin_nonce' ),
					'i18n'    => [
						'saving' => __( 'Saving...',       'smt-toolkit' ),
						'save'   => __( 'Save Settings', 'smt-toolkit' ),
						'saved'  => __( 'Saved!',        'smt-toolkit' ),
						'error'  => __( 'Error.',        'smt-toolkit' ),
					],
				] );

				break;

			case 'ai_search':

				wp_enqueue_style(
					'smttool-ai-search-admin',
					SMTTOOL_URL . 'includes/modules/ai-search/assets/css/ai-search-admin.css',
					['smttool-admin'],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-ai-search-admin',
					SMTTOOL_URL . 'includes/modules/ai-search/assets/js/ai-search-admin.js',
					['jquery', 'smttool-admin'],
					SMTTOOL_VERSION,
					true
				);

				wp_localize_script( 'smttool-ai-search-admin', 'SMTTOOL_AIS_ADMIN', [
					'ajax_url' => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'smttool_ai_search_nonce' ),
					'i18n'     => [
						'reindex_confirm' => __( 'Clear and re-index all products? This may take a while.', 'smt-toolkit' ),
						'saved'           => __( 'Saved!', 'smt-toolkit' ),
						'error'           => __( 'Error.', 'smt-toolkit' ),
					],
				] );

				break;

			case 'abandon_cart':
 
				wp_enqueue_editor();
				wp_enqueue_media();

				wp_enqueue_style(
					'smttool-abandon-cart-admin',
					SMTTOOL_URL . 'includes/modules/abandon-cart/assets/css/abandon-cart-admin.css',
					[],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-abandon-cart-admin',
					SMTTOOL_URL . 'includes/modules/abandon-cart/assets/js/abandon-cart-admin.js',
					[ 'jquery' ],
					SMTTOOL_VERSION,
					true
				);

				wp_localize_script( 'smttool-abandon-cart-admin', 'SMTTOOL_AC', [
					'ajaxurl'      => admin_url( 'admin-ajax.php' ),
					'nonce'        => wp_create_nonce( 'smttool_abandon_cart_nonce' ),
					'tinymce_conf' => [
						'toolbar1'                => 'formatselect bold italic underline | forecolor | alignleft aligncenter | bullist numlist | link | removeformat',
						'toolbar2'                => '',
						'relative_urls'           => false,
						'remove_script_host'      => false,
						'convert_urls'            => false,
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
					'i18n'         => [
						'saving'         => __( 'Saving...',              'smt-toolkit' ),
						'saved'          => __( 'Saved!',               'smt-toolkit' ),
						'save_error'     => __( 'Save failed.',         'smt-toolkit' ),
						'confirm_remove' => __( 'Remove this reminder?', 'smt-toolkit' ),
						'reminder_label' => __( 'Reminder',             'smt-toolkit' ),
						'after_label'    => __( 'Send after',           'smt-toolkit' ),
						'abandon_label'  => __( 'after abandonment',    'smt-toolkit' ),
						'remove_label'   => __( 'Remove',               'smt-toolkit' ),
						'delete_label'   => __( 'Delete',               'smt-toolkit' ),
						'subject_label'  => __( 'Subject',              'smt-toolkit' ),
						'subject_ph'     => __( 'Email subject...',       'smt-toolkit' ),
						'minutes'        => __( 'minutes',              'smt-toolkit' ),
						'hours'          => __( 'hours',                'smt-toolkit' ),
						'days'           => __( 'days',                 'smt-toolkit' ),
						'loading'        => __( 'Loading...',             'smt-toolkit' ),
						'no_carts'       => __( 'No carts found.',      'smt-toolkit' ),
						'confirm_delete' => __( 'Delete this cart record?', 'smt-toolkit' ),
						'page'           => __( 'Page',                 'smt-toolkit' ),
						'prev'           => __( '<< Prev',               'smt-toolkit' ),
						'next'           => __( 'Next >>',               'smt-toolkit' ),
					],
				] );
 
				break;

			case 'rewards':

				wp_enqueue_style(
					'smttool-rewards-admin',
					SMTTOOL_URL . 'includes/modules/rewards/assets/css/rewards-admin.css',
					[ 'smttool-admin' ],
					SMTTOOL_VERSION
				);

				wp_enqueue_script(
					'smttool-rewards-admin',
					SMTTOOL_URL . 'includes/modules/rewards/assets/js/rewards-admin.js',
					[ 'smttool-admin' ],
					SMTTOOL_VERSION,
					true
				);

				wp_localize_script( 'smttool-rewards-admin', 'SMTTOOL_REWARDS_ADMIN', [
					'rest_url' => rest_url( 'smt/v1/rewards/' ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'i18n'     => [
						'saved'               => __( 'Saved!',                   'smt-toolkit' ),
						'error'               => __( 'An error occurred.',       'smt-toolkit' ),
						'loading'             => __( 'Loading...',                 'smt-toolkit' ),
						'no_users'            => __( 'No enrolled users found.', 'smt-toolkit' ),
						'no_history'          => __( 'No transactions yet.',     'smt-toolkit' ),
						'add'                 => __( 'Add',                      'smt-toolkit' ),
						'remove'              => __( 'Remove',                   'smt-toolkit' ),
						'reset_birthday'      => __( 'Reset birthday',           'smt-toolkit' ),
						'history'             => __( 'History',                  'smt-toolkit' ),
						'add_points_for'      => __( 'Add points for',           'smt-toolkit' ),
						'remove_points_for'   => __( 'Remove points for',        'smt-toolkit' ),
						'history_for'         => __( 'Transaction history:',     'smt-toolkit' ),
						'amount_positive'     => __( 'Amount must be positive.', 'smt-toolkit' ),
						'reset_birthday_confirm' => __( 'Reset birthday for',    'smt-toolkit' ),
						'birthday_reset_done' => __( 'Birthday reset.',          'smt-toolkit' ),
					],
				] );

				break;
		}
	}

    /**
     * Return full module array from loader
     */
    protected static function get_modules() {
        return SMTTOOL_Module_Loader::get_modules();
    }

    /**
     * Return only modules that are enabled (instance exists)
     */
    protected static function get_enabled_modules() {

        $modules = self::get_modules();
        $enabled = [];

        foreach ($modules as $key => $mod) {
            if (($mod['has_settings'] ?? true) && !empty($mod['instance']) && is_object($mod['instance'])) {
                $enabled[$key] = $mod['instance'];
            }
        }

        $ordered = [];
        foreach ( ['discounts', 'newsletter', 'rewards', 'abandon_cart'] as $key ) {
            if ( isset( $enabled[$key] ) ) $ordered[$key] = $enabled[$key];
        }
        return $ordered + $enabled;
    }

    /**
     * Determine which tab is default:
     * - take first module
     * - if no modules - show "Modules" tab
     */
    protected static function get_default_tab($enabled_modules) {

        if (empty($enabled_modules)) {
            return 'modules';
        }

        $keys = array_keys($enabled_modules);
        return $keys[0] ?? 'modules';
    }

    /**
     * Render tab navigation bar
     */
    protected static function render_tabs($enabled_modules, $current_tab) {

       $all_modules = self::get_modules();
	   
	   echo '<div class="smt-tabs">';

        // --- ACTIVE MODULES AS TABS ---
        foreach ($enabled_modules as $id => $instance) {

            $title = $all_modules[$id]['title'] ?? ucfirst($id);

            $class = 'smt-tab';
            if ($id === $current_tab) {
                $class .= ' active';
            }

            $url = admin_url( 'admin.php?page=smt-toolkit-' . $id );

            echo '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '">' .
                 esc_html($title) .
                 '</a>';
        }

        // --- MODULES SETTINGS TAB (ALWAYS LAST) ---
        $modules_class = ($current_tab === 'modules') ? 'smt-tab active' : 'smt-tab';

        $modules_url = admin_url( 'admin.php?page=smt-toolkit' );

        echo '<a class="' . esc_attr($modules_class) . '" href="' . esc_url($modules_url) . '">' . esc_html__('Modules', 'smt-toolkit') . '</a>';

        echo '</div>';
    }

    /**
     * Main WooStore Manager page output
     */
    public static function render_page() {
		
		// Capability check (global for all modules)
		if (!current_user_can(SMTTOOL_CAPABILITY)) {

			echo '<div class="wrap">';
			echo '<div class="notice notice-error"><p>' .
				 esc_html__( 'You do not have permission to access Store Manager Tools.', 'smt-toolkit' ) .
				 '</p></div>';
			echo '</div>';

			return;
		}

        $enabled_modules = self::get_enabled_modules();

		// Detect tab from ?tab= OR from submenu page slug (smt-toolkit-{key})
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_page  = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : 'smt-toolkit';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : '';

		// If accessed via submenu page (smt-toolkit-{key}), extract the key
		if ( ! $requested_tab && str_starts_with( $current_page, 'smt-toolkit-' ) ) {
			$requested_tab = substr( $current_page, strlen( 'smt-toolkit-' ) );
		}

		$allowed_tabs = array_keys($enabled_modules);
		$allowed_tabs[] = 'modules';

		if (!in_array($requested_tab, $allowed_tabs, true)) {
			$requested_tab = '';
		}

		// Main page (smt-toolkit) without tab -> show Modules overview
		// Submenu pages (smt-toolkit-{key}) -> show that module
		if ( ! $requested_tab ) {
			$current_tab = $current_page === 'smt-toolkit'
				? 'modules'
				: self::get_default_tab( $enabled_modules );
		} else {
			$current_tab = $requested_tab;
		}

        ?>
        <div class="smt-wrap">

            <div class="smt-header">
                <h1><?php esc_html_e('Store Manager Tools', 'smt-toolkit'); ?></h1>
                <p class="smt-header-desc">
                    <?php esc_html_e('Centralized management and automation tools for your store.', 'smt-toolkit'); ?>
                </p>
            </div>

            <?php self::render_tabs($enabled_modules, $current_tab); ?>

            <div class="smt-content">
				<?php self::render_tab_content($current_tab, $enabled_modules); ?>
            </div>

        </div>
        <?php
    }
	
	private static function render_tab_content($tab, $modules) {
		// CASE 1 - show MODULE SETTINGS TAB
		if ($tab === 'modules') {
			SMTTOOL_Settings::render_modules_page();
			return;
		}
		// CASE 2 - show ACTIVE MODULE TAB
		$module_instance = $modules[$tab] ?? null;

		if ($module_instance && method_exists($module_instance, 'render_admin')) {
			$module_instance->render_admin();
		} else {
			echo "<div class='smt-error-box'>" .
				 esc_html__('This module is not available.', 'smt-toolkit') .
				 "</div>";
		}
	}
}
