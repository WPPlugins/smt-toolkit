<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Translit_Admin {

    public static function render_page() {

        // Read options (with backward compatibility)

        $custom = SMTTOOL_Data_Provider::get_translit_custom_table();

        if (is_array($custom) && !empty($custom)) {

			$json = wp_json_encode($custom, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

		} else {

			$json = "{\n  \"#\": \"no\",\n  \"№\": \"no\"\n}";
		}
			
		$data = SMTTOOL_Data_Provider::get_option( 'smttool_translit_last_file' );
		$has_rollback = is_array($data) && !empty($data['file_path']) && file_exists($data['file_path']);
		$keep_underscore = SMTTOOL_Data_Provider::get_translit_keep_underscore();
        ?>

        <!-- HEADER CARD -->
        <div class="smt-card smt-module-header">
            <p class="smt-card-desc">
                <?php esc_html_e('Automatic URL (slug) and filename transliteration for Non-Latin characters. Supports custom rules, testing, and bulk conversion.', 'smt-toolkit'); ?>
            </p>
        </div>

        <!-- CUSTOM RULES SETTINGS -->
        <div class="smt-card">
            <div class="smt-card-title">
                <h3><?php esc_html_e('Custom Transliteration Rules', 'smt-toolkit'); ?></h3>
            </div>

            <p>
                <?php esc_html_e('Enter a JSON object in the form ', 'smt-toolkit'); ?>
                <code>{"char": "replacement"}</code>.
                <?php esc_html_e('These rules override the default conversion table.', 'smt-toolkit'); ?>
            </p>

            <form id="smt-translit-settings-form">
                <textarea id="smt-translit-rules" name="rules" rows="10" style="width:100%; font-family:monospace;"><?php echo esc_textarea($json); ?></textarea>

                <p class="description">
                    <?php esc_html_e('Example:', 'smt-toolkit'); ?>
                    <code>{"є": "ie", "ю": "iu", "я": "ia", "№": "no"}</code>
                </p>
				
				<p>
					<label>
						<input
							type="checkbox"
							id="smt-translit-keep-underscore"
							<?php checked($keep_underscore); ?>
						>
						<?php esc_html_e('Keep "_" (underscore) in existing slugs', 'smt-toolkit'); ?>
					</label>
				</p>

				<p class="description">
					<?php esc_html_e(
						'If enabled, existing underscores "_" will be preserved and not converted to dashes "-" during bulk transliteration.',
						'smt-toolkit'
					); ?>
				</p>

                <p>
                    <button type="submit" class="button button-primary">
                        <?php esc_html_e('Save Settings', 'smt-toolkit'); ?>
                    </button>
                    <span id="smt-translit-save-status" style="margin-left:10px;font-size:13px;font-weight:600;"></span>
                </p>
            </form>
        </div>

        <!-- TEST AREA -->
        <div class="smt-card">
            <div class="smt-card-title">
                <h3><?php esc_html_e('Transliteration Test', 'smt-toolkit'); ?></h3>
            </div>

            <div class="smt-translit-test">
                <p>
                    <label><?php esc_html_e('Original text:', 'smt-toolkit'); ?></label><br>
                    <input type="text" id="smt-translit-test-input" style="width:100%;" placeholder="Маска для волосся №1">
                </p>

                <p>
                    <button class="button" id="smt-translit-test-btn">
                        <?php esc_html_e('Transliterate', 'smt-toolkit'); ?>
                    </button>
                </p>

                <p>
                    <label><?php esc_html_e('Result (slug):', 'smt-toolkit'); ?></label><br>
                    <code id="smt-translit-test-output">-</code>
                </p>
            </div>
        </div>

        <!-- BULK CONVERSION -->
        <div class="smt-card">
            <div class="smt-card-title">
                <h3><?php esc_html_e('Bulk Conversion of Existing Non-Latin URLs', 'smt-toolkit'); ?></h3>
            </div>

            <p><?php esc_html_e('This operation will:', 'smt-toolkit'); ?></p>
            <ul>
                <li>🔁 <?php esc_html_e('Regenerate slugs for all posts using current rules.', 'smt-toolkit'); ?></li>
                <li>🔁 <?php esc_html_e('Update slugs for terms (categories & tags).', 'smt-toolkit'); ?></li>
                <li>💾 <?php esc_html_e('Save old and new slugs into a downloadable CSV file.', 'smt-toolkit'); ?></li>
            </ul>

            <p><strong><?php esc_html_e('Recommended: create a database backup before running this operation.', 'smt-toolkit'); ?></strong></p>

            <p>
                <button class="button button-secondary" id="smt-translit-convert-btn">
                    <?php esc_html_e('Start Bulk Conversion', 'smt-toolkit'); ?>
                </button>

                <button class="button" id="smt-translit-rollback-btn" <?php disabled(!$has_rollback); ?> >
					<?php esc_html_e('Rollback from CSV', 'smt-toolkit'); ?>
				</button>

                <span id="smt-translit-convert-status" style="margin-left:10px;">
				<?php if ($has_rollback) : ?>
						 <a href="<?php echo esc_url(SMTTOOL_Translit_Ajax::journal_url()); ?>" target="_blank" rel="noopener noreferrer" download>
							<?php esc_html_e('Download last transliteration CSV', 'smt-toolkit'); ?>
						</a>
				<?php endif; ?>
				</span>
            </p>
			<p class="description">
				⚠️ <?php esc_html_e(
					'Only slugs and filenames are changed. URLs inside post content, meta fields, and custom links are NOT modified.',
					'smt-toolkit'
				); ?>
			</p>
        </div>

        <?php
    }
}
