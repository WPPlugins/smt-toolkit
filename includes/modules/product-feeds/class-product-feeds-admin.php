<?php
if ( ! defined( 'ABSPATH' ) ) exit;

final class SMTTOOL_Product_Feeds_Admin {
    private static function switches(): array {
        return [
            'enabled' => __( 'Enable product feed', 'smt-toolkit' ),
            'in_stock' => __( 'Only in-stock products', 'smt-toolkit' ),
            'variations' => __( 'Export individual variations', 'smt-toolkit' ),
            'sales' => __( 'Show the previous price for public sales', 'smt-toolkit' ),
            'attributes' => __( 'Include product attributes', 'smt-toolkit' ),
            'description' => __( 'Include short descriptions', 'smt-toolkit' ),
            'barcode' => __( 'Include barcodes', 'smt-toolkit' ),
            'hide_hidden' => __( 'Exclude hidden products', 'smt-toolkit' ),
            'require_image' => __( 'Exclude products without images', 'smt-toolkit' ),
            'require_barcode' => __( 'Exclude products without barcodes', 'smt-toolkit' ),
        ];
    }

    private static function lists(): array {
        return [
            'categories' => __( 'Include categories', 'smt-toolkit' ),
            'exclude_categories' => __( 'Exclude categories', 'smt-toolkit' ),
            'brands' => __( 'Include brands', 'smt-toolkit' ),
            'exclude_brands' => __( 'Exclude brands', 'smt-toolkit' ),
            'exclude_products' => __( 'Exclude products or variations', 'smt-toolkit' ),
        ];
    }

    public static function sanitize( array $input ): array {
        $settings = SMTTOOL_Product_Feeds_Module::DEFAULTS;
        foreach ( self::switches() as $key => $label ) $settings[ $key ] = '1' === ( $input[ $key ] ?? '' );
        foreach ( self::lists() as $key => $label ) {
            $settings[ $key ] = wp_parse_id_list( array_filter( (array) ( $input[ $key ] ?? [] ), 'is_numeric' ) );
        }
        $settings['min_price'] = max( 0, round( (float) wc_format_decimal( $input['min_price'] ?? 0 ), 2 ) );
        $settings['min_stock'] = max( 0, (int) ( $input['min_stock'] ?? 0 ) );
        return $settings;
    }

    public static function handle(): void {
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) wp_die( esc_html__( 'Access denied.', 'smt-toolkit' ), '', 403 );
        check_admin_referer( 'smttool_feed', 'smttool_feed_nonce' );
        $operation = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
        $current = SMTTOOL_Product_Feeds_Module::settings();
        $notice = 'invalid';
        if ( 'save' === $operation && isset( $_POST['complete'], $_POST['feed'] ) && is_array( $_POST['feed'] ) ) {
            $settings = self::sanitize( wp_unslash( $_POST['feed'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Typed allowlist in sanitize().
            if ( ! hash_equals( md5( wp_json_encode( $current ) ), sanitize_text_field( wp_unslash( $_POST['version'] ?? '' ) ) ) ) {
                $notice = 'stale';
            } elseif ( $current === $settings || update_option( SMTTOOL_Product_Feeds_Module::SETTINGS, $settings, true ) ) {
                if ( ! $settings['enabled'] ) {
                    SMTTOOL_Product_Feeds_Module::disable();
                } elseif ( ! wp_next_scheduled( SMTTOOL_Product_Feeds_Module::HOURLY ) ) {
                    SMTTOOL_Product_Feeds_Module::schedule();
                } elseif ( $settings !== $current ) {
                    SMTTOOL_Product_Feeds_Module::queue();
                }
                $notice = 'saved';
            }
        } elseif ( 'regenerate' === $operation && $current['enabled'] ) {
            SMTTOOL_Product_Feeds_Module::mark();
            SMTTOOL_Product_Feeds_Module::queue();
            $notice = 'queued';
        } elseif ( 'validate' === $operation ) {
            $status = get_option( SMTTOOL_Product_Feeds_Job::STATUS, [] );
            $notice = SMTTOOL_Product_Feeds_Job::validate( SMTTOOL_Product_Feeds_Job::path(), $status['exported'] ?? -1 ) ? 'valid' : 'failed';
        }
        wp_safe_redirect( add_query_arg( [ 'page' => 'smt-toolkit-product_feeds', 'feed_notice' => $notice ], admin_url( 'admin.php' ) ) . '#status' );
        exit;
    }

    public static function render(): void {
        $settings = SMTTOOL_Product_Feeds_Module::settings();
        $tabs = [
            'general' => __( 'General', 'smt-toolkit' ),
            'filters' => __( 'Filters', 'smt-toolkit' ),
            'status' => __( 'Feed status', 'smt-toolkit' ),
        ];
        $notices = [
            'saved' => __( 'Settings saved.', 'smt-toolkit' ),
            'queued' => __( 'Feed generation queued. Refresh this page to check progress.', 'smt-toolkit' ),
            'valid' => __( 'XML structure and offer count verified.', 'smt-toolkit' ),
            'failed' => __( 'YML validation failed.', 'smt-toolkit' ),
            'invalid' => __( 'Could not save feed settings.', 'smt-toolkit' ),
            'stale' => __( 'Settings changed in another session. Reload before saving.', 'smt-toolkit' ),
        ];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Select a predefined notice only.
        $notice = sanitize_key( wp_unslash( $_GET['feed_notice'] ?? '' ) );
        ?>
        <div class="smt-card smt-module-header">
            <p class="smt-card-desc"><?php esc_html_e( 'Static YML for Oberemo, Hotline, E-Katalog and Price.ua. Changes are checked hourly, with a full refresh every 24 hours.', 'smt-toolkit' ); ?></p>
            <?php if ( isset( $notices[ $notice ] ) ) : ?>
                <p role="status" class="smt-save-feedback <?php echo in_array( $notice, [ 'invalid', 'failed', 'stale' ], true ) ? 'error' : 'success'; ?>"><?php echo esc_html( $notices[ $notice ] ); ?></p>
            <?php endif; ?>
        </div>
        <div class="smt-settings-layout" id="smt-product-feeds">
            <div class="smt-settings-nav smt-card">
                <ul>
                    <?php foreach ( $tabs as $tab => $label ) : ?>
                        <li><a href="#<?php echo esc_attr( $tab ); ?>" class="<?php echo 'general' === $tab ? 'active' : ''; ?>"><?php echo esc_html( $label ); ?></a></li>
                    <?php endforeach; ?>
                </ul>
                <div class="smt-settings-actions">
                    <button class="button button-primary smt-save-btn" type="submit" form="smt-feed-settings"><?php esc_html_e( 'Save settings', 'smt-toolkit' ); ?></button>
                </div>
            </div>
            <div class="smt-settings-content">
                <form id="smt-feed-settings" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <?php wp_nonce_field( 'smttool_feed', 'smttool_feed_nonce' ); ?>
                    <input type="hidden" name="action" value="smttool_feed">
                    <input type="hidden" name="operation" value="save">
                    <input type="hidden" name="version" value="<?php echo esc_attr( md5( wp_json_encode( $settings ) ) ); ?>">
                    <div class="smt-card smt-settings-tab active" data-tab="general">
                        <div class="smt-card-title"><h3><?php echo esc_html( $tabs['general'] ); ?></h3></div>
                        <?php foreach ( self::switches() as $key => $label ) : ?>
                            <label class="smt-inline-switch-row">
                                <span class="smt-toggle-text">
                                    <span class="smt-toggle-title"><?php echo esc_html( $label ); ?></span>
                                    <?php if ( 'in_stock' === $key ) : ?>
                                        <span class="smt-toggle-hint"><?php esc_html_e( 'Keep enabled for Hotline. It treats unavailable YML offers as backorders.', 'smt-toolkit' ); ?></span>
                                    <?php endif; ?>
                                </span>
                                <span class="smt-switch">
                                    <input type="checkbox" name="feed[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $settings[ $key ] ); ?>>
                                    <span class="smt-switch-ui"></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="smt-card smt-settings-tab" data-tab="filters">
                        <div class="smt-card-title"><h3><?php echo esc_html( $tabs['filters'] ); ?></h3></div>
                        <?php self::filters( $settings ); ?>
                    </div>
                    <input type="hidden" name="complete" value="1">
                </form>
                <div class="smt-card smt-settings-tab" data-tab="status">
                    <div class="smt-card-title"><h3><?php echo esc_html( $tabs['status'] ); ?></h3></div>
                    <?php self::status( $settings ); ?>
                </div>
            </div>
        </div>
        <?php
    }

    private static function filters( array $settings ): void {
        $choices = [];
        foreach ( [ 'categories' => 'product_cat', 'brands' => 'product_brand' ] as $key => $taxonomy ) {
            $terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'id=>name' ] );
            $choices[ $key ] = is_wp_error( $terms ) ? [] : $terms;
        }
        ?>
        <p class="description"><?php esc_html_e( 'Empty inclusion lists allow all. Category filters include descendants. Exclusions take priority.', 'smt-toolkit' ); ?></p>
        <?php foreach ( self::lists() as $key => $label ) :
            $selected = $settings[ $key ];
            $products = 'exclude_products' === $key;
            $options = $products ? [] : $choices[ str_replace( 'exclude_', '', $key ) ];
            foreach ( $selected as $id ) {
                if ( ! isset( $options[ $id ] ) ) $options[ $id ] = '#' . $id . ( $products ? ' ' . get_the_title( $id ) : '' );
            }
            ?>
            <div class="smt-field smt-field-inline">
                <label for="feed-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
                <select id="feed-<?php echo esc_attr( $key ); ?>" name="feed[<?php echo esc_attr( $key ); ?>][]" multiple
                    class="<?php echo $products ? 'wc-product-search' : 'wc-enhanced-select'; ?>" data-width="100%"
                    data-action="woocommerce_json_search_products_and_variations" data-placeholder="<?php echo esc_attr( $label ); ?>">
                    <?php foreach ( $options as $id => $name ) : ?>
                        <option value="<?php echo esc_attr( $id ); ?>" <?php selected( in_array( (int) $id, $selected, true ) ); ?>><?php echo esc_html( $name ); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endforeach; ?>
        <?php foreach ( [ 'min_price' => __( 'Minimum price (UAH)', 'smt-toolkit' ), 'min_stock' => __( 'Minimum stock quantity', 'smt-toolkit' ) ] as $key => $label ) : ?>
            <div class="smt-field smt-field-inline">
                <label for="feed-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
                <input id="feed-<?php echo esc_attr( $key ); ?>" type="number" min="0" step="<?php echo 'min_price' === $key ? '0.01' : '1'; ?>" name="feed[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $settings[ $key ] ); ?>">
            </div>
        <?php endforeach; ?>
        <p class="description"><?php esc_html_e( 'A minimum stock above zero also excludes products without quantity tracking.', 'smt-toolkit' ); ?></p>
        <?php
    }

    private static function status( array $settings ): void {
        $status = get_option( SMTTOOL_Product_Feeds_Job::STATUS, [] );
        $job = get_option( SMTTOOL_Product_Feeds_Job::JOB, [] );
        $error = get_option( SMTTOOL_Product_Feeds_Job::ERROR, '' );
        $ready = $status && is_file( SMTTOOL_Product_Feeds_Job::path() );
        $next = wp_next_scheduled( SMTTOOL_Product_Feeds_Module::HOURLY );
        $url = SMTTOOL_Product_Feeds_Job::url();
        if ( $error ) echo '<p class="smt-save-feedback error">' . esc_html( $error ) . '</p>';
        if ( ! $settings['enabled'] ) {
            echo '<p>' . esc_html__( 'Feed publishing is disabled.', 'smt-toolkit' ) . '</p>';
            return;
        }
        if ( $job || ! $ready || ( $status['revision'] ?? '' ) !== get_option( SMTTOOL_Product_Feeds_Module::REVISION, '' )
            || ( $status['config'] ?? '' ) !== md5( wp_json_encode( $settings ) ) ) {
            echo '<p>' . esc_html( $job ? __( 'Generation in progress.', 'smt-toolkit' ) : __( 'Awaiting refresh.', 'smt-toolkit' ) ) . '</p>';
        }
        $rows = [
            __( 'Next hourly check', 'smt-toolkit' ) => $next ? wp_date( 'Y-m-d H:i', $next ) : '—',
        ];
        if ( $ready ) {
            $rows[ __( 'Last successful update', 'smt-toolkit' ) ] = wp_date( 'Y-m-d H:i', $status['time'] );
            $previous = (int) ( $status['previous_count'] ?? 0 );
            if ( $previous && $status['exported'] * 2 <= $previous ) {
                echo '<p class="smt-save-feedback error" role="alert">';
                /* translators: %d: number of offers in the previous feed. */
                echo esc_html( sprintf( __( 'The previous feed had %d offers. The count dropped by at least half. Check stock and filters.', 'smt-toolkit' ), $previous ) );
                echo '</p>';
            }
            $rows[ __( 'Exported offers', 'smt-toolkit' ) ] = $status['exported'];
            $rows[ __( 'Skipped offers', 'smt-toolkit' ) ] = $status['skipped'];
            $rows[ __( 'File size', 'smt-toolkit' ) ] = size_format( $status['bytes'], 2 );
            $rows[ __( 'Build time (seconds)', 'smt-toolkit' ) ] = $status['duration'];
            ?>
            <div class="smt-field smt-field-inline">
                <input class="large-text code" type="url" readonly aria-label="<?php esc_attr_e( 'Feed URL', 'smt-toolkit' ); ?>" value="<?php echo esc_attr( $url ); ?>">
                <button class="button" type="button" data-copy-feed data-copied="<?php esc_attr_e( 'Copied', 'smt-toolkit' ); ?>"><?php esc_html_e( 'Copy URL', 'smt-toolkit' ); ?></button>
                <a class="button" href="<?php echo esc_url( $url ); ?>" download><?php esc_html_e( 'Download', 'smt-toolkit' ); ?></a>
            </div>
            <?php
        }
        $reasons = [
            'type' => __( 'Excluded product type', 'smt-toolkit' ),
            'visibility' => __( 'Visibility or purchase restrictions', 'smt-toolkit' ),
            'excluded' => __( 'Excluded products', 'smt-toolkit' ),
            'stock' => __( 'Stock filter', 'smt-toolkit' ),
            'price' => __( 'Price filter', 'smt-toolkit' ),
            'category' => __( 'Missing or filtered category', 'smt-toolkit' ),
            'brand' => __( 'Missing or filtered brand', 'smt-toolkit' ),
            'barcode' => __( 'Missing or invalid barcode', 'smt-toolkit' ),
            'image' => __( 'Missing image', 'smt-toolkit' ),
            'content' => __( 'Missing name or URL', 'smt-toolkit' ),
            'ambiguous' => __( 'Unspecified variation attributes', 'smt-toolkit' ),
        ];
        foreach ( $status['reasons'] ?? [] as $key => $count ) {
            $rows[ $reasons[ $key ] ?? $key ] = $count . ' (ID ' . implode( ', ', $status['samples'][ $key ] ) . ')';
        }
        foreach ( $rows as $label => $value ) {
            echo '<div class="smt-field smt-field-inline"><label>' . esc_html( $label ) . '</label><span>' . esc_html( $value ) . '</span></div>';
        }
        $history = get_option( SMTTOOL_Product_Feeds_Job::HISTORY, [] );
        if ( $history ) {
            echo '<details><summary>' . esc_html__( 'Recent feed errors', 'smt-toolkit' ) . '</summary><ul>';
            foreach ( $history as $entry ) {
                echo '<li>' . esc_html( wp_date( 'Y-m-d H:i', $entry['time'] ) . ' — ' . $entry['message'] ) . '</li>';
            }
            echo '</ul></details>';
        }
        ?>
        <form class="smt-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="smttool_feed_nonce" value="<?php echo esc_attr( wp_create_nonce( 'smttool_feed' ) ); ?>">
            <input type="hidden" name="action" value="smttool_feed">
            <button class="button button-primary" name="operation" value="regenerate"><?php esc_html_e( 'Regenerate', 'smt-toolkit' ); ?></button>
            <button class="button" name="operation" value="validate" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Validate', 'smt-toolkit' ); ?></button>
        </form>
        <?php
    }
}
