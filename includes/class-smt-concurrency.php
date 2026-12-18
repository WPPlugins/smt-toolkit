<?php
defined( 'ABSPATH' ) || exit;

/** Database-backed coordination, independent of the object-cache backend. */
final class SMTTOOL_Concurrency {
    private static int $depth = 0;
    private static array $pending_releases = [];
    private static array $finalizers = [];

    public static function acquire( string $resource, int $ttl = 900 ): ?array {
        global $wpdb;
        $key = 'smttool_lock_v2_' . hash( 'sha256', $resource );
        if ( self::$depth && isset( self::$pending_releases[$key] ) ) {
            $lock = self::$pending_releases[$key];
            unset( self::$pending_releases[$key] );
            return $lock;
        }
        $value = ( time() + $ttl ) . ':' . wp_generate_uuid4();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $old = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
        if ( null !== $old && (int) $old < time() ) {
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $old ) );
        }
        $ok = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $value ) );
        // phpcs:enable
        return 1 === $ok ? [ $key, $value ] : null;
    }

    public static function release( ?array $lock ): void {
        if ( ! $lock ) return;
        if ( self::$depth ) { self::$pending_releases[$lock[0]] = $lock; return; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compare ownership atomically; these private rows never use the option cache.
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $lock[0], $lock[1] ) );
    }

    /** Reserve before work, not after it. A database failure denies the request. */
    public static function reserve( string $resource, int $limit, int $seconds ): bool {
        global $wpdb;
        $expiry = ( (int) floor( time() / $seconds ) + 1 ) * $seconds;
        $key = 'smttool_rate_v2_' . $expiry . '_' . hash( 'sha256', $resource );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $key ) );
        $ok = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $key, $limit ) );
        // phpcs:enable
        return 1 === $ok;
    }

    public static function cleanup(): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bounded removal of expired private counters only.
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(SUBSTRING(option_name, 17), '_', 1) AS UNSIGNED) < %d LIMIT 5000", $wpdb->esc_like( 'smttool_rate_v2_' ) . '%', time() ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Recover abandoned leases, never active owners.
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 5000", $wpdb->esc_like( 'smttool_lock_v2_' ) . '%', time() ) );
    }

    public static function count( string $resource, int $seconds ): int {
        global $wpdb;
        $expiry = ( (int) floor( time() / $seconds ) + 1 ) * $seconds;
        $key = 'smttool_rate_v2_' . $expiry . '_' . hash( 'sha256', $resource );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Always read the same authoritative counter used by reserve().
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
    }

    public static function after_transaction( callable $callback ): void {
        if ( self::$depth ) self::$finalizers[] = $callback;
        else $callback();
    }

    /** Savepoints preserve an outer CRM transaction when hooks update rewards. */
    public static function transaction( callable $work ) {
        global $wpdb;
        $level = self::$depth++;
        $savepoint = 'smttool_tx_' . $level;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
        if ( false === $wpdb->query( $level ? $wpdb->prepare( 'SAVEPOINT %i', $savepoint ) : 'START TRANSACTION' ) ) {
            --self::$depth;
            throw new RuntimeException( 'Could not start transaction.' );
        }
        try {
            $result = $work();
            if ( false === $wpdb->query( $level ? $wpdb->prepare( 'RELEASE SAVEPOINT %i', $savepoint ) : 'COMMIT' ) ) throw new RuntimeException( 'Could not commit transaction.' );
            return $result;
        } catch ( Throwable $error ) {
            $wpdb->query( $level ? $wpdb->prepare( 'ROLLBACK TO SAVEPOINT %i', $savepoint ) : 'ROLLBACK' );
            throw $error;
        } finally {
            --self::$depth;
            if ( ! self::$depth ) {
                $locks = self::$pending_releases; self::$pending_releases = [];
                $callbacks = self::$finalizers; self::$finalizers = [];
                try { foreach ( $callbacks as $callback ) $callback(); }
                finally { foreach ( $locks as $lock ) self::release( $lock ); }
            }
        }
        // phpcs:enable
    }
}
