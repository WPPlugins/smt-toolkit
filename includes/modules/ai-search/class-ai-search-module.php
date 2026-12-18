<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_AI_Search_Module {
    private static bool $catalog_dirty = false;

    public static function invalidate_search_catalog(): void {
        if ( ! self::$catalog_dirty ) {
            self::$catalog_dirty = true;
            add_action( 'shutdown', [ __CLASS__, 'flush_catalog_invalidation' ], PHP_INT_MAX );
        }
    }

    public static function flush_catalog_invalidation(): void {
        if ( ! self::$catalog_dirty ) return;
        self::$catalog_dirty = false;
        update_option( 'smttool_search_catalog_version', wp_generate_uuid4(), false );
    }

    const DB_VERSION = '1.0.0';
    const DB_OPTION  = 'smttool_ai_search_db_version';
    const OPTION_KEY = 'smttool_ai_search';
    const TABLE_STEM = 'smttool_ai_embeddings';

    public static function db_version(): string  { return self::DB_VERSION; }
    public static function db_option_key(): string { return self::DB_OPTION; }

    public static function install(): void {
        global $wpdb;
        $table   = $wpdb->prefix . self::TABLE_STEM;
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id BIGINT UNSIGNED NOT NULL,
            text_hash VARCHAR(64) NOT NULL DEFAULT '',
            embedding LONGTEXT NOT NULL,
            indexed_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY product_id (product_id)
        ) {$charset};";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    public function init(): void {
        foreach ( [ 'save_post_product', 'save_post_product_variation', 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_delete_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation', 'woocommerce_delete_product_variation', 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock' ] as $hook ) {
            add_action( $hook, [ __CLASS__, 'invalidate_search_catalog' ] );
        }
        $product_taxonomy_changed = static function ( $taxonomy ): void {
            if ( in_array( 'product', get_taxonomy( $taxonomy )->object_type ?? [], true ) ) self::invalidate_search_catalog();
        };
        add_action( 'set_object_terms', static function ( $object_id, $terms, $tt_ids, $taxonomy ) use ( $product_taxonomy_changed ): void {
            $product_taxonomy_changed( $taxonomy );
        }, 10, 4 );
        foreach ( [ 'created_term', 'edited_term', 'delete_term' ] as $hook ) {
            add_action( $hook, static function ( $term_id, $tt_id, $taxonomy ) use ( $product_taxonomy_changed ): void {
                $product_taxonomy_changed( $taxonomy );
            }, 10, 3 );
        }
        require_once __DIR__ . '/class-ai-search-api.php';
        require_once __DIR__ . '/class-ai-search-parser.php';
        require_once __DIR__ . '/class-ai-search-mapping.php';
        require_once __DIR__ . '/class-ai-search-query.php';
        require_once __DIR__ . '/class-ai-search-fallback.php';
        require_once __DIR__ . '/class-ai-search-embeddings.php';
        require_once __DIR__ . '/class-ai-search-rest.php';

        SMTTOOL_AI_Search_Rest::init();
        SMTTOOL_AI_Search_Embeddings::init();

        add_shortcode( 'smttool_ai_search', [ __CLASS__, 'render_shortcode' ] );

        if ( ! is_admin() ) {
            $config = self::get_config();
            if ( ! empty( $config['search_enabled'] ) ) {
                // Register assets before wp_head(). CSS is queued there so it
                // cannot be missed by shortcodes rendered later; the footer
                // script is still enqueued lazily from render_shortcode().
                add_action( 'wp_enqueue_scripts', [ __CLASS__, 'register_frontend' ] );
            }
        }

        if ( is_admin() ) {
            require_once __DIR__ . '/class-ai-search-admin.php';
        }
    }

    public function render_admin(): void {
        require_once __DIR__ . '/class-ai-search-admin.php';
        SMTTOOL_AI_Search_Admin::render_page();
    }

    /* ------------------------------------------------------------------ */

    /**
     * SMTTOOL_Cache key for the decoded + merged config array.
     * Distinct from the raw-option key ('opt.smttool_ai_search') used by SMTTOOL_Data_Provider
     * so both layers are invalidated independently but through the same SMTTOOL_Cache store.
     */
    const CONFIG_CACHE_KEY = 'smttool_ai_search.config';

    public static function get_config(): array {
        return SMTTOOL_Cache::remember( self::CONFIG_CACHE_KEY, static function () {
            $raw     = SMTTOOL_Data_Provider::get_option( self::OPTION_KEY, '' );
            $decoded = $raw ? json_decode( $raw, true ) : null;
            return is_array( $decoded )
                ? array_merge( self::default_config(), $decoded )
                : self::default_config();
        } );
    }

    public static function save_config( array $config ): bool {
        // Forget the decoded-config entry; SMTTOOL_Data_Provider also forgets the raw-option entry.
        SMTTOOL_Cache::forget( self::CONFIG_CACHE_KEY );
        return SMTTOOL_Data_Provider::update_option( self::OPTION_KEY, wp_json_encode( $config ) );
    }

    public static function get_embeddings_table(): string {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_STEM;
    }

    private static function default_config(): array {
        return [
            'openai_api_key'          => '',
            'search_enabled'          => true,
            'embeddings_enabled'      => false,
            'fallback_enabled'        => true,
            'disable_frontend_styles' => false,
            'results_limit'           => 20,
            'cache_ttl'               => 604800,
            'chat_model'              => 'gpt-4o-mini',
            'embed_model'             => 'text-embedding-3-small',
            'mapping'                 => [],
            // Anti-abuse: global hard cap on uncached API calls per hour across all IPs.
            // 0 = unlimited (not recommended). Rotating-IP attacks are bounded by this.
            'global_hourly_limit'     => 200,
        ];
    }

    /* ------------------------------------------------------------------ */

    public static function render_shortcode( array $atts = [] ): string {
        self::enqueue_frontend();
        $atts  = shortcode_atts( [ 'placeholder' => '' ], $atts );
        $ph    = $atts['placeholder'] ?: __( "Describe what you're looking for...", 'smt-toolkit' );
        ob_start();
        ?>
        <div class="smt-ais-widget">
            <div class="smt-ais-input-wrap">
                <input  type="text"
                        class="smt-ais-input"
                        placeholder="<?php echo esc_attr( $ph ); ?>"
                        autocomplete="off"
                        aria-label="<?php esc_attr_e( 'AI product search', 'smt-toolkit' ); ?>">
            </div>
            <div class="smt-ais-chips"  aria-live="polite"></div>
            <div class="smt-ais-clarify" style="display:none;"></div>
            <div class="smt-ais-results" aria-live="polite"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    public static function register_frontend(): void {
        wp_register_style(
            'smttool-ai-search',
            SMTTOOL_URL . 'includes/modules/ai-search/assets/css/ai-search-frontend.css',
            [], SMTTOOL_VERSION
        );
        wp_register_script(
            'smttool-ai-search',
            SMTTOOL_URL . 'includes/modules/ai-search/assets/js/ai-search-frontend.js',
            [ 'jquery' ], SMTTOOL_VERSION, true
        );
        wp_localize_script( 'smttool-ai-search', 'SMTTOOL_AI_SEARCH', [
            'rest_url'  => rest_url( 'smt/v1/ai-search' ),
            // Refresh endpoint for when this page-baked nonce goes stale under
            // a full-page cache (frontend retries 403s through it).
            'nonce_url' => rest_url( 'smt/v1/ai-search-nonce' ),
            'nonce'     => wp_create_nonce( 'wp_rest' ),
            'i18n'     => [
                'placeholder'  => __( "Describe what you're looking for...", 'smt-toolkit' ),
                'searching'    => __( 'Searching...', 'smt-toolkit' ),
                'no_results'   => __( 'No products found. Try a different search.', 'smt-toolkit' ),
                'clarify'      => __( 'Please clarify:', 'smt-toolkit' ),
                'clarify_hint' => __( 'Enter your answer in the search field above.', 'smt-toolkit' ),
                'error'        => __( 'Search failed. Please try again.', 'smt-toolkit' ),
                'add_to_cart'  => __( 'Add to cart', 'smt-toolkit' ),
                'view'         => __( 'View', 'smt-toolkit' ),
                'out_of_stock' => __( 'Out of stock', 'smt-toolkit' ),
                'fallback_note' => __( 'Showing related products', 'smt-toolkit' ),
            ],
        ] );

        // Styles must be queued before wp_head(). The shortcode is rendered
        // after wp_head() by common theme placements (including the search
        // modal), so enqueueing CSS lazily from render_shortcode() would omit
        // the stylesheet entirely. The footer script can still stay lazy.
        $config = self::get_config();
        if ( empty( $config['disable_frontend_styles'] ) ) {
            wp_enqueue_style( 'smttool-ai-search' );
        }
    }

    /**
     * Enqueue the pre-registered footer script. Called from render_shortcode()
     * so only pages that actually render the widget load its JavaScript.
     * No-ops quietly when search is disabled or in admin context.
     */
    public static function enqueue_frontend(): void {
        if ( is_admin() || ! wp_script_is( 'smttool-ai-search', 'registered' ) ) {
            return;
        }
        wp_enqueue_script( 'smttool-ai-search' );
    }
}
