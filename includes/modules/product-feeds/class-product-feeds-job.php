<?php
if ( ! defined( 'ABSPATH' ) ) exit;

final class SMTTOOL_Product_Feeds_Job {
    public const STATUS = 'smttool_feed_status';
    public const JOB    = 'smttool_feed_job';
    public const ERROR  = 'smttool_feed_error';
    public const HISTORY = 'smttool_feed_failures';
    private const SIZE  = 100;
    private const FILE = 'smt-feeds/products.xml';

    public static function path(): string {
        return trailingslashit( wp_get_upload_dir()['basedir'] ) . self::FILE;
    }

    public static function url(): string {
        return trailingslashit( wp_get_upload_dir()['baseurl'] ) . self::FILE;
    }

    private static function legacy_path(): string {
        return dirname( self::path() ) . '/products.yml';
    }

    /** Reuse the last completed YML export without querying the catalog again. */
    public static function migrate(): void {
        $old = self::legacy_path();
        if ( ! is_file( $old ) && ! is_file( $old . '.part' ) ) return;
        $lock = self::lock( false );
        if ( ! $lock ) return;
        try {
            $file = self::path();
            $status = get_option( self::STATUS, [] );
            if ( is_file( $old ) && ! is_file( $file ) && filesize( $old ) === ( $status['bytes'] ?? 0 )
                && self::validate( $old, $status['exported'] ?? -1 ) ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish the validated file atomically in its original directory.
                if ( ! rename( $old, $file ) ) {
                    self::failed( __( 'Could not publish the feed.', 'smt-toolkit' ) );
                    return;
                }
            }
            if ( is_file( $old . '.part' ) && ! is_file( $file . '.part' ) ) {
                // The worker checks the saved byte count before resuming a partial export.
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Preserve unfinished work under the same build lock.
                if ( ! rename( $old . '.part', $file . '.part' ) ) {
                    self::failed( __( 'Could not write the feed.', 'smt-toolkit' ) );
                    return;
                }
            }
            // A manually uploaded XML file must stay live until a complete replacement is ready.
            if ( is_file( $old ) || ! is_file( $file ) || get_option( self::JOB ) ) {
                $hook = SMTTOOL_Product_Feeds_Module::BATCH;
                if ( ! wp_next_scheduled( $hook ) && ! ( function_exists( 'as_has_scheduled_action' )
                    && did_action( 'action_scheduler_init' ) && as_has_scheduled_action( $hook, [], 'smttool-product-feeds' ) ) ) {
                    SMTTOOL_Product_Feeds_Module::queue();
                }
            }
        } finally {
            self::unlock( $lock );
        }
    }

    private static function lock( bool $wait ) {
        $dir = dirname( self::path() );
        if ( ! wp_mkdir_p( $dir ) ) return false;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A local file lock also survives object-cache flushes and releases on worker exit.
        $handle = fopen( $dir . '/.build.lock', 'c' );
        if ( ! $handle ) return false;
        if ( flock( $handle, $wait ? LOCK_EX : LOCK_EX | LOCK_NB ) ) return $handle;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local lock handle.
        fclose( $handle );
        return false;
    }

    private static function unlock( $handle ): void {
        flock( $handle, LOCK_UN );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local lock handle.
        fclose( $handle );
    }

    private static function failed( string $message ): void {
        $history = get_option( self::HISTORY, [] );
        array_unshift( $history, [ 'time' => time(), 'message' => $message ] );
        update_option( self::HISTORY, array_slice( $history, 0, 10 ), false );
        update_option( self::ERROR, $message, false );
    }

    public static function stop(): void {
        if ( ! is_dir( dirname( self::path() ) ) ) return;
        $lock = self::lock( true );
        if ( ! $lock ) {
            self::failed( __( 'The feed directory is not writable.', 'smt-toolkit' ) );
            return;
        }
        try {
            self::discard();
            foreach ( [ self::path(), self::legacy_path(), self::legacy_path() . '.part' ] as $path ) {
                if ( is_file( $path ) && ! wp_delete_file( $path ) ) {
                    self::failed( __( 'The feed directory is not writable.', 'smt-toolkit' ) );
                    return;
                }
            }
            delete_option( self::STATUS );
            delete_option( self::ERROR );
        } finally {
            self::unlock( $lock );
        }
    }

    private static function discard(): void {
        wp_delete_file( self::path() . '.part' );
        delete_option( self::JOB );
    }

    public static function run(): void {
        $lock = self::lock( false );
        if ( ! $lock ) {
            if ( ! wp_is_writable( dirname( self::path() ) ) ) {
                self::failed( __( 'The feed directory is not writable.', 'smt-toolkit' ) );
            }
            return;
        }
        try {
            $settings = SMTTOOL_Product_Feeds_Module::settings();
            if ( ! $settings['enabled'] || ! wp_next_scheduled( SMTTOOL_Product_Feeds_Module::HOURLY ) ) return;
            $revision = get_option( SMTTOOL_Product_Feeds_Module::REVISION, '' );
            $job = get_option( self::JOB, [] );
            $status = get_option( self::STATUS, [] );
            $file = self::path();
            $part = $file . '.part';
            clearstatcache( true, $part );
            $config = md5( wp_json_encode( $settings ) );
            if ( $job && ( $job['config'] !== $config || ! is_file( $part ) || filesize( $part ) !== $job['bytes'] ) ) {
                self::discard();
                $job = [];
            }
            if ( ! $job && ! is_file( self::legacy_path() ) && is_file( $file ) && filesize( $file ) === ( $status['bytes'] ?? 0 ) && ( $status['revision'] ?? null ) === $revision
                && ( $status['config'] ?? '' ) === $config && $status['time'] > time() - DAY_IN_SECONDS ) return;

            if ( ! class_exists( 'XMLWriter' ) || ! class_exists( 'XMLReader' ) ) {
                throw new RuntimeException( __( 'Enable PHP XMLWriter and XMLReader to generate feeds.', 'smt-toolkit' ) );
            }
            if ( 'UAH' !== get_option( 'woocommerce_currency' ) ) {
                throw new RuntimeException( __( 'The store currency must be UAH.', 'smt-toolkit' ) );
            }
            require_once __DIR__ . '/class-product-feeds-yml.php';
            $writer = new SMTTOOL_Product_Feeds_YML( $settings );
            $xml = '';
            if ( ! $job ) {
                $job = [
                    'revision' => $revision, 'config' => $config, 'started' => microtime( true ),
                    'cursor' => 0, 'bytes' => 0, 'exported' => 0, 'skipped' => 0, 'reasons' => [], 'samples' => [],
                ];
                $xml = $writer->header();
            }
            $posts = self::products( $job['cursor'] );
            $more = count( $posts ) > self::SIZE;
            if ( $more ) array_pop( $posts );
            if ( $posts ) {
                update_post_caches( $posts, 'any', true, true );
                $ids = wp_list_pluck( $posts, 'ID' );
                self::prime_related( $posts, $ids );
                $xml .= $writer->offers( $ids, $job );
                $job['cursor'] = (int) end( $ids );
            }
            if ( ! $more ) $xml .= "</offers></shop></yml_catalog>\n";
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Append only the completed batch under the exclusive build lock.
            if ( file_put_contents( $part, $xml, $job['bytes'] ? FILE_APPEND : 0 ) !== strlen( $xml ) ) {
                throw new RuntimeException( __( 'Could not write the feed.', 'smt-toolkit' ) );
            }
            $job['bytes'] += strlen( $xml );
            if ( $more ) {
                if ( ! update_option( self::JOB, $job, false ) ) throw new RuntimeException( __( 'Could not save feed progress.', 'smt-toolkit' ) );
                SMTTOOL_Product_Feeds_Module::queue();
                return;
            }
            if ( ! self::validate( $part, $job['exported'] ) ) {
                throw new RuntimeException( __( 'YML validation failed.', 'smt-toolkit' ) );
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory rename publishes the complete file atomically without removing the previous one first.
            if ( ! rename( $part, $file ) ) throw new RuntimeException( __( 'Could not publish the feed.', 'smt-toolkit' ) );
            clearstatcache( true, $file );
            $job['previous_count'] = $status['exported'] ?? 0;
            $job['time'] = time();
            $job['duration'] = round( microtime( true ) - $job['started'], 2 );
            update_option( self::STATUS, $job, false );
            delete_option( self::JOB );
            delete_option( self::ERROR );
            foreach ( [ self::legacy_path(), self::legacy_path() . '.part' ] as $legacy ) {
                if ( is_file( $legacy ) ) wp_delete_file( $legacy );
            }
        } catch ( Throwable $failure ) {
            self::discard();
            self::failed( $failure->getMessage() );
        } finally {
            self::unlock( $lock );
        }
    }

    private static function products( int $cursor ): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read a bounded live ID range, including variations, without OFFSET drift during imports.
        $posts = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM %i WHERE ID > %d AND post_status = 'publish'
             AND post_type IN ('product','product_variation') ORDER BY ID LIMIT %d",
            $wpdb->posts, $cursor, self::SIZE + 1
        ) );
        if ( $wpdb->last_error ) throw new RuntimeException( __( 'Could not read the product catalog.', 'smt-toolkit' ) );
        return $posts;
    }

    private static function prime_related( array $posts, array $ids ): void {
        $parents = array_unique( array_filter( wp_list_pluck( $posts, 'post_parent' ) ) );
        if ( $parents ) {
            get_posts( [
                'post_type' => 'product', 'post_status' => 'publish',
                'post__in' => $parents, 'numberposts' => count( $parents ),
            ] );
        }
        $images = [];
        foreach ( array_merge( $ids, $parents ) as $id ) {
            $image = (int) get_post_meta( $id, '_thumbnail_id', true );
            if ( $image ) $images[ $image ] = $image;
        }
        if ( $images ) {
            get_posts( [
                'post_type' => 'attachment', 'post_status' => 'inherit', 'update_post_term_cache' => false,
                'post__in' => array_values( $images ), 'numberposts' => count( $images ),
            ] );
        }
    }

    private static function valid_url( string $url ): bool {
        if ( preg_match( '/[\x00-\x20\x7f]/', $url ) ) return false;
        $parts = wp_parse_url( $url );
        return ! empty( $parts['host'] ) && in_array( strtolower( $parts['scheme'] ?? '' ), [ 'https', 'http' ], true )
            && ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
            && false !== filter_var( 'https://' . $parts['host'], FILTER_VALIDATE_URL );
    }

    public static function validate( string $path, int $expected ): bool {
        require_once __DIR__ . '/class-product-feeds-yml.php';
        if ( ! is_file( $path ) || ! class_exists( 'XMLReader' ) ) return false;
        $internal = libxml_use_internal_errors( true );
        libxml_clear_errors();
        $reader = new XMLReader();
        $count = 0;
        $closed = false;
        $categories = [];
        $fields = [];
        $previous = 0;
        try {
            if ( ! $reader->open( $path, null, LIBXML_NONET ) ) return false;
            while ( $reader->read() ) {
                if ( XMLReader::DOC_TYPE === $reader->nodeType ) return false;
                if ( XMLReader::ELEMENT === $reader->nodeType && 'category' === $reader->name ) {
                    $categories[ $reader->getAttribute( 'id' ) ] = true;
                }
                if ( XMLReader::ELEMENT === $reader->nodeType && 'offer' === $reader->name ) {
                    $id = (int) $reader->getAttribute( 'id' );
                    if ( 3 !== $reader->depth || $id <= $previous || $reader->isEmptyElement ) return false;
                    $previous = $id;
                    $fields = [];
                }
                if ( 4 === $reader->depth && XMLReader::ELEMENT === $reader->nodeType ) {
                    $fields[ $reader->name ] = trim( $reader->readString() );
                }
                if ( XMLReader::END_ELEMENT === $reader->nodeType && 'offer' === $reader->name ) {
                    if ( empty( $fields['vendor'] ) || empty( $fields['model'] ) || ! self::valid_url( $fields['url'] ?? '' )
                        || ( isset( $fields['picture'] ) && ! self::valid_url( $fields['picture'] ) )
                        || ( isset( $fields['barcode'] ) && ! SMTTOOL_Product_Feeds_YML::valid_gtin( $fields['barcode'] ) )
                        || ! isset( $categories[ $fields['categoryId'] ?? '' ] ) || 'UAH' !== ( $fields['currencyId'] ?? '' )
                        || (float) ( $fields['price'] ?? 0 ) <= 0 ) return false;
                    ++$count;
                }
                if ( 0 === $reader->depth && XMLReader::END_ELEMENT === $reader->nodeType && 'yml_catalog' === $reader->name ) $closed = true;
            }
            return $closed && $count === $expected && ! libxml_get_last_error();
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors( $internal );
        }
    }
}
