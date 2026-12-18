<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * SMTTOOL_Role_Pricing_Product
 *
 * Adds role-price fields to:
 *  - Simple product "General" tab
 *  - Variable product variation rows
 */
class SMTTOOL_Role_Pricing_Product {

	public static function init(): void {

		// Simple products - General tab
		add_action( 'woocommerce_product_options_pricing', [ __CLASS__, 'render_simple_fields' ] );
		add_action( 'woocommerce_process_product_meta',    [ __CLASS__, 'save_simple_fields' ] );

		// Variable products - each variation
		add_action( 'woocommerce_variation_options_pricing',  [ __CLASS__, 'render_variation_fields' ], 10, 3 );
		add_action( 'woocommerce_save_product_variation',     [ __CLASS__, 'save_variation_fields' ], 10, 2 );

		// Bulk edit variations - option inside select
		add_action( 'woocommerce_variable_product_bulk_edit_actions', [ __CLASS__, 'render_bulk_edit_options' ] );
		add_action( 'woocommerce_bulk_edit_variations',               [ __CLASS__, 'save_bulk_variation_prices' ], 10, 4 );

		// CSV import - map custom columns
		add_filter( 'woocommerce_product_import_process_item_data',       [ __CLASS__, 'import_process_item_data' ] );
		add_action( 'woocommerce_product_import_inserted_product_object', [ __CLASS__, 'import_save_role_prices' ], 10, 2 );

		// CSV import - register columns in WC importer mapping UI
		add_filter( 'woocommerce_csv_product_import_mapping_options',     [ __CLASS__, 'import_mapping_options' ] );
		add_filter( 'woocommerce_csv_product_import_mapping_default_columns', [ __CLASS__, 'import_mapping_default_columns' ] );
	}

	/* ---------------------------------------------------------------
	 * SIMPLE PRODUCT
	 * ------------------------------------------------------------- */

	public static function render_simple_fields(): void {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		// Skip if no active profiles at all
		$active = array_filter( $configs, fn( $c ) => ! empty( $c['enabled'] ) );
		if ( empty( $active ) ) {
			return;
		}

		global $post;
		$product_id    = $post->ID;
		$regular_price = (float) get_post_meta( $product_id, '_regular_price', true );

		echo '<div class="options_group smt-rp-product-section">';
		echo '<h4 class="smt-rp-product-heading">' .
			 esc_html__( 'Role-Based Prices', 'smt-toolkit' ) .
			 '</h4>';

		foreach ( $active as $key => $cfg ) {

			$label      = esc_html( $cfg['label'] ?? $key );
			$type       = $cfg['price_type'] ?? 'fixed';
			$meta_key   = SMTTOOL_Role_Pricing_Engine::meta_key( $key );

			if ( $type === 'percent' ) {

				// Read-only: show computed price
				$percent    = (float) ( $cfg['percent_value'] ?? 0 );
				$calc_price = $regular_price > 0
					? round( $regular_price * ( 1 - $percent / 100 ), wc_get_price_decimals() )
					: '';

				woocommerce_wp_text_input( [
					'id'          => 'smttool_rp_' . esc_attr( $key ),
					'label'       => $label . ' ' . esc_html__( 'price', 'smt-toolkit' ),
					'description' => sprintf(
						/* translators: %s: percent value */
						esc_html__( 'Auto-calculated: %s%% off regular price (read-only)', 'smt-toolkit' ),
						esc_html( $percent )
					),
					'desc_tip'    => true,
					'value'       => $calc_price !== '' ? wc_format_localized_price( $calc_price ) : '',
					'data_type'   => 'price',
					'custom_attributes' => [
						'readonly'              => 'readonly',
						'data-smt-rp-readonly'  => '1',
						'data-smt-rp-percent'   => $percent,
					],
				] );

			} else {

				// Editable fixed price
				$saved = SMTTOOL_Role_Pricing_Engine::get_product_price( $product_id, $key );

				woocommerce_wp_text_input( [
					'id'          => 'smttool_rp_' . esc_attr( $key ),
					'label'       => $label . ' ' . esc_html__( 'price', 'smt-toolkit' ),
					'description' => esc_html__( 'Leave empty to use the regular price.', 'smt-toolkit' ),
					'desc_tip'    => true,
					'value'       => $saved !== '' ? wc_format_localized_price( $saved ) : '',
					'data_type'   => 'price',
					'custom_attributes' => [
						'data-smt-rp-key' => esc_attr( $key ),
					],
				] );
			}
		}

		echo '</div>';
	}

	public static function save_simple_fields( int $product_id ): void {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		foreach ( $configs as $key => $cfg ) {

			if ( ( $cfg['price_type'] ?? '' ) !== 'fixed' ) {
				continue;
			}

			$field = 'smttool_rp_' . $key;

			if ( ! isset( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}

			$value = sanitize_text_field( wp_unslash( $_POST[ $field ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

			SMTTOOL_Role_Pricing_Engine::save_product_price( $product_id, $key, $value );
		}
	}

	/* ---------------------------------------------------------------
	 * VARIATION
	 * ------------------------------------------------------------- */

	/**
	 * @param int     $loop          Variation index.
	 * @param array   $variation_data
	 * @param WP_Post $variation
	 */
	public static function render_variation_fields( int $loop, array $variation_data, $variation ): void {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		// Skip if no active profiles at all
		$active = array_filter( $configs, fn( $c ) => ! empty( $c['enabled'] ) );
		if ( empty( $active ) ) {
			return;
		}

		$variation_id  = $variation->ID;
		$regular_price = (float) get_post_meta( $variation_id, '_regular_price', true );

		echo '<div class="smt-rp-variation-section">';
		echo '<p class="smt-rp-variation-heading form-row form-row-full">' .
			 '<strong>' . esc_html__( 'Role-Based Prices', 'smt-toolkit' ) . '</strong>' .
			 '</p>';

		foreach ( $active as $key => $cfg ) {

			$label = esc_html( $cfg['label'] ?? $key );
			$type  = $cfg['price_type'] ?? 'fixed';
			$id    = 'smttool_rp_' . esc_attr( $key ) . '_' . $loop;
			$name  = 'smttool_rp_' . esc_attr( $key ) . '[' . $loop . ']';

			if ( $type === 'percent' ) {

				$percent    = (float) ( $cfg['percent_value'] ?? 0 );
				$calc_price = $regular_price > 0
					? round( $regular_price * ( 1 - $percent / 100 ), wc_get_price_decimals() )
					: '';

				$display = $calc_price !== '' ? wc_format_localized_price( $calc_price ) : '-';

				echo '<p class="form-row form-row-first smt-rp-var-field">';
				echo '<label>' . esc_html( $label ) . ' ' . esc_html__( 'price', 'smt-toolkit' ) . '</label>';
				echo '<input type="text" class="wc_input_price smt-rp-var-price" id="' . esc_attr( $id ) . '"'
					. ' name="' . esc_attr( $name ) . '"'
					. ' value="' . esc_attr( $display ) . '"'
					. ' readonly'
					. ' data-smt-rp-readonly="1"'
					. ' data-smt-rp-percent="' . esc_attr( $percent ) . '"'
					. ' placeholder="' . esc_attr__( 'auto', 'smt-toolkit' ) . '"'
					. '>';
				/* translators: %s: percent value */
				echo '<span class="description">' . sprintf( esc_html__( '%s%% off regular', 'smt-toolkit' ), esc_html( $percent ) ) . '</span>';
				echo '</p>';

			} else {

				$saved = SMTTOOL_Role_Pricing_Engine::get_product_price( $variation_id, $key );

				echo '<p class="form-row form-row-first smt-rp-var-field">';
				echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ' ' . esc_html__( 'price', 'smt-toolkit' ) . '</label>';
				echo '<input type="text" class="wc_input_price smt-rp-var-price" id="' . esc_attr( $id ) . '"'
					. ' name="' . esc_attr( $name ) . '"'
					. ' value="' . esc_attr( $saved !== '' ? wc_format_localized_price( $saved ) : '' ) . '"'
					. ' placeholder="' . esc_attr__( 'Leave empty for regular price', 'smt-toolkit' ) . '"'
					. ' data-smt-rp-key="' . esc_attr( $key ) . '"'
					. '>';
				echo '</p>';
			}
		}

		echo '</div>';
	}

	/**
	 * @param int $variation_id
	 * @param int $loop
	 */
	public static function save_variation_fields( int $variation_id, int $loop ): void {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		foreach ( $configs as $key => $cfg ) {

			if ( ( $cfg['price_type'] ?? '' ) !== 'fixed' ) {
				continue;
			}

			$field = 'smttool_rp_' . $key;

			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! isset( $_POST[ $field ][ $loop ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$value = sanitize_text_field( wp_unslash( $_POST[ $field ][ $loop ] ) );

			SMTTOOL_Role_Pricing_Engine::save_product_price( $variation_id, $key, $value );
		}
	}

	/* ---------------------------------------------------------------
	 * BULK EDIT - OPTIONS (inside <select>)
	 * ------------------------------------------------------------- */

	/**
	 * Renders <option> tags inside the Bulk actions <select>.
	 * Hook: woocommerce_variable_product_bulk_edit_actions
	 */
	public static function render_bulk_edit_options(): void {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		foreach ( $configs as $key => $cfg ) {

			if ( empty( $cfg['enabled'] ) || ( $cfg['price_type'] ?? '' ) !== 'fixed' ) {
				continue;
			}

			$action_id = 'smttool_rp_set_' . $key;
			?>
			<option value="<?php echo esc_attr( $action_id ); ?>">
				<?php
				printf(
					/* translators: %s: role label */
					esc_html__( 'Set %s price', 'smt-toolkit' ),
					esc_html( $cfg['label'] ?? $key )
				);
				?>
			</option>
			<?php
		}
	}

	/**
	 * @param string $bulk_action   The chosen action slug.
	 * @param array  $data          WC passes data['value'] set by our JS event handler.
	 * @param int    $product_id
	 * @param array  $variation_ids
	 */
	public static function save_bulk_variation_prices( string $bulk_action, array $data, int $product_id, array $variation_ids ): void {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		foreach ( $configs as $key => $cfg ) {

			if ( ( $cfg['price_type'] ?? '' ) !== 'fixed' ) {
				continue;
			}

			$action_id = 'smttool_rp_set_' . $key;

			if ( $bulk_action !== $action_id ) {
				continue;
			}

			// WC passes data['value'] from our JS event handler
			if ( ! isset( $data['value'] ) ) {
				return;
			}

			$price = sanitize_text_field( wp_unslash( $data['value'] ) );

			foreach ( $variation_ids as $variation_id ) {
				SMTTOOL_Role_Pricing_Engine::save_product_price( (int) $variation_id, $key, $price );
			}
		}
	}

	/* ---------------------------------------------------------------
	 * CSV IMPORT - COLUMN MAPPING
	 * ------------------------------------------------------------- */

	/**
	 * Hook: woocommerce_product_import_process_item_data
	 *
	 * WC passes the raw CSV row. We extract smttool_rp_{key}_price columns
	 * and keep them on $data for the next hook.
	 *
	 * CSV column format:  smttool_rp_{role_key}_price
	 * Example:            smttool_rp_wholesale_price
	 */
	public static function import_process_item_data( array $data ): array {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		foreach ( $configs as $key => $cfg ) {

			$col = 'smttool_rp_' . $key . '_price';

			if ( ! array_key_exists( $col, $data ) ) {
				continue;
			}

			$data[ '_smttool_rp_import_' . $key ] = wc_clean( $data[ $col ] );
		}

		return $data;
	}

	/**
	 * Hook: woocommerce_product_import_inserted_product_object
	 *
	 * Product saved. Persist role prices extracted by import_process_item_data.
	 *
	 * @param WC_Product $product
	 * @param array      $data
	 */
	public static function import_save_role_prices( $product, array $data ): void {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		foreach ( $configs as $key => $cfg ) {

			$import_key = '_smttool_rp_import_' . $key;

			if ( ! isset( $data[ $import_key ] ) ) {
				continue;
			}

			SMTTOOL_Role_Pricing_Engine::save_product_price(
				$product->get_id(),
				$key,
				(string) $data[ $import_key ]
			);
		}
	}

	/* ---------------------------------------------------------------
	 * CSV IMPORT - MAPPING UI
	 * ------------------------------------------------------------- */

	/**
	 * Add role price columns to WC importer "Map columns" dropdown.
	 * Hook: woocommerce_csv_product_import_mapping_options
	 *
	 * @param array $options Existing mapping options.
	 * @return array
	 */
	public static function import_mapping_options( array $options ): array {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		foreach ( $configs as $key => $cfg ) {
			if ( empty( $cfg['enabled'] ) || ( $cfg['price_type'] ?? '' ) !== 'fixed' ) {
				continue;
			}

			$col_name            = 'smttool_rp_' . $key . '_price';
			$label               = $cfg['label'] ?? $key;
			$options[ $col_name ] = sprintf(
				/* translators: %s: role label */
				__( 'Role price: %s', 'smt-toolkit' ),
				$label
			);
		}

		return $options;
	}

	/**
	 * Auto-detect column headers that match our naming convention.
	 * Hook: woocommerce_csv_product_import_mapping_default_columns
	 *
	 * Maps CSV header "smttool_rp_{key}_price" -> our field key automatically.
	 *
	 * @param array $columns
	 * @return array
	 */
	public static function import_mapping_default_columns( array $columns ): array {

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		foreach ( $configs as $key => $cfg ) {
			if ( empty( $cfg['enabled'] ) || ( $cfg['price_type'] ?? '' ) !== 'fixed' ) {
				continue;
			}

			$col_name            = 'smttool_rp_' . $key . '_price';
			$columns[ $col_name ] = $col_name;
		}

		return $columns;
	}
}