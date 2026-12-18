<?php
if ( ! defined('ABSPATH') ) exit;

class SMTTOOL_SVG_Registry_Admin {

	/**
	 * Render module page
	 */
	public static function render_page() {

		$items = SMTTOOL_Data_Provider::get_svg_registry_items();

		if (empty($items)) {
			$items[] = [
				'selector' => '.smttool_badge',
				'svg'      => '',
			];
		}
		?>

		<!-- ==========================
			  HEADER CARD
		=========================== -->
		<div class="smt-card smt-module-header">
			<p class="smt-card-desc">
				<?php esc_html_e(
					'Centralized SVG registry. Attach sanitized SVG backgrounds to CSS selectors used across SMT Toolkit modules.',
					'smt-toolkit'
				); ?>
			</p>
			<p class="smt-card-desc">
				<?php esc_html_e(
					'Tip: a single SVG can be assigned to multiple selectors at once - just separate them with a comma (e.g. ".add-wishlist, .wishlist").',
					'smt-toolkit'
				); ?>
			</p>
		</div>


		<!-- ==========================
			  SVG REGISTRY CARD
		=========================== -->
		<div class="smt-card">

			<div class="smt-card-title">
				<h3><?php esc_html_e('SVG Selectors', 'smt-toolkit'); ?></h3>
			</div>

			<div class="smt-card-body smt-form">

				<form id="smt-svg-registry-form">

					<div id="smt-svg-registry-list">

						<?php foreach ($items as $index => $item) :

							$selector = $item['selector'] ?? '';
							$svg      = $item['svg'] ?? '';
							?>

							<div class="smt-svg-item">

								<!-- Top Row -->
								<div class="smt-svg-row smt-svg-row-top">

									<div class="smt-svg-col smt-svg-col-selector">
										<input
											type="text"
											name="items[<?php echo esc_attr($index); ?>][selector]"
											value="<?php echo esc_attr($selector); ?>"
											class="smt-svg-selector"
											placeholder=".smttool_badge, .add-wishlist (comma-separated allowed)"
										>
									</div>

									<div class="smt-svg-col smt-svg-col-preview">
										<div class="smt-svg-preview"></div>
									</div>

									<div class="smt-svg-col smt-svg-col-remove">
										<button type="button" class="smt-remove-svg-item">
											<?php esc_html_e('Remove', 'smt-toolkit'); ?>
										</button>
									</div>

								</div>

								<!-- Bottom Row -->
								<div class="smt-svg-row smt-svg-row-bottom">

									<textarea
										name="items[<?php echo esc_attr($index); ?>][svg]"
										rows="2"
										class="smt-svg-markup"
										placeholder="<svg viewBox='0 0 100 40'>...</svg>"
									><?php echo esc_textarea($svg); ?></textarea>

								</div>

							</div>

						<?php endforeach; ?>

					</div>

					<div class="smt-svg-actions" style="margin-top:20px;">
						<button type="button" class="button smt-add-svg-item">
							<?php esc_html_e('Add Custom Selector', 'smt-toolkit'); ?>
						</button>
					</div>

					<div style="margin-top:30px;">
						<button type="submit" class="button button-primary" id="smt-svg-registry-save">
							<span class="smt-save-text"><?php esc_html_e('Save SVG Registry', 'smt-toolkit'); ?></span>
							<span class="smt-save-spinner" style="display:none;"></span>
						</button>
					</div>

				</form>

			</div>
		</div>

		<?php
	}
}