<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Social_Token_Refresh {

	const HOOK             = 'smttool_social_token_refresh';
	const REFRESH_INTERVAL = 45 * DAY_IN_SECONDS;
	const LOCK_OPTION      = 'smttool_social_token_refresh_lock';
	const LOCK_TTL         = 3600;

	public static function init(): void {
		add_action( self::HOOK, [ __CLASS__, 'refresh_due_tokens' ] );

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	public static function refresh_due_tokens(): void {

		// Serialise — daily cron + an ad-hoc trigger can overlap and would
		// both read+write the same social options blob.
		if ( ! self::acquire_refresh_lock() ) {
			return;
		}

		try {
			self::do_refresh_due_tokens();
		} finally {
			self::release_refresh_lock();
		}
	}

	private static function acquire_refresh_lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', 'no' ) ) {
			return true;
		}

		$started = (int) get_option( self::LOCK_OPTION, 0 );
		if ( ! $started || ( time() - $started ) > self::LOCK_TTL ) {
			delete_option( self::LOCK_OPTION );
			return (bool) add_option( self::LOCK_OPTION, time(), '', 'no' );
		}

		return false;
	}

	private static function release_refresh_lock(): void {
		delete_option( self::LOCK_OPTION );
	}

	private static function do_refresh_due_tokens(): void {
		$settings = SMTTOOL_Data_Provider::get_social();
		$ps       = is_array( $settings['post_share'] ?? null ) ? $settings['post_share'] : [];
		$enabled  = is_array( $ps['enabled'] ?? null ) ? $ps['enabled'] : [];
		$changed  = false;
		$now      = time();

		foreach ( [ 'facebook', 'threads', 'twitter', 'linkedin', 'tumblr' ] as $provider ) {
			if ( empty( $enabled[ $provider ] ) ) {
				continue;
			}

			$cfg = is_array( $ps[ $provider ] ?? null ) ? $ps[ $provider ] : [];
			if ( ! self::is_due( $cfg, $now ) ) {
				continue;
			}

			$result = self::refresh_provider( $provider, $cfg, $settings );
			$ps[ $provider ]['token_refresh_checked'] = $now;
			$ps[ $provider ]['token_refresh_status']  = $result['status'];
			$ps[ $provider ]['token_refresh_message'] = $result['message'];

			if ( ! empty( $result['data'] ) && is_array( $result['data'] ) ) {
				foreach ( $result['data'] as $key => $value ) {
					$ps[ $provider ][ $key ] = $value;
				}
				$ps[ $provider ]['token_refreshed'] = $now;
				if ( ! empty( $result['expires_in'] ) ) {
					$ps[ $provider ]['token_expires_at'] = $now + absint( $result['expires_in'] );
				}

				if ( 'facebook' === $provider && ! empty( $result['data']['access_token'] ) && class_exists( 'SMTTOOL_Social_Instagram' ) ) {
					SMTTOOL_Social_Instagram::flush_feed_cache();
				}
			}

			$changed = true;
		}

		// Mastodon tokens do not expire automatically, so record that the check ran.
		if ( ! empty( $enabled['mastodon'] ) && self::is_due( $ps['mastodon'] ?? [], $now ) ) {
			$ps['mastodon']['token_refresh_checked'] = $now;
			$ps['mastodon']['token_refresh_status']  = 'skipped';
			$ps['mastodon']['token_refresh_message'] = __( 'Mastodon access tokens do not expire automatically; refresh is not required.', 'smt-toolkit' );
			$changed = true;
		}

		if ( $changed ) {
			$settings['post_share'] = $ps;
			SMTTOOL_Data_Provider::update_social( $settings );
		}
	}

	private static function is_due( array $cfg, int $now ): bool {
		// Anchor only to last successful refresh / admin save — NEVER to the
		// last "check" timestamp, otherwise a failing endpoint that stamps
		// token_refresh_checked = $now would lock retries out for the full
		// REFRESH_INTERVAL (45 days), turning a transient error into a
		// permanent stale token.
		$last = absint( $cfg['token_refreshed'] ?? 0 );
		if ( ! $last ) {
			$last = absint( $cfg['token_updated'] ?? 0 );
		}

		return ! $last || ( $now - $last ) >= self::REFRESH_INTERVAL;
	}

	private static function refresh_provider( string $provider, array $cfg, array $settings ): array {
		switch ( $provider ) {
			case 'facebook':
				return self::refresh_facebook_page( $cfg, $settings );
			case 'threads':
				return self::refresh_threads( $cfg );
			case 'twitter':
				return self::refresh_twitter( $cfg );
			case 'linkedin':
				return self::refresh_linkedin( $cfg );
			case 'tumblr':
				return self::refresh_tumblr( $cfg );
		}

		return self::skipped( __( 'Provider does not support automatic token refresh.', 'smt-toolkit' ) );
	}

	private static function refresh_facebook_page( array $cfg, array $settings ): array {
		$token      = trim( $cfg['access_token'] ?? '' );
		$page_id    = trim( $cfg['page_id'] ?? '' );
		$social_fb  = $settings['social_login']['facebook'] ?? [];
		$app_id     = trim( $cfg['app_id'] ?? ( $social_fb['app_id'] ?? '' ) );
		$app_secret = trim( $cfg['app_secret'] ?? ( $social_fb['app_secret'] ?? '' ) );

		if ( ! $token || ! $app_id || ! $app_secret ) {
			return self::skipped( __( 'Missing Facebook Page token or app credentials.', 'smt-toolkit' ) );
		}

		$exchange = wp_remote_get( add_query_arg( [
			'grant_type'        => 'fb_exchange_token',
			'client_id'         => $app_id,
			'client_secret'     => $app_secret,
			'fb_exchange_token' => $token,
		], 'https://graph.facebook.com/v25.0/oauth/access_token' ), [ 'timeout' => 15 ] );

		$exchange_result = self::token_result( $exchange, 'access_token' );
		if ( 'success' !== ( $exchange_result['status'] ?? '' ) || empty( $exchange_result['data']['access_token'] ) ) {
			return $exchange_result;
		}

		$extended_token = (string) $exchange_result['data']['access_token'];
		$page_token     = $page_id ? self::resolve_page_access_token( $page_id, $extended_token ) : '';
		$final_token    = $page_token ?: $extended_token;

		return [
			'status'     => 'success',
			'message'    => $page_token
				? __( 'Facebook Page token refreshed.', 'smt-toolkit' )
				: __( 'Facebook token refreshed; Page token could not be resolved separately.', 'smt-toolkit' ),
			'data'       => [ 'access_token' => sanitize_text_field( $final_token ) ],
			'expires_in' => absint( $exchange_result['expires_in'] ?? 0 ),
		];
	}

	private static function resolve_page_access_token( string $page_id, string $access_token ): string {
		$response = wp_remote_get( add_query_arg( [
			'fields'       => 'id,access_token',
			'access_token' => $access_token,
		], 'https://graph.facebook.com/v25.0/me/accounts' ), [ 'timeout' => 15 ] );

		if ( ! is_wp_error( $response ) ) {
			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( $status >= 200 && $status < 300 && is_array( $body['data'] ?? null ) ) {
				foreach ( $body['data'] as $page ) {
					if ( (string) ( $page['id'] ?? '' ) === $page_id && ! empty( $page['access_token'] ) ) {
						return sanitize_text_field( (string) $page['access_token'] );
					}
				}
			}
		}

		$response = wp_remote_get( add_query_arg( [
			'fields'       => 'access_token',
			'access_token' => $access_token,
		], 'https://graph.facebook.com/v25.0/' . rawurlencode( $page_id ) ), [ 'timeout' => 15 ] );

		if ( is_wp_error( $response ) ) {
			return '';
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && is_array( $body ) && ! empty( $body['access_token'] ) ) {
			return sanitize_text_field( (string) $body['access_token'] );
		}

		return '';
	}

	private static function refresh_threads( array $cfg ): array {
		$token = trim( $cfg['access_token'] ?? '' );
		if ( ! $token ) {
			return self::skipped( __( 'Missing Threads access token.', 'smt-toolkit' ) );
		}

		$response = wp_remote_get( add_query_arg( [
			'grant_type'   => 'th_refresh_token',
			'access_token' => $token,
		], 'https://graph.threads.net/refresh_access_token' ), [ 'timeout' => 15 ] );

		return self::token_result( $response, 'access_token' );
	}

	private static function refresh_twitter( array $cfg ): array {
		$client_id     = trim( $cfg['client_id'] ?? '' );
		$client_secret = trim( $cfg['client_secret'] ?? '' );
		$refresh_token = trim( $cfg['refresh_token'] ?? '' );

		if ( ! $client_id || ! $refresh_token ) {
			return self::skipped( __( 'Missing X / Twitter client ID or refresh token.', 'smt-toolkit' ) );
		}

		$args = [
			'timeout' => 15,
			'headers' => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
			'body'    => [
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
				'client_id'     => $client_id,
			],
		];

		if ( $client_secret ) {
			$args['headers']['Authorization'] = 'Basic ' . base64_encode( $client_id . ':' . $client_secret ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$response = wp_remote_post( 'https://api.x.com/2/oauth2/token', $args );

		return self::token_result( $response, 'access_token', 'refresh_token' );
	}

	private static function refresh_linkedin( array $cfg ): array {
		$client_id     = trim( $cfg['client_id'] ?? '' );
		$client_secret = trim( $cfg['client_secret'] ?? '' );
		$refresh_token = trim( $cfg['refresh_token'] ?? '' );

		if ( ! $client_id || ! $client_secret || ! $refresh_token ) {
			return self::skipped( __( 'Missing LinkedIn client credentials or refresh token.', 'smt-toolkit' ) );
		}

		$response = wp_remote_post( 'https://www.linkedin.com/oauth/v2/accessToken', [
			'timeout' => 15,
			'body'    => [
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
			],
		] );

		return self::token_result( $response, 'access_token', 'refresh_token' );
	}

	private static function refresh_tumblr( array $cfg ): array {
		$client_id     = trim( $cfg['consumer_key'] ?? '' );
		$client_secret = trim( $cfg['consumer_secret'] ?? '' );
		$refresh_token = trim( $cfg['refresh_token'] ?? '' );

		if ( ! $client_id || ! $client_secret || ! $refresh_token ) {
			return self::skipped( __( 'Missing Tumblr OAuth2 client credentials or refresh token.', 'smt-toolkit' ) );
		}

		$response = wp_remote_post( 'https://api.tumblr.com/v2/oauth2/token', [
			'timeout' => 15,
			'body'    => [
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
			],
		] );

		return self::token_result( $response, 'access_token', 'refresh_token' );
	}

	private static function token_result( $response, string $access_key, string $refresh_key = '' ): array {
		if ( is_wp_error( $response ) ) {
			return self::error( $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status < 200 || $status >= 300 || ! is_array( $body ) ) {
			return self::error( self::extract_error_message( $body, $status ) );
		}

		if ( empty( $body[ $access_key ] ) ) {
			return self::error( __( 'Refresh response did not include an access token.', 'smt-toolkit' ) );
		}

		$data = [
			'access_token' => sanitize_text_field( (string) $body[ $access_key ] ),
		];

		if ( $refresh_key && ! empty( $body[ $refresh_key ] ) ) {
			$data['refresh_token'] = sanitize_text_field( (string) $body[ $refresh_key ] );
		}

		return [
			'status'     => 'success',
			'message'    => __( 'Token refreshed.', 'smt-toolkit' ),
			'data'       => $data,
			'expires_in' => absint( $body['expires_in'] ?? 0 ),
		];
	}

	private static function extract_error_message( $body, int $status ): string {
		$message = '';
		if ( is_array( $body ) ) {
			$error   = $body['error'] ?? null;
			$message = $body['error_description']
				?? $body['message']
				?? ( is_array( $error ) ? ( $error['message'] ?? null ) : null )
				?? ( is_string( $error ) ? $error : null )
				?? '';
		}

		$message = sanitize_text_field( wp_strip_all_tags( (string) $message ) );

		/* translators: %d: HTTP status code returned by the remote token endpoint. */
		return $message ?: sprintf( __( 'Token refresh failed with HTTP %d.', 'smt-toolkit' ), $status );
	}

	private static function skipped( string $message ): array {
		return [ 'status' => 'skipped', 'message' => $message ];
	}

	private static function error( string $message ): array {
		return [ 'status' => 'error', 'message' => $message ];
	}
}
