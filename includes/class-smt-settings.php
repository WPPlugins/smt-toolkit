<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Settings {

    public static function init() {
        add_action('wp_ajax_smttool_toggle_module', [__CLASS__, 'ajax_toggle_module']);
    }


    /**
     * Render MODULES tab content
     */
    public static function render_modules_page() {

		$modules_all = SMTTOOL_Module_Loader::get_modules();
		$enabled     = SMTTOOL_Data_Provider::get_modules();

		?>
		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e(
					'This plugin is completely free. If you find it useful and would like to support its further development, you can do so here:',
					'smt-toolkit'
				); ?> 
			<a href="https://ko-fi.com/J3J41RU9NJ"
			   target="_blank"
			   class="button button-secondary">
			   ☕ Support me on Ko-fi
			</a>
			</p>
		</div>
		<div class="smt-modules-wrap">

			<h2><?php esc_html_e('Modules', 'smt-toolkit'); ?></h2>
			<p class="description">
				<?php esc_html_e('Enable or disable modules inside Store Manager Tools.', 'smt-toolkit'); ?>
			</p>

			<div class="smt-modules-grid">
			<?php foreach ($modules_all as $slug => $module):

				$title       = $module['title'];
				$description = $module['description'];
				$icon        = $module['icon'];
				$requires_wc = (($module['requires'] ?? '') === 'woocommerce' &&  !class_exists('WooCommerce'));

				$is_enabled = !empty($enabled[$slug]);
				$has_settings = $module['has_settings'] ?? true;
				$open_url   = admin_url( 'admin.php?page=smt-toolkit-' . $slug );
			?>

				<div class="smt-module-card <?php echo $is_enabled ? 'active' : ''; ?>"
					 data-id="<?php echo esc_attr($slug); ?>" data-has-settings="<?php echo $has_settings ? '1' : '0'; ?>">

					<div class="smt-module-icon">
						<span class="dashicons <?php echo esc_attr($icon); ?>"></span>
					</div>

					<h2 class="smt-module-title"><?php echo esc_html($title); ?></h2>
					<p class="smt-module-desc"><?php echo esc_html($description); ?></p>
					<?php if ($requires_wc): ?>
						<span class="smt-module-note">
							<?php esc_html_e('Requires WooCommerce', 'smt-toolkit'); ?>
						</span>
					<?php endif; ?>

					<div class="smt-module-controls">

						<label class="smt-toggle">
							<input type="checkbox"
								   class="smt-module-toggle"
								   <?php checked($is_enabled); ?>
								   <?php disabled($requires_wc); ?>>
							<span></span>
						</label>

						<span class="smt-module-status">
							<?php
							if ($requires_wc) {
								esc_html_e('Unavailable', 'smt-toolkit');
							} else {
								echo $is_enabled
									? esc_html__('Enabled', 'smt-toolkit')
									: esc_html__('Disabled', 'smt-toolkit');
							}
							?>
						</span>

						<?php if ($is_enabled && $has_settings): ?>
							<a href="<?php echo esc_url($open_url); ?>" class="button smt-open-btn">
								<?php esc_html_e('Open module', 'smt-toolkit'); ?>
							</a>
						<?php endif; ?>

					</div>

				</div>

			<?php endforeach; ?>
			</div>

		</div>
		<?php
	}

    /**
     * AJAX: toggle module ON/OFF
     */
    public static function ajax_toggle_module() {

		check_ajax_referer('smttool_toggle_module', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => 'Permission denied']);
			return;
		}

		$module = sanitize_key($_POST['module'] ?? '');
		$enable = absint($_POST['enable'] ?? 0);

		if (!$module) {
			wp_send_json_error(['message' => 'Invalid module']);
			return;
		}

		$modules_all = SMTTOOL_Module_Loader::get_modules();

		if ( ! isset( $modules_all[ $module ] ) ) {
			wp_send_json_error(['message' => 'Unknown module']);
			return;
		}

		if ( $enable && ( $modules_all[ $module ]['requires'] ?? '' ) === 'woocommerce' && ! class_exists( 'WooCommerce' ) ) {
			wp_send_json_error(['message' => 'Module dependency is missing']);
			return;
		}

		// Serialise concurrent toggles: rapidly flipping several module switches
		// fires parallel AJAX requests, and an unlocked read-modify-write on the
		// shared smttool_modules option would silently revert one of them.
		$lock_acquired = false;
		for ($i = 0; $i < 10; $i++) {
			if (add_option('smttool_modules_toggle_lock', time(), '', 'no')) {
				$lock_acquired = true;
				break;
			}
			usleep(100000); // 100 ms
		}
		if (!$lock_acquired) {
			$started = (int) get_option('smttool_modules_toggle_lock', 0);
			if ($started && (time() - $started) > MINUTE_IN_SECONDS) {
				delete_option('smttool_modules_toggle_lock'); // stale (holder died)
				$lock_acquired = (bool) add_option('smttool_modules_toggle_lock', time(), '', 'no');
			}
		}
		if (!$lock_acquired) {
			wp_send_json_error(['message' => __('Another change is in progress. Please try again.', 'smt-toolkit')], 409);
			return;
		}

		try {
			$old  = SMTTOOL_Data_Provider::get_modules();
			$mods = $old;

			if ($enable) {
				$mods[$module] = 1;
			} else {
				unset($mods[$module]);
			}

			SMTTOOL_Data_Provider::update_modules($mods);

			foreach ($old as $key => $enabled) {
				if (!empty($enabled) && empty($mods[$key])) {
					do_action('smttool_module_disabled', $key);
				}
			}

			foreach ($mods as $key => $enabled) {
				if (!empty($enabled) && empty($old[$key])) {
					do_action('smttool_module_enabled', $key);
				}
			}
		} finally {
			delete_option('smttool_modules_toggle_lock');
		}

		wp_send_json_success();
	}
}
