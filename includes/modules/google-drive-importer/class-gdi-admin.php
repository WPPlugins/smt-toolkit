<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_GDI_Admin {

    /**
     * Render Google Drive Importer tab
     */
    public static function render_page() {
        ?>

        <!-- ==========================
              HEADER CARD
        =========================== -->
        <div class="smt-card smt-module-header">
            <p class="smt-card-desc">
                <?php esc_html_e(
                    'Import WooCommerce products from Google Drive: CSV + Images. Supports profiles, cron automation, logs and flexible update rules.',
                    'smt-toolkit'
                ); ?>
            </p>
        </div>


        <!-- ==========================
              PROFILES LIST CARD
        =========================== -->

        <div id="gdi-progress-container" style="display:none;">
            <div id="gdi-progress-label"><?php esc_html_e('Preparing import...', 'smt-toolkit'); ?></div>

            <div class="gdi-progress-bar-wrapper">
                <div id="gdi-progress-bar">0%</div>
            </div>
        </div>

        <div class="smt-card">
            <div class="smt-card-title">
                <h3><?php esc_html_e('Import Profiles', 'smt-toolkit'); ?></h3>
                <button class="button button-primary" id="gdi-add-profile">
                    <?php esc_html_e('New Profile', 'smt-toolkit'); ?>
                </button>
            </div>

            <table class="widefat striped gdi-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Name', 'smt-toolkit'); ?></th>
                        <th><?php esc_html_e('Folder', 'smt-toolkit'); ?></th>
                        <th><?php esc_html_e('CSV File', 'smt-toolkit'); ?></th>
						<th style="text-align:center"><?php esc_html_e('Delimiter', 'smt-toolkit'); ?></th>
                        <th><?php esc_html_e('Interval', 'smt-toolkit'); ?></th>
                        <th><?php esc_html_e('Priority', 'smt-toolkit'); ?></th>
                        <th><?php esc_html_e('Last Run', 'smt-toolkit'); ?></th>
                        <th style="text-align:center"><?php esc_html_e('Status', 'smt-toolkit'); ?></th>
                        <th style="text-align:center"><?php esc_html_e('Actions', 'smt-toolkit'); ?></th>
                    </tr>
                </thead>

                <tbody id="gdi-profiles-table">
                    <tr><td colspan="9"><?php esc_html_e('Loading...', 'smt-toolkit'); ?></td></tr>
                </tbody>
            </table>
        </div>



        <!-- ==========================
              SETTINGS FORM (MODAL)
        =========================== -->

        <div id="gdi-modal" class="gdi-modal" style="display:none;">
            <div class="gdi-modal-inner">

                <h2 id="gdi-modal-title"><?php esc_html_e('Profile Settings', 'smt-toolkit'); ?></h2>

                <form id="gdi-profile-form">

                    <input type="hidden" id="gdi-nonce-save" value="<?php echo esc_attr( wp_create_nonce( 'smttool_gdi_save' ) ); ?>">
                    <input type="hidden" name="id" id="gdi-id">

                    <label><?php esc_html_e('Profile Name:', 'smt-toolkit'); ?></label>
                    <input type="text" name="name" id="gdi-name" required>

                    <label><?php esc_html_e('Google API Key:', 'smt-toolkit'); ?></label>
					<input type="text" name="google_api" id="gdi-api">

                    <label><?php esc_html_e('Google Drive Folder URL:', 'smt-toolkit'); ?></label>
                    <input type="text" name="folder_url" id="gdi-folder" required>

                    <label><?php esc_html_e('CSV File + Delimiter:', 'smt-toolkit'); ?></label>
                    <div class="gdi-row">
                        <input type="text" name="csv_file" id="gdi-csv" placeholder="products.csv" required>
                        <input type="text" name="csv_delimiter" id="gdi-delimiter" value="," class="gdi-small">
                    </div>

                    <label><?php esc_html_e('Images Folder:', 'smt-toolkit'); ?></label>
                    <input type="text" name="image_folder" id="gdi-images">

                    <label><?php esc_html_e('Cron Interval:', 'smt-toolkit'); ?></label>
                    <select name="interval" id="gdi-interval">
                        <option value="0">- <?php esc_html_e('Do not run automatically', 'smt-toolkit'); ?> -</option>
                        <option value="daily"><?php esc_html_e('Daily', 'smt-toolkit'); ?></option>
                        <option value="weekly"><?php esc_html_e('Weekly', 'smt-toolkit'); ?></option>
                        <option value="monthly"><?php esc_html_e('Monthly', 'smt-toolkit'); ?></option>
                    </select>

                    <label><?php esc_html_e('Product Lookup Priority:', 'smt-toolkit'); ?></label>
                    <select name="priority" id="gdi-priority">
                        <option value="sku">SKU</option>
                        <option value="id">ID</option>
                    </select>


                    <!-- UPDATEABLE FIELDS -->
                    <div class="gdi-fields-block">
                        <label><?php esc_html_e('Fields to Update:', 'smt-toolkit'); ?></label>

                        <div class="gdi-fields-grid">

                            <?php
                            $fields = [
                                'type'          => __( 'Product Type',      'smt-toolkit' ),
                                'sku'           => __( 'SKU',               'smt-toolkit' ),
                                'barcode'       => __( 'Barcode',           'smt-toolkit' ),
                                'name'          => __( 'Name',              'smt-toolkit' ),
                                'short_desc'    => __( 'Short Description', 'smt-toolkit' ),
                                'desc'          => __( 'Description',       'smt-toolkit' ),
                                'sale_start'    => __( 'Sale Start',        'smt-toolkit' ),
                                'sale_end'      => __( 'Sale End',          'smt-toolkit' ),
                                'in_stock'      => __( 'Stock Status',      'smt-toolkit' ),
                                'sale_price'    => __( 'Sale Price',        'smt-toolkit' ),
                                'regular_price' => __( 'Regular Price',     'smt-toolkit' ),
                                'categories'    => __( 'Categories',        'smt-toolkit' ),
                                'tags'          => __( 'Tags',              'smt-toolkit' ),
                                'images'        => __( 'Images',            'smt-toolkit' ),
                                'meta'          => __( 'Meta Fields',       'smt-toolkit' ),
                            ];

                            foreach ($fields as $key => $label) {
                                echo '<label><input type="checkbox" name="fields[]" value="'.esc_attr($key).'"> '.esc_html($label).'</label>';
                            }
                            ?>
                        </div>

                        <label style="margin-top:8px;"><?php esc_html_e('Meta fields (comma-separated):', 'smt-toolkit'); ?></label>
                        <input type="text" name="meta_fields" id="gdi-meta" placeholder="meta_key1, meta_key2, ...">
                    </div>

                    <label><?php esc_html_e('New Product Behavior:', 'smt-toolkit'); ?></label>
                    <div class="gdi-row">
                        <label><input type="radio" name="new_behavior" value="publish"> <?php esc_html_e('Publish', 'smt-toolkit'); ?></label>
                        <label><input type="radio" name="new_behavior" value="draft"> <?php esc_html_e('Draft', 'smt-toolkit'); ?></label>
                        <label><input type="radio" name="new_behavior" value="skip"> <?php esc_html_e('Skip', 'smt-toolkit'); ?></label>
                    </div>

                    <div class="gdi-modal-footer">
                        <button type="button" class="button" id="gdi-cancel"><?php esc_html_e('Cancel', 'smt-toolkit'); ?></button>
                        <button type="submit" class="button button-primary"><?php esc_html_e('Save', 'smt-toolkit'); ?></button>
                    </div>

                </form>
            </div>
        </div>



        <!-- ==========================
              CSV COLUMNS REFERENCE
        =========================== -->

        <div class="smt-card">
            <details class="gdi-columns-reference">
                <summary>
                    <span class="gdi-columns-reference-title"><?php esc_html_e( 'CSV Column Reference', 'smt-toolkit' ); ?></span>
                    <span class="gdi-columns-reference-hint"><?php esc_html_e( 'All supported column names for the import file', 'smt-toolkit' ); ?></span>
                </summary>

                <div class="gdi-columns-grid">
                    <?php
                    $columns = [
                        'id'                => __( 'WooCommerce product ID. Used for product lookup when Priority = ID.', 'smt-toolkit' ),
                        'sku'               => __( 'Product SKU. Used for product lookup when Priority = SKU.', 'smt-toolkit' ),
                        'type'              => __( 'Product type: simple, variable, grouped, external.', 'smt-toolkit' ),
                        'name'              => __( 'Product title / display name.', 'smt-toolkit' ),
                        'barcode'           => __( 'Barcode / GTIN stored in the _barcode meta field.', 'smt-toolkit' ),
                        'short_description' => __( 'Short description shown on the product card.', 'smt-toolkit' ),
                        'description'       => __( 'Full product description (HTML allowed).', 'smt-toolkit' ),
                        'sale_start'        => __( 'Sale start date. Format: YYYY-MM-DD or any strtotime() value.', 'smt-toolkit' ),
                        'sale_end'          => __( 'Sale end date. Same format as sale_start.', 'smt-toolkit' ),
                        'in_stock'          => __( 'Stock status. Truthy values (1, yes, true, instock) = in stock. Empty, 0, or values starting with "out" = out of stock.', 'smt-toolkit' ),
                        'regular_price'     => __( 'Regular (non-sale) price. Numeric value.', 'smt-toolkit' ),
                        'sale_price'        => __( 'Sale price. Leave empty to remove an existing sale price.', 'smt-toolkit' ),
                        'categories'        => __( 'Category slugs, comma-separated. Example: shirts, new-arrivals.', 'smt-toolkit' ),
                        'tags'              => __( 'Tag slugs or names, comma-separated.', 'smt-toolkit' ),
                        'images'            => __( 'Image filenames from the Images Folder, comma-separated. First image = featured. Example: front.jpg, back.jpg.', 'smt-toolkit' ),
                        'image_alt'         => __( 'Image alt text. For multiple images, separate values with | in the same order as image filenames. Falls back to the filename.', 'smt-toolkit' ),
                        'image_caption'     => __( 'Image caption. For multiple images, separate values with |. Left empty unless explicitly provided.', 'smt-toolkit' ),
                        'image_description' => __( 'Image description. For multiple images, separate values with |. Falls back to image_alt or the filename.', 'smt-toolkit' ),
                        'meta'              => __( 'Custom meta fields. Format: key:value pairs separated by |. Example: _weight:0.5|_length:30.', 'smt-toolkit' ),
                    ];
                    foreach ( $columns as $col => $desc ) : ?>
                        <div class="gdi-col-row">
                            <code class="gdi-col-name"><?php echo esc_html( $col ); ?></code>
                            <span class="gdi-col-desc"><?php echo esc_html( $desc ); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </details>
        </div>


        <!-- ==========================
              LOG CARD
        =========================== -->

        <div class="smt-card">
            <div class="smt-card-title">
                <h3><?php esc_html_e('Import Log', 'smt-toolkit'); ?></h3>
                <button class="button" id="gdi-refresh-log">
                    <?php esc_html_e('Refresh', 'smt-toolkit'); ?>
                </button>
            </div>

            <pre id="gdi-log-box" class="gdi-log-box"><?php esc_html_e('Loading...', 'smt-toolkit'); ?></pre>
        </div>

        <?php
    }
}
