<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-smt-concurrency.php';

/**
 * Unified cache layer for SMT Toolkit.
 *
 * Three tiers:
 *  1. In-memory  - static array, lives for the duration of the request (zero I/O).
 *                  Always safe: cleared automatically at end of request.
 *
 *  2. Object     - WP object cache (wp_cache_*).
 *                  Without a persistent backend: in-process, cleared each request.
 *                  With a persistent backend (SiteGround Speed Optimizer object cache,
 *                  Redis, or Memcached): data persists BETWEEN requests.
 *                  ⚠ When using set_cached() / remember_cached(), always call
 *                  forget_cached() in the corresponding update/delete path so stale
 *                  data is never served from a persistent object cache.
 *                  ⚠ Avoid ttl=0 with a persistent backend - it means "never expire".
 *
 *  3. Transient  - always DB-backed (or redirected to the object cache by SiteGround /
 *                  WP object-cache drop-ins). Survives across requests. TTL required.
 *                  Safe with SiteGround: transients with a TTL expire normally even
 *                  when the object cache backend stores them.
 *
 * SiteGround Speed Optimizer compatibility notes:
 *  - Static cache  : Full-page HTML for anonymous users. No interaction with SMTTOOL_Cache.
 *  - Dynamic cache : Nginx/FastCGI cache of PHP output. WP REST responses already carry
 *                    Cache-Control: no-cache headers; AJAX (admin-ajax.php) is excluded.
 *  - Object cache  : Memcached/Redis drop-in. Tiers 2 and 3 benefit from this;
 *                    Tier 1 is unaffected. Call forget_cached() after every write
 *                    that bypasses WP's meta/option API (e.g. direct $wpdb queries).
 */
class SMTTOOL_Cache {

	private const GROUP = 'smttool';

	/** @var array<string,mixed> */
	private static array $store = [];

	/* ------------------------------------------------------------------
	 * TIER 1 - In-memory
	 * ------------------------------------------------------------------ */

	public static function has( string $key ): bool {
		return array_key_exists( $key, self::$store );
	}

	/** @return mixed|null  null when key absent */
	public static function get( string $key ) {
		return self::$store[ $key ] ?? null;
	}

	/** @param mixed $value */
	public static function set( string $key, $value ): void {
		self::$store[ $key ] = $value;
	}

	public static function forget( string $key ): void {
		unset( self::$store[ $key ] );
	}

	/**
	 * Flush all in-memory entries, or only those whose key starts with $prefix.
	 */
	public static function flush( string $prefix = '' ): void {
		if ( $prefix === '' ) {
			self::$store = [];
			return;
		}
		foreach ( array_keys( self::$store ) as $k ) {
			if ( str_starts_with( $k, $prefix ) ) {
				unset( self::$store[ $k ] );
			}
		}
	}

	/**
	 * Get value, or compute via $callback and store in memory.
	 *
	 * @param  callable(): mixed $callback
	 * @return mixed
	 */
	public static function remember( string $key, callable $callback ) {
		if ( ! self::has( $key ) ) {
			self::$store[ $key ] = $callback();
		}
		return self::$store[ $key ];
	}

	/* ------------------------------------------------------------------
	 * TIER 2 - WP Object Cache
	 * ------------------------------------------------------------------ */

	/** @param mixed $value */
	public static function set_cached( string $key, $value, int $ttl = 0, string $group = self::GROUP ): void {
		wp_cache_set( $key, $value, $group, $ttl );
	}

	public static function forget_cached( string $key, string $group = self::GROUP ): void {
		wp_cache_delete( $key, $group );
	}

	/**
	 * Get from object cache, or compute via $callback and store.
	 *
	 * @param  callable(): mixed $callback
	 * @return mixed
	 */
	public static function remember_cached( string $key, callable $callback, int $ttl = 0, string $group = self::GROUP ) {
		$found = false;
		$value = wp_cache_get( $key, $group, false, $found );
		if ( $found ) {
			return $value;
		}
		$value = $callback();
		wp_cache_set( $key, $value, $group, $ttl );
		return $value;
	}

	/* ------------------------------------------------------------------
	 * TIER 3 - Transient (always DB-backed, cross-request)
	 * ------------------------------------------------------------------ */

	/** @return mixed|false  false when absent or expired */
	public static function get_transient( string $key ) {
		return get_transient( $key );
	}

	/** @param mixed $value */
	public static function set_transient( string $key, $value, int $ttl ): bool {
		return (bool) set_transient( $key, $value, $ttl );
	}

	public static function delete_transient( string $key ): bool {
		return (bool) delete_transient( $key );
	}

	/**
	 * Get from transient, or compute via $callback and store.
	 *
	 * @param  callable(): mixed $callback
	 * @return mixed
	 */
	public static function remember_transient( string $key, callable $callback, int $ttl ) {
		$value = get_transient( $key );
		if ( $value !== false ) {
			return $value;
		}
		$value = $callback();
		set_transient( $key, $value, $ttl );
		return $value;
	}
}
