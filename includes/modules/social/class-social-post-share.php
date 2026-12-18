<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Social_Post_Share {

	const SHARE_HOOK           = 'smttool_social_post_share_async';
	const THREADS_PUBLISH_HOOK = 'smttool_social_threads_publish_async';
	const LOG_META             = '_smttool_social_share_log';
	const TWITTER_REFRESH_LOCK = 'smttool_social_twitter_refresh_lock';

	public static function init(): void {
		add_action( 'transition_post_status', [ __CLASS__, 'on_publish' ], 10, 3 );
		add_action( self::SHARE_HOOK, [ __CLASS__, 'process_async_share' ], 10, 1 );
		add_action( self::THREADS_PUBLISH_HOOK, [ __CLASS__, 'process_threads_publish' ], 10, 4 );
	}

	/**
	 * Schedule social sharing after first publish instead of blocking the publish request.
	 *
	 * @param string   $new_status New post status.
	 * @param string   $old_status Previous post status.
	 * @param \WP_Post $post       Post object.
	 */
	public static function on_publish( string $new_status, string $old_status, \WP_Post $post ): void {

		if ( $new_status !== 'publish' ) {
			return;
		}

		if ( $old_status === 'publish' ) {
			return;
		}

		if ( ! in_array( $post->post_type, [ 'post', 'product' ], true ) ) {
			return;
		}

		if ( ! wp_next_scheduled( self::SHARE_HOOK, [ $post->ID ] ) ) {
			wp_schedule_single_event( time() + 10, self::SHARE_HOOK, [ $post->ID ] );
		}
	}

	public static function process_async_share( int $post_id ): void {

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || $post->post_status !== 'publish' ) {
			return;
		}

		if ( ! in_array( $post->post_type, [ 'post', 'product' ], true ) ) {
			return;
		}

		$settings = SMTTOOL_Data_Provider::get_social();
		$ps       = $settings['post_share'] ?? [];
		$enabled  = $ps['enabled'] ?? [];

		if ( empty( $enabled ) ) {
			return;
		}

		$url     = get_permalink( $post );
		$title   = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$message = $title . ' ' . $url;
		$results = [];

		if ( ! empty( $enabled['facebook'] ) ) {
			$results['facebook'] = self::share_facebook( $ps['facebook'] ?? [], $url, $title );
		}

		if ( ! empty( $enabled['twitter'] ) ) {
			$results['twitter'] = self::share_twitter( $ps['twitter'] ?? [], $message );
		}

		if ( ! empty( $enabled['threads'] ) ) {
			$results['threads'] = self::share_threads( $ps['threads'] ?? [], $message, $post->ID );
		}

		if ( ! empty( $enabled['linkedin'] ) ) {
			$results['linkedin'] = self::share_linkedin( $ps['linkedin'] ?? [], $url, $title );
		}

		if ( ! empty( $enabled['tumblr'] ) ) {
			$results['tumblr'] = self::share_tumblr( $ps['tumblr'] ?? [], $url, $title );
		}

		if ( ! empty( $enabled['mastodon'] ) ) {
			$results['mastodon'] = self::share_mastodon( $ps['mastodon'] ?? [], $message );
		}

		self::append_share_log( $post_id, $results );
	}

	/* ------------------------------------------------------------------
	 * Provider implementations
	 * ------------------------------------------------------------------ */

	private static function share_facebook( array $cfg, string $url, string $title ): array {

		$page_id      = trim( $cfg['page_id'] ?? '' );
		$access_token = trim( $cfg['access_token'] ?? '' );

		if ( ! $page_id || ! $access_token ) {
			return self::skipped_result( __( 'Missing Facebook Page ID or access token.', 'smt-toolkit' ) );
		}

		$response = wp_remote_post(
			'https://graph.facebook.com/v25.0/' . rawurlencode( $page_id ) . '/feed',
			[
				'timeout' => 20,
				'headers' => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( [
					'message' => $title,
					'link'    => $url,
				] ),
			]
		);

		return self::remote_result( $response, __( 'Facebook post shared.', 'smt-toolkit' ) );
	}

	private static function share_twitter( array $cfg, string $text ): array {

		if ( ! empty( $cfg['refresh_token'] ) ) {
			$refresh_result = self::refresh_twitter_token_for_posting( $cfg );
			if ( is_wp_error( $refresh_result ) ) {
				return self::error_result( $refresh_result->get_error_message() );
			}
			if ( is_array( $refresh_result ) ) {
				$cfg = $refresh_result;
			}
		}

		$access_token = trim( $cfg['access_token'] ?? '' );

		if ( ! $access_token ) {
			return self::skipped_result( __( 'Missing X / Twitter access token.', 'smt-toolkit' ) );
		}

		$response = wp_remote_post(
			'https://api.x.com/2/tweets',
			[
				'timeout' => 10,
				'headers' => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
				'body' => wp_json_encode( [ 'text' => $text ] ),
			]
		);

		return self::remote_result( $response, __( 'X / Twitter post shared.', 'smt-toolkit' ) );
	}

	private static function refresh_twitter_token_for_posting( array $cfg ): array|\WP_Error {
		$client_id     = trim( $cfg['client_id'] ?? '' );
		$client_secret = trim( $cfg['client_secret'] ?? '' );
		$refresh_token = trim( $cfg['refresh_token'] ?? '' );

		if ( ! $client_id || ! $refresh_token ) {
			return new WP_Error( 'twitter_refresh_config', __( 'Missing X / Twitter client ID or refresh token.', 'smt-toolkit' ) );
		}

		if ( ! self::acquire_twitter_refresh_lock() ) {
			return $cfg;
		}

		try {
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
			$error    = self::get_remote_error_message( $response );
			if ( $error ) {
				self::save_twitter_refresh_status( $cfg, 'error', $error );
				return new WP_Error( 'twitter_refresh_failed', $error );
			}

			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $body ) || empty( $body['access_token'] ) ) {
				$message = __( 'X / Twitter token refresh response did not include an access token.', 'smt-toolkit' );
				self::save_twitter_refresh_status( $cfg, 'error', $message );
				return new WP_Error( 'twitter_refresh_missing_token', $message );
			}

			$now = time();
			$cfg['access_token']            = sanitize_text_field( (string) $body['access_token'] );
			$cfg['refresh_token']           = ! empty( $body['refresh_token'] )
				? sanitize_text_field( (string) $body['refresh_token'] )
				: $refresh_token;
			$cfg['token_refreshed']         = $now;
			$cfg['token_updated']           = $now;
			$cfg['token_refresh_checked']   = $now;
			$cfg['token_refresh_status']    = 'success';
			$cfg['token_refresh_message']   = __( 'Token refreshed before posting.', 'smt-toolkit' );
			$cfg['token_expires_at']        = ! empty( $body['expires_in'] ) ? $now + absint( $body['expires_in'] ) : 0;

			self::save_twitter_config( $cfg );
			return $cfg;
		} finally {
			self::release_twitter_refresh_lock();
		}
	}

	private static function save_twitter_refresh_status( array $cfg, string $status, string $message ): void {
		$cfg['token_refresh_checked'] = time();
		$cfg['token_refresh_status']  = sanitize_key( $status );
		$cfg['token_refresh_message'] = sanitize_text_field( $message );
		self::save_twitter_config( $cfg );
	}

	private static function save_twitter_config( array $cfg ): void {
		$settings = SMTTOOL_Data_Provider::get_social();
		if ( ! is_array( $settings['post_share'] ?? null ) ) {
			$settings['post_share'] = [];
		}

		$existing = is_array( $settings['post_share']['twitter'] ?? null ) ? $settings['post_share']['twitter'] : [];
		$settings['post_share']['twitter'] = array_merge( $existing, $cfg );

		SMTTOOL_Data_Provider::update_social( $settings );
	}

	private static function acquire_twitter_refresh_lock(): bool {
		if ( add_option( self::TWITTER_REFRESH_LOCK, time(), '', 'no' ) ) {
			return true;
		}

		$started = (int) get_option( self::TWITTER_REFRESH_LOCK, 0 );
		if ( ! $started || ( time() - $started ) > 5 * MINUTE_IN_SECONDS ) {
			delete_option( self::TWITTER_REFRESH_LOCK );
			return (bool) add_option( self::TWITTER_REFRESH_LOCK, time(), '', 'no' );
		}

		return false;
	}

	private static function release_twitter_refresh_lock(): void {
		delete_option( self::TWITTER_REFRESH_LOCK );
	}

	private static function share_threads( array $cfg, string $text, int $post_id ): array {

		$user_id      = trim( $cfg['user_id'] ?? '' );
		$access_token = trim( $cfg['access_token'] ?? '' );

		if ( ! $user_id || ! $access_token ) {
			return self::skipped_result( __( 'Missing Threads user ID or access token.', 'smt-toolkit' ) );
		}

		$response = wp_remote_post(
			'https://graph.threads.net/v1.0/' . rawurlencode( $user_id ) . '/threads',
			[
				'timeout' => 10,
				'body'    => [
					'media_type'   => 'TEXT',
					'text'         => $text,
					'access_token' => $access_token,
				],
			]
		);

		$error = self::get_remote_error_message( $response );
		if ( $error ) {
			return self::error_result( $error );
		}

		$body        = json_decode( wp_remote_retrieve_body( $response ), true );
		$creation_id = $body['id'] ?? '';

		if ( ! $creation_id ) {
			return self::error_result( __( 'Threads did not return a creation ID.', 'smt-toolkit' ) );
		}

		// Threads' two-step API needs media-processing time before publish.
		// Meta documents a ~30 s recommended delay — schedule the publish
		// asynchronously instead of blocking the HTTP request with sleep().
		wp_schedule_single_event(
			time() + 60,
			self::THREADS_PUBLISH_HOOK,
			[ $user_id, $access_token, (string) $creation_id, $post_id ]
		);

		return [
			'status'  => 'pending',
			'message' => __( 'Threads creation queued; publish scheduled in 60s.', 'smt-toolkit' ),
		];
	}

	/**
	 * Async publish step for Threads — invoked by wp_schedule_single_event ~60 s
	 * after the creation container is returned from /threads.
	 */
	public static function process_threads_publish( string $user_id, string $access_token, string $creation_id, int $post_id = 0 ): void {

		if ( '' === $user_id || '' === $access_token || '' === $creation_id ) {
			return;
		}

		$publish_response = wp_remote_post(
			'https://graph.threads.net/v1.0/' . rawurlencode( $user_id ) . '/threads_publish',
			[
				'timeout' => 10,
				'body'    => [
					'creation_id'  => $creation_id,
					'access_token' => $access_token,
				],
			]
		);

		$error = self::get_remote_error_message( $publish_response );
		if ( $error ) {
			$result = self::error_result( $error );
			self::append_threads_publish_log( $post_id, $result );
			return;
		}

		self::append_threads_publish_log(
			$post_id,
			self::remote_result( $publish_response, __( 'Threads post published.', 'smt-toolkit' ) )
		);
	}

	private static function share_linkedin( array $cfg, string $url, string $title ): array {

		$access_token = trim( $cfg['access_token'] ?? '' );
		$author_urn   = trim( $cfg['author_urn'] ?? '' );

		if ( ! $access_token || ! $author_urn ) {
			return self::skipped_result( __( 'Missing LinkedIn access token or author URN.', 'smt-toolkit' ) );
		}

		// Posts API (current). Replaces the deprecated /v2/ugcPosts endpoint.
		$body = [
			'author'         => $author_urn,
			'commentary'     => $title . "\n\n" . $url,
			'visibility'     => 'PUBLIC',
			'distribution'   => [
				'feedDistribution'               => 'MAIN_FEED',
				'targetEntities'                 => [],
				'thirdPartyDistributionChannels' => [],
			],
			'lifecycleState' => 'PUBLISHED',
			'isReshareDisabledByAuthor' => false,
		];

		$response = wp_remote_post(
			'https://api.linkedin.com/rest/posts',
			[
				'timeout' => 10,
				'headers' => [
					'Authorization'             => 'Bearer ' . $access_token,
					'Content-Type'              => 'application/json',
					'LinkedIn-Version'          => '202506',
					'X-Restli-Protocol-Version' => '2.0.0',
				],
				'body' => wp_json_encode( $body ),
			]
		);

		return self::remote_result( $response, __( 'LinkedIn post shared.', 'smt-toolkit' ) );
	}

	private static function share_tumblr( array $cfg, string $url, string $title ): array {

		$consumer_key    = trim( $cfg['consumer_key'] ?? '' );
		$consumer_secret = trim( $cfg['consumer_secret'] ?? '' );
		$access_token    = trim( $cfg['access_token'] ?? '' );
		$oauth_token     = trim( $cfg['oauth_token'] ?? '' );
		$oauth_secret    = trim( $cfg['oauth_secret'] ?? '' );
		$blog_name       = trim( $cfg['blog_name'] ?? '' );

		if ( ! $blog_name ) {
			return self::skipped_result( __( 'Missing Tumblr API credentials.', 'smt-toolkit' ) );
		}

		$api_url = 'https://api.tumblr.com/v2/blog/' . rawurlencode( $blog_name ) . '/post';

		$post_params = [
			'type'  => 'link',
			'url'   => $url,
			'title' => $title,
		];

		if ( $access_token ) {
			$response = wp_remote_post(
				$api_url,
				[
					'timeout' => 10,
					'headers' => [
						'Authorization' => 'Bearer ' . $access_token,
						'Content-Type'  => 'application/x-www-form-urlencoded',
					],
					'body' => http_build_query( $post_params ),
				]
			);

			return self::remote_result( $response, __( 'Tumblr post shared.', 'smt-toolkit' ) );
		}

		if ( ! $consumer_key || ! $consumer_secret || ! $oauth_token || ! $oauth_secret ) {
			return self::skipped_result( __( 'Missing Tumblr API credentials.', 'smt-toolkit' ) );
		}

		$oauth_header = self::generate_oauth_header( 'POST', $api_url, $post_params, $consumer_key, $consumer_secret, $oauth_token, $oauth_secret );

		$response = wp_remote_post(
			$api_url,
			[
				'timeout' => 10,
				'headers' => [
					'Authorization' => $oauth_header,
					'Content-Type'  => 'application/x-www-form-urlencoded',
				],
				'body'    => http_build_query( $post_params ),
			]
		);

		return self::remote_result( $response, __( 'Tumblr post shared.', 'smt-toolkit' ) );
	}

	private static function share_mastodon( array $cfg, string $text ): array {

		$instance_url = rtrim( trim( $cfg['instance_url'] ?? '' ), '/' );
		$access_token = trim( $cfg['access_token'] ?? '' );

		if ( ! $instance_url || ! $access_token ) {
			return self::skipped_result( __( 'Missing Mastodon instance URL or access token.', 'smt-toolkit' ) );
		}

		$response = wp_safe_remote_post(
			$instance_url . '/api/v1/statuses',
			[
				'timeout' => 10,
				'headers' => [
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( [ 'status' => $text ] ),
			]
		);

		return self::remote_result( $response, __( 'Mastodon post shared.', 'smt-toolkit' ) );
	}

	/* ------------------------------------------------------------------
	 * Logging helpers
	 * ------------------------------------------------------------------ */

	private static function append_share_log( int $post_id, array $results ): void {

		$existing = get_post_meta( $post_id, self::LOG_META, true );
		$existing = is_array( $existing ) ? $existing : [];

		$existing[] = [
			'timestamp' => time(),
			'results'   => $results,
		];

		if ( count( $existing ) > 10 ) {
			$existing = array_slice( $existing, -10 );
		}

		update_post_meta( $post_id, self::LOG_META, $existing );
		self::log_failed_results( $post_id, $results );
	}

	private static function log_failed_results( int $post_id, array $results ): void {
		foreach ( $results as $provider => $result ) {
			if ( ! is_array( $result ) || ! in_array( $result['status'] ?? '', [ 'error', 'skipped' ], true ) ) {
				continue;
			}

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( sprintf(
				'[SMTTOOL Social Share] %s failed for post %d: %s',
				sanitize_key( (string) $provider ),
				$post_id,
				sanitize_text_field( (string) ( $result['message'] ?? '' ) )
			) );
		}
	}

	private static function append_threads_publish_log( int $post_id, array $result ): void {
		if ( $post_id <= 0 ) {
			return;
		}

		self::append_share_log( $post_id, [ 'threads_publish' => $result ] );
	}

	private static function remote_result( $response, string $success_message ): array {
		$error = self::get_remote_error_message( $response );
		if ( $error ) {
			return self::error_result( $error );
		}

		return [
			'status'  => 'success',
			'message' => $success_message,
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
		];
	}

	private static function skipped_result( string $message ): array {
		return [
			'status'  => 'skipped',
			'message' => $message,
		];
	}

	private static function error_result( string $message ): array {
		return [
			'status'  => 'error',
			'message' => $message,
		];
	}

	private static function get_remote_error_message( $response ): string {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 400 || $status === 0 ) {
			$body    = json_decode( wp_remote_retrieve_body( $response ), true );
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

			/* translators: %d: HTTP status code returned by the remote social API. */
			return $message ? $message : sprintf( __( 'Remote request failed with HTTP %d.', 'smt-toolkit' ), $status );
		}

		return '';
	}

	/* ------------------------------------------------------------------
	 * OAuth 1.0a helper for Tumblr
	 * ------------------------------------------------------------------ */

	private static function generate_oauth_header(
		string $method,
		string $url,
		array $body_params,
		string $consumer_key,
		string $consumer_secret,
		string $oauth_token,
		string $oauth_secret
	): string {

		$oauth_params = [
			'oauth_consumer_key'     => $consumer_key,
			'oauth_nonce'            => md5( uniqid( (string) wp_rand(), true ) ),
			'oauth_signature_method' => 'HMAC-SHA1',
			'oauth_timestamp'        => (string) time(),
			'oauth_token'            => $oauth_token,
			'oauth_version'          => '1.0',
		];

		$all_params = array_merge( $oauth_params, $body_params );
		ksort( $all_params );

		$pairs = [];
		foreach ( $all_params as $k => $v ) {
			$pairs[] = rawurlencode( $k ) . '=' . rawurlencode( $v );
		}
		$param_string = implode( '&', $pairs );

		$base_string = strtoupper( $method ) . '&'
			. rawurlencode( $url ) . '&'
			. rawurlencode( $param_string );

		$signing_key = rawurlencode( $consumer_secret ) . '&' . rawurlencode( $oauth_secret );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$signature = base64_encode( hash_hmac( 'sha1', $base_string, $signing_key, true ) );

		$oauth_params['oauth_signature'] = $signature;
		ksort( $oauth_params );

		$header_parts = [];
		foreach ( $oauth_params as $key => $value ) {
			$header_parts[] = rawurlencode( $key ) . '="' . rawurlencode( $value ) . '"';
		}

		return 'OAuth ' . implode( ', ', $header_parts );
	}
}
