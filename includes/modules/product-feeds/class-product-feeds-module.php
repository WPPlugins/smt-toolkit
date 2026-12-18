<?php
if ( ! defined( 'ABSPATH' ) ) exit;

final class SMTTOOL_Product_Feeds_Module {
    public const SETTINGS = 'smttool_product_feeds';
    public const REVISION = 'smttool_feed_revision';
    public const HOURLY   = 'smttool_feed_hourly';
    public const BATCH    = 'smttool_feed_batch';
    public const DEFAULTS = [
        'enabled' => false, 'in_stock' => true, 'variations' => true, 'sales' => true,
        'attributes' => true, 'description' => true, 'barcode' => true, 'hide_hidden' => true,
        'require_image' => true, 'require_barcode' => false, 'min_price' => 0, 'min_stock' => 0,
        'categories' => [], 'exclude_categories' => [], 'brands' => [], 'exclude_brands' => [],
        'exclude_products' => [],
    ];

    public function init(): void {
        require_once __DIR__ . '/class-product-feeds-job.php';
        add_action( self::HOURLY, [ SMTTOOL_Product_Feeds_Job::class, 'run' ] );
        add_action( self::BATCH, [ SMTTOOL_Product_Feeds_Job::class, 'run' ] );
        add_action( 'smttool_module_disabled', [ self::class, 'disable' ] );
        add_action( 'smttool_deactivate', [ self::class, 'disable' ], 10, 0 );
        add_action( 'deactivate_woocommerce/woocommerce.php', [ self::class, 'disable' ], 10, 0 );
        if ( is_admin() ) {
            require_once __DIR__ . '/class-product-feeds-admin.php';
            add_action( 'admin_post_smttool_feed', [ SMTTOOL_Product_Feeds_Admin::class, 'handle' ] );
        }
        if ( ! self::settings()['enabled'] ) return;

        if ( is_admin() || wp_doing_cron() ) add_action( 'init', [ self::class, 'schedule' ] );
        foreach ( [
            'save_post_product', 'save_post_product_variation', 'woocommerce_product_set_stock',
            'woocommerce_variation_set_stock', 'woocommerce_product_set_stock_status',
            'woocommerce_variation_set_stock_status', 'woocommerce_update_product',
            'woocommerce_update_product_variation', 'edit_attachment', 'delete_attachment',
            'update_option_woocommerce_currency', 'update_option_woocommerce_tax_display_shop',
            'update_option_permalink_structure', 'update_option_blogname',
        ] as $hook ) {
            add_action( $hook, [ self::class, 'changed' ], 10, 0 );
        }
        add_action( 'before_delete_post', static function ( $id, $post ) {
            if ( in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) self::changed();
        }, 10, 2 );
        foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
            add_action( $hook, static function ( $meta_id, $id, $key ) {
                // Discount Engine also writes prices directly during bulk recalculation.
                if ( has_action( 'shutdown', [ self::class, 'mark' ] ) ) return;
                if ( in_array( $key, [ '_price', '_sale_price', '_regular_price', '_stock', '_stock_status',
                    '_global_unique_id', '_thumbnail_id', '_product_attributes', '_mpn', 'rank_math_primary_product_cat' ], true )
                    && in_array( get_post_type( $id ), [ 'product', 'product_variation' ], true ) ) self::changed();
            }, 10, 3 );
        }
        foreach ( [ 'created_term', 'edited_term', 'delete_term' ] as $hook ) {
            add_action( $hook, static function ( $id, $tt_id, $taxonomy ) {
                if ( self::product_taxonomy( $taxonomy ) ) self::changed();
            }, 10, 3 );
        }
        add_action( 'set_object_terms', static function ( $id, $terms, $ids, $taxonomy ) {
            if ( self::product_taxonomy( $taxonomy ) ) self::changed();
        }, 10, 4 );
        add_action( 'deleted_term_relationships', static function ( $id, $ids, $taxonomy ) {
            if ( self::product_taxonomy( $taxonomy ) ) self::changed();
        }, 10, 3 );
    }

    private static function product_taxonomy( string $taxonomy ): bool {
        return str_starts_with( $taxonomy, 'product_' ) || str_starts_with( $taxonomy, 'pa_' );
    }

    public static function settings(): array {
        return wp_parse_args( get_option( self::SETTINGS, [] ), self::DEFAULTS );
    }

    public static function changed(): void {
        // One revision at the end of an import request, even for thousands of writes.
        if ( ! has_action( 'shutdown', [ self::class, 'mark' ] ) ) {
            add_action( 'shutdown', [ self::class, 'mark' ], 5 );
        }
    }

    public static function mark(): void {
        update_option( self::REVISION, wp_generate_uuid4(), false );
    }

    public static function schedule(): void {
        if ( ! wp_next_scheduled( self::HOURLY ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HOURLY );
            self::queue();
        }
        SMTTOOL_Product_Feeds_Job::migrate();
    }

    public static function queue(): void {
        if ( function_exists( 'as_enqueue_async_action' ) && did_action( 'action_scheduler_init' ) ) {
            if ( as_enqueue_async_action( self::BATCH, [], 'smttool-product-feeds' ) ) return;
        }
        if ( ! wp_next_scheduled( self::BATCH ) ) wp_schedule_single_event( time(), self::BATCH );
    }

    public static function disable( string $module = 'product_feeds' ): void {
        if ( 'product_feeds' !== $module ) return;
        wp_clear_scheduled_hook( self::HOURLY );
        wp_clear_scheduled_hook( self::BATCH );
        if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
            as_unschedule_all_actions( self::BATCH, [], 'smttool-product-feeds' );
        }
        SMTTOOL_Product_Feeds_Job::stop();
    }

    public function render_admin(): void {
        if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) return;
        require_once __DIR__ . '/class-product-feeds-admin.php';
        SMTTOOL_Product_Feeds_Admin::render();
    }
}
