<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Manages the product embeddings index.
 *
 * Scheduling:
 *   - Daily cron at 23:00 site time indexes stale / un-indexed products (BATCH_SIZE at a time)
 *   - When a re-index-all is triggered, batches run every 30 s until caught up,
 *     then the nightly recurring cron takes over.
 *   - save_post_product hook marks modified products as stale (deletes their row)
 *   - before_delete_post removes embeddings for deleted products
 */
class SMTTOOL_AI_Search_Embeddings {

    private static bool $index_dirty = false;

    public static function index_version(): string {
        self::flush_index_version();
        return (string) get_option('smttool_ais_index_version', '1');
    }

    private static function index_changed(): void {
        if (!self::$index_dirty) add_action('shutdown', [__CLASS__, 'flush_index_version']);
        self::$index_dirty = true;
        SMTTOOL_AI_Search_Module::invalidate_search_catalog();
    }

    public static function flush_index_version(): void {
        if (!self::$index_dirty) return;
        update_option('smttool_ais_index_version', wp_generate_uuid4(), false);
        self::$index_dirty = false;
    }

    const CRON_HOOK     = 'smttool_ai_search_index';
    const REINDEX_HOOK  = 'smttool_ai_search_reindex_batch';
    const BATCH_SIZE    = 20;
    /** Option flag set during a re-index-all to enable rapid follow-up batches. */
    const REINDEX_FLAG  = 'smttool_ai_reindexing';
    const LOCK_OPTION   = 'smttool_ai_search_index_lock';

    public static function init(): void {
        add_action( self::CRON_HOOK,        [ __CLASS__, 'run_batch' ] );
        add_action( self::REINDEX_HOOK,     [ __CLASS__, 'run_batch' ] );
        add_action( 'save_post_product',    [ __CLASS__, 'on_product_save' ] );
        add_action( 'before_delete_post',   [ __CLASS__, 'on_product_delete' ] );
        add_action( 'smttool_module_disabled', static function ( $module ) {
            if ( 'ai_search' === $module ) self::unschedule();
        } );
        add_action( 'smttool_deactivate', [ __CLASS__, 'unschedule' ] );
        if ( ! empty( SMTTOOL_AI_Search_Module::get_config()['embeddings_enabled'] ) ) self::schedule();
    }

    /**
     * Schedule the nightly recurring cron (23:00 site time).
     * Safe to call multiple times - skips if already scheduled.
     */
    public static function schedule(): void {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( self::get_eod_timestamp(), 'daily', self::CRON_HOOK );
        }
    }

    public static function unschedule(): void {
        $ts = wp_next_scheduled( self::CRON_HOOK );
        if ( $ts ) wp_unschedule_event( $ts, self::CRON_HOOK );
        wp_clear_scheduled_hook( self::REINDEX_HOOK );
    }

    /**
     * Returns the Unix timestamp for 23:00 tonight in the WordPress timezone.
     * If it is already past 23:00 today, returns 23:00 tomorrow.
     */
    private static function get_eod_timestamp(): int {
        try {
            $tz  = new \DateTimeZone( wp_timezone_string() ?: 'UTC' );
            $now = new \DateTime( 'now', $tz );
            $eod = new \DateTime( 'today 23:00:00', $tz );
            if ( $eod <= $now ) {
                $eod->modify( '+1 day' );
            }
            return (int) $eod->getTimestamp();
        } catch ( \Exception $e ) {
            return time() + HOUR_IN_SECONDS;
        }
    }

    /* ------------------------------------------------------------------ */

    /**
     * Cron callback - index one batch of un-indexed products.
     */
    public static function run_batch(): void {
        $config = SMTTOOL_AI_Search_Module::get_config();
        if ( empty( $config['embeddings_enabled'] ) || empty( $config['openai_api_key'] ) ) return;

        if ( ! self::acquire_batch_lock() ) return;

        try {
            self::run_batch_locked( $config );
        } finally {
            self::release_batch_lock();
        }
    }

    private static function run_batch_locked( array $config ): void {
        global $wpdb;
        $table = SMTTOOL_AI_Search_Module::get_embeddings_table();

        // Re-queue deferred failures ('fail#N' rows, see index_product) after
        // 12 hours so transient API problems self-heal, while a consistently
        // failing product can't trap the 30-second re-index loop forever.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $failed_marker_like = $wpdb->esc_like( 'fail#' ) . '%';
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET text_hash = '' WHERE text_hash LIKE %s AND indexed_at < %s",
            $failed_marker_like,
            date( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 12 * HOUR_IN_SECONDS ) // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date, WordPress.DateTime.CurrentTimeTimestamp.Requested -- matches current_time('mysql') used by index_product.
        ) );
        // phpcs:enable

        // Pick products that have NO embedding row OR a stale-marked one
        // (text_hash = '' set by on_product_save or reindex_all).
        // Order by ID so we don't re-scan the same rows on every batch when a
        // few keep failing.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $pending = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$table} e ON p.ID = e.product_id
             WHERE p.post_type = 'product'
               AND p.post_status = 'publish'
               AND ( e.product_id IS NULL OR e.text_hash = '' )
             ORDER BY p.ID ASC
             LIMIT %d",
            self::BATCH_SIZE
        ) ) );
        // phpcs:enable

        if ( empty( $pending ) ) {
            // All products are indexed - clear the re-index flag if set.
            SMTTOOL_Data_Provider::delete_option( self::REINDEX_FLAG );
            wp_clear_scheduled_hook( self::REINDEX_HOOK );
            return;
        }

        $api = new SMTTOOL_AI_Search_API( $config['openai_api_key'] );
        foreach ( $pending as $pid ) {
            self::index_product( (int) $pid, $api );
        }

        // During an active re-index-all, schedule a follow-up batch in 30 s so
        // the full catalog is indexed without waiting until 23:00 the next day.
        if ( SMTTOOL_Data_Provider::get_option( self::REINDEX_FLAG ) ) {
            // Only add a follow-up if no other batch event is already queued.
            if ( ! wp_next_scheduled( self::REINDEX_HOOK ) ) {
                wp_schedule_single_event( time() + 30, self::REINDEX_HOOK );
            }
        }
    }

    private static function acquire_batch_lock(): bool {
        if ( add_option( self::LOCK_OPTION, time(), '', 'no' ) ) {
            return true;
        }

        $started = (int) get_option( self::LOCK_OPTION, 0 );
        if ( $started && ( time() - $started ) > 30 * MINUTE_IN_SECONDS ) {
            delete_option( self::LOCK_OPTION );
            return (bool) add_option( self::LOCK_OPTION, time(), '', 'no' );
        }

        return false;
    }

    private static function release_batch_lock(): void {
        delete_option( self::LOCK_OPTION );
    }

    /**
     * Index (or re-index) a single product.
     * Skips if content hash is unchanged.
     */
    public static function index_product( int $product_id, ?SMTTOOL_AI_Search_API $api = null ): bool {
        $config = SMTTOOL_AI_Search_Module::get_config();
        if ( empty( $config['openai_api_key'] ) ) return false;

        $product = wc_get_product( $product_id );
        if ( ! $product ) return false;

        $text = self::build_product_text( $product );
        $hash = md5( $text );

        global $wpdb;
        $table = SMTTOOL_AI_Search_Module::get_embeddings_table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $existing = $wpdb->get_var( $wpdb->prepare( "SELECT text_hash FROM {$table} WHERE product_id = %d", $product_id ) );
        if ( $existing === $hash ) return true;

        $api = $api ?? new SMTTOOL_AI_Search_API( $config['openai_api_key'] );
        $vec = $api->embed( $text, $config['embed_model'] ?? 'text-embedding-3-small' );
        if ( is_wp_error( $vec ) ) {
            // Defer instead of leaving the product pending: a pending row is
            // re-picked by the very next batch (ORDER BY ID), so a product
            // that keeps failing would spin the 30s re-index loop forever,
            // re-billing OpenAI each pass. run_batch_locked() re-queues
            // deferred rows after 12 hours.
            self::defer_failed_product( $product_id, is_string( $existing ) ? $existing : '' );
            return false;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $saved = $wpdb->replace( $table, [
            'product_id' => $product_id,
            'text_hash'  => $hash,
            'embedding'  => wp_json_encode( $vec ),
            'indexed_at' => current_time( 'mysql' ),
        ], [ '%d', '%s', '%s', '%s' ] );
        // phpcs:enable

        if (!$saved) return false;
        self::index_changed();
        return true;
    }

    /**
     * Mark a product whose embedding call failed as deferred: text_hash
     * becomes 'fail#N' (attempt counter), excluded from the pending query
     * until run_batch_locked() re-queues it 12 hours later. An UPDATE (not
     * REPLACE) keeps any previously stored vector serving search results in
     * the meantime; products that never had a row get an empty stub.
     */
    private static function defer_failed_product( int $product_id, string $existing_hash ): void {
        global $wpdb;
        $table = SMTTOOL_AI_Search_Module::get_embeddings_table();

        $attempts = 0;
        if ( str_starts_with( $existing_hash, 'fail#' ) ) {
            $attempts = (int) substr( $existing_hash, 5 );
        }
        $marker = 'fail#' . min( 99, $attempts + 1 );
        $now    = current_time( 'mysql' );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $updated = $wpdb->update(
            $table,
            [ 'text_hash' => $marker, 'indexed_at' => $now ],
            [ 'product_id' => $product_id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
        if ( false === $updated || 0 === $updated ) {
            // No existing row — create a stub (INSERT IGNORE: the unique
            // product_id key makes a concurrent insert race harmless).
            $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$table} (product_id, text_hash, embedding, indexed_at) VALUES (%d, %s, '', %s)",
                $product_id,
                $marker,
                $now
            ) );
        }
        // phpcs:enable
    }

    /**
     * Build a rich text representation of a product for embedding.
     */
    public static function build_product_text( \WC_Product $product ): string {
        $parts = [
            $product->get_name(),
            wp_strip_all_tags( $product->get_short_description() ),
            wp_strip_all_tags( $product->get_description() ),
            $product->get_sku(),
        ];

        $tags = wp_get_post_terms( $product->get_id(), 'product_tag', [ 'fields' => 'names' ] );
        if ( ! is_wp_error( $tags ) && ! empty( $tags ) ) {
            $parts[] = 'Tags: ' . implode( ', ', $tags );
        }

        $cats = wp_get_post_terms( $product->get_id(), 'product_cat', [ 'fields' => 'names' ] );
        if ( ! is_wp_error( $cats ) && ! empty( $cats ) ) {
            $parts[] = 'Categories: ' . implode( ', ', $cats );
        }

        foreach ( $product->get_attributes() as $attr ) {
            if ( $attr->is_taxonomy() ) {
                $terms = wc_get_product_terms( $product->get_id(), $attr->get_name(), [ 'fields' => 'names' ] );
                if ( ! empty( $terms ) ) {
                    $parts[] = $attr->get_name() . ': ' . implode( ', ', $terms );
                }
            } else {
                $opts = $attr->get_options();
                if ( ! empty( $opts ) ) {
                    $parts[] = $attr->get_name() . ': ' . implode( ', ', $opts );
                }
            }
        }

        return implode( ' | ', array_filter( $parts ) );
    }

    /* ------------------------------------------------------------------ */

    public function embed_text( string $text ): array|\WP_Error {
        $config = SMTTOOL_AI_Search_Module::get_config();
        if ( empty( $config['openai_api_key'] ) ) {
            return new \WP_Error( 'no_key', 'API key not set.' );
        }
        return ( new SMTTOOL_AI_Search_API( $config['openai_api_key'] ) )
            ->embed( $text, $config['embed_model'] ?? 'text-embedding-3-small' );
    }

    public static function get_stats(): array {
        global $wpdb;
        $table   = SMTTOOL_AI_Search_Module::get_embeddings_table();
        // Count only rows with a CURRENT vector: stale-marked ('') and
        // deferred-failed ('fail#N') rows are pending work, not indexed —
        // otherwise the progress bar shows 100% right after "Re-index All".
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $indexed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE text_hash <> '' AND text_hash NOT LIKE 'fail#%'" );
        $total   = (int) ( wp_count_posts( 'product' )->publish ?? 0 );
        $next_ts = wp_next_scheduled( self::CRON_HOOK );
        return [
            'indexed'     => $indexed,
            'total'       => $total,
            'reindexing'  => (bool) SMTTOOL_Data_Provider::get_option( self::REINDEX_FLAG ),
            'next_run'    => $next_ts ? gmdate( 'Y-m-d H:i:s', $next_ts ) : null,
        ];
    }

    /**
     * Truncate the index and immediately start batch re-indexing.
     * Sets REINDEX_FLAG so run_batch() schedules rapid follow-up batches
     * until the full catalog is indexed; then the nightly cron takes over.
     */
    public static function reindex_all(): void {
        global $wpdb;
        $table = SMTTOOL_AI_Search_Module::get_embeddings_table();
        // Stale-mark instead of TRUNCATE: keep existing vectors in place so
        // the search keeps working during the re-index and so unchanged
        // products are skipped (their text_hash will match on next batch).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query( "UPDATE {$table} SET text_hash = ''" );

        // Enable rapid re-index mode (follow-up batches every 30 s)
        SMTTOOL_Data_Provider::update_option( self::REINDEX_FLAG, 1, false );

        // Cancel any existing schedule and fire the first batch in ~5 s.
        // The nightly recurring schedule will be restored once all products
        // are indexed (REINDEX_FLAG is cleared in run_batch()).
        self::schedule();
        wp_clear_scheduled_hook( self::REINDEX_HOOK );
        wp_schedule_single_event( time() + 5, self::REINDEX_HOOK );
    }

    /* ------------------------------------------------------------------ */

    public static function on_product_save( int $product_id ): void {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( wp_is_post_revision( $product_id ) ) return;
        $config = SMTTOOL_AI_Search_Module::get_config();
        if ( empty( $config['embeddings_enabled'] ) ) return;

        // Skip when the embedding-relevant TEXT hasn't changed (e.g. price /
        // stock-only edits). Without this, every save = paid re-embed.
        $product = wc_get_product( $product_id );
        if ( ! $product ) return;
        $new_hash = md5( self::build_product_text( $product ) );

        global $wpdb;
        $table = SMTTOOL_AI_Search_Module::get_embeddings_table();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $existing_hash = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT text_hash FROM {$table} WHERE product_id = %d",
            $product_id
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ( $existing_hash === $new_hash ) {
            return; // No-op: text unchanged.
        }

        // Stale-mark (keep old vector serving) instead of delete — the cron
        // will re-embed; old vector serves until then so search keeps working.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update( $table, [ 'text_hash' => '' ], [ 'product_id' => $product_id ], [ '%s' ], [ '%d' ] );
    }

    public static function on_product_delete( int $post_id ): void {
        if ( get_post_type( $post_id ) !== 'product' ) return;
        global $wpdb;
        $table = SMTTOOL_AI_Search_Module::get_embeddings_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ($wpdb->delete( $table, [ 'product_id' => $post_id ], [ '%d' ] )) self::index_changed();
    }
}
