<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Disable native Google tracking before the integration registers its assets.
 */
class SMTTOOL_Store_Settings_Analytics {

	public static function init(): void {
		add_filter( 'woocommerce_gla_disable_gtag_tracking', [ __CLASS__, 'disable_google_tracking' ], PHP_INT_MAX );
		add_filter( 'pre_schedule_event', [ __CLASS__, 'block_facebook_wp_cron' ], PHP_INT_MAX, 3 );
		add_filter( 'pre_reschedule_event', [ __CLASS__, 'block_facebook_wp_cron' ], PHP_INT_MAX, 3 );
		add_filter( 'pre_as_enqueue_async_action', [ __CLASS__, 'block_facebook_async_action' ], PHP_INT_MAX, 6 );
		add_filter( 'pre_as_schedule_single_action', [ __CLASS__, 'block_facebook_scheduled_action' ], PHP_INT_MAX, 7 );
		add_filter( 'pre_as_schedule_recurring_action', [ __CLASS__, 'block_facebook_recurring_action' ], PHP_INT_MAX, 8 );
		add_action( 'init', [ __CLASS__, 'cleanup_disabled_facebook_heartbeats' ], PHP_INT_MAX );
	}

	public static function disable_google_tracking( bool $disabled ): bool {
		if ( ! self::is_enabled( 'google_enabled' ) ) {
			return $disabled;
		}

		return self::is_excluded_request() ? $disabled : true;
	}

	public static function block_facebook_wp_cron( $pre, $event, $wp_error ) {
		if (
			is_object( $event ) &&
			isset( $event->hook ) &&
			in_array( $event->hook, self::disabled_facebook_wp_cron_hooks(), true )
		) {
			return false;
		}
		return $pre;
	}

	public static function block_facebook_async_action( $pre, $hook ) {
		return in_array( $hook, self::disabled_facebook_action_hooks(), true ) ? 0 : $pre;
	}

	public static function block_facebook_scheduled_action( $pre, $timestamp, $hook ) {
		return in_array( $hook, self::disabled_facebook_action_hooks(), true ) ? 0 : $pre;
	}

	public static function block_facebook_recurring_action( $pre, $timestamp, $interval, $hook ) {
		return in_array( $hook, self::disabled_facebook_action_hooks(), true ) ? 0 : $pre;
	}

	public static function cleanup_disabled_facebook_heartbeats(): void {
		$intervals = self::disabled_facebook_heartbeat_intervals();
		$signature = md5( implode( '|', $intervals ) );
		if ( get_option( 'smttool_facebook_heartbeat_cleanup_signature', '' ) === $signature ) {
			return;
		}

		foreach ( $intervals as $interval ) {
			wp_clear_scheduled_hook( "facebook_for_woocommerce_{$interval}_heartbeat_cron" );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( "facebook_for_woocommerce_{$interval}_heartbeat" );
			}
		}
		if ( empty( $intervals ) || function_exists( 'as_unschedule_all_actions' ) ) {
			update_option( 'smttool_facebook_heartbeat_cleanup_signature', $signature, false );
		}
	}

	private static function disabled_facebook_wp_cron_hooks(): array {
		return array_map(
			static fn( string $interval ): string => "facebook_for_woocommerce_{$interval}_heartbeat_cron",
			self::disabled_facebook_heartbeat_intervals()
		);
	}

	private static function disabled_facebook_action_hooks(): array {
		return array_map(
			static fn( string $interval ): string => "facebook_for_woocommerce_{$interval}_heartbeat",
			self::disabled_facebook_heartbeat_intervals()
		);
	}

	private static function disabled_facebook_heartbeat_intervals(): array {
		if ( ! SMTTOOL_Data_Provider::is_module_enabled( 'store_settings' ) ) {
			return [];
		}
		$options   = SMTTOOL_Data_Provider::get_store_settings();
		$analytics = $options['analytics'] ?? [];
		$disabled  = is_array( $analytics )
			? (array) ( $analytics['facebook_disabled_heartbeats'] ?? [ '5_minute', 'hourly' ] )
			: [];
		return array_values( array_intersect( [ '5_minute', 'hourly', 'daily' ], array_map( 'sanitize_key', $disabled ) ) );
	}

	private static function is_enabled( string $key ): bool {
		if ( is_admin() || is_user_logged_in() || ! SMTTOOL_Data_Provider::is_module_enabled( 'store_settings' ) ) {
			return false;
		}

		$options   = SMTTOOL_Data_Provider::get_store_settings();
		$analytics = $options['analytics'] ?? [];
		return is_array( $analytics ) && ! empty( $analytics[ $key ] );
	}

	private static function is_excluded_request(): bool {
		$options   = SMTTOOL_Data_Provider::get_store_settings();
		$analytics = $options['analytics'] ?? [];

		if ( ! is_array( $analytics ) || empty( $analytics['exclude_pages'] ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		$request_path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$request_path = '/' . trim( $request_path, '/' ) . '/';

		foreach ( self::excluded_page_paths() as $path ) {
			if ( $path && str_starts_with( $request_path, $path ) ) {
				return true;
			}
		}

		return false;
	}

	private static function excluded_page_paths(): array {
		$paths = [ '/cart/', '/checkout/', '/account/', '/my-account/' ];

		foreach ( [ 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id' ] as $option ) {
			$page_id = absint( get_option( $option ) );
			if ( ! $page_id ) {
				continue;
			}

			$path = self::get_page_path( $page_id );
			if ( $path ) {
				$paths[] = '/' . trim( $path, '/' ) . '/';
			}
		}

		return array_values( array_unique( $paths ) );
	}

	private static function get_page_path( int $page_id ): string {
		if ( function_exists( 'get_page_uri' ) ) {
			$uri = get_page_uri( $page_id );
			if ( is_string( $uri ) && '' !== $uri ) {
				return $uri;
			}
		}

		$page = get_post( $page_id );
		return $page instanceof WP_Post ? (string) $page->post_name : '';
	}
}
