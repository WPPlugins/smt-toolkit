<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Social_Instagram {

	const REFRESH_HOOK = 'smttool_social_ig_refresh';
	const CACHE_VER_OPTION = 'smttool_ig_feed_cache_ver';

	public static function get_feed_cache_key( string $access_token, int $count, string $user_id = '' ): string {
		// Version salt: bumping it on flush invalidates every variant of the
		// key, including on hosts with a persistent object cache where the old
		// direct-SQL options DELETE was a silent no-op.
		$ver = max( 1, absint( get_option( self::CACHE_VER_OPTION, 1 ) ) );
		return 'smttool_instagram_feed_' . $ver . '_' . substr( md5( $user_id . '|' . $access_token . '|' . $count ), 0, 12 );
	}

	/**
	 * Invalidate the cached feed. Called from the AJAX saver / token refresh so
	 * an admin who updates the user_id / token / count sees the fresh feed
	 * immediately. Old versioned entries expire via their transient TTL.
	 */
	public static function flush_feed_cache(): void {
		update_option( self::CACHE_VER_OPTION, max( 1, absint( get_option( self::CACHE_VER_OPTION, 1 ) ) ) + 1, false );
		self::schedule_refresh();
	}

	private static function schedule_refresh(): void {
		if ( ! wp_next_scheduled( self::REFRESH_HOOK ) ) wp_schedule_single_event( time() + 10, self::REFRESH_HOOK );
	}

	public static function init(): void {
		add_action( 'widgets_init', static function () {
			register_widget( 'SMTTOOL_Instagram_Widget' );
		} );

		// Background refresh of a stale feed (stale-while-revalidate).
		add_action( self::REFRESH_HOOK, [ __CLASS__, 'refresh_feed_now' ] );
	}

	/**
	 * Stale-while-revalidate feed accessor used by the widget.
	 *
	 * - Fresh cache  -> return it.
	 * - Stale cache  -> return it IMMEDIATELY and schedule a background
	 *                   refresh; the page render never blocks on Graph API.
	 * - Cold cache   -> enqueue background refresh without blocking rendering.
	 *
	 * @return array Media items (possibly empty).
	 */
	public static function get_feed( string $user_id, string $access_token, int $count ): array {
		$cached = get_transient( self::get_feed_cache_key( $access_token, $count, $user_id ) );

		// Legacy format: a plain media list without the freshness envelope.
		if ( is_array( $cached ) && ! array_key_exists( 'media', $cached ) ) {
			$cached = [ 'media' => $cached, 'fresh_until' => 0 ];
		}

		if ( is_array( $cached ) ) {
			if ( (int) ( $cached['fresh_until'] ?? 0 ) < time() ) {
				self::schedule_refresh();
			}
			return is_array( $cached['media'] ) ? $cached['media'] : [];
		}

		self::schedule_refresh();
		return [];
	}

	/** Cron callback: re-reads settings and refreshes the cache out-of-band. */
	public static function refresh_feed_now(): void {
		$settings = SMTTOOL_Data_Provider::get_social();
		$ig       = $settings['instagram'] ?? [];
		$fb       = is_array( $settings['post_share']['facebook'] ?? null ) ? $settings['post_share']['facebook'] : [];

		$user_id      = trim( $ig['user_id'] ?? '' );
		$access_token = trim( $fb['access_token'] ?? '' );
		if ( ! $user_id || ! $access_token ) {
			return;
		}

		$lock = SMTTOOL_Concurrency::acquire( 'instagram-feed-refresh', 60 );
		if ( ! $lock ) return;
		try {
			self::fetch_and_cache_feed( $user_id, $access_token, max( 1, min( 30, absint( $ig['count'] ?? 6 ) ) ) );
		} finally {
			SMTTOOL_Concurrency::release( $lock );
		}
	}

	/**
	 * Fetch the feed from the Graph API and store it with a freshness window.
	 * The transient itself lives a week so stale data stays servable; only the
	 * `fresh_until` stamp controls when a background refresh is triggered
	 * (1 hour on success, 5 minutes after a failure). On failure the previous
	 * media set is preserved so the widget never goes blank over a blip.
	 */
	public static function fetch_and_cache_feed( string $user_id, string $access_token, int $count ): array {
		$cache_key = self::get_feed_cache_key( $access_token, $count, $user_id );

		$api_url = add_query_arg( [
			'fields'       => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,username',
			'access_token' => $access_token,
			'limit'        => $count,
		], 'https://graph.facebook.com/v25.0/' . rawurlencode( $user_id ) . '/media' );

		$response = wp_remote_get( $api_url, [ 'timeout' => 5 ] );

		$failed = false;
		$media  = [];

		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[SMTTOOL Social IG] transport error: ' . $response->get_error_message() );
			$failed = true;
		} else {
			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( $status < 200 || $status >= 300 ) {
				$api_err = is_array( $body ) && isset( $body['error']['message'] )
					? (string) $body['error']['message']
					: 'http_' . $status;
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( "[SMTTOOL Social IG] Graph API error ({$status}): {$api_err}" );
				$failed = true;
			} else {
				$media = is_array( $body ) && isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : [];
			}
		}

		if ( $failed ) {
			// Keep serving the previous media set; retry in 5 minutes.
			$prev = get_transient( $cache_key );
			if ( is_array( $prev ) ) {
				$media = array_key_exists( 'media', $prev )
					? ( is_array( $prev['media'] ) ? $prev['media'] : [] )
					: $prev;
			}
		}

		set_transient(
			$cache_key,
			[
				'media'       => $media,
				'fresh_until' => time() + ( $failed ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS ),
			],
			WEEK_IN_SECONDS
		);

		return $media;
	}
}

/**
 * WordPress widget that renders an Instagram feed.
 */
class SMTTOOL_Instagram_Widget extends WP_Widget {

	public function __construct() {
		parent::__construct(
			'smttool_instagram_feed',
			__( 'SMT Instagram Feed', 'smt-toolkit' ),
			[
				'description' => __( 'Displays your latest Instagram posts. Configure via SMT Toolkit -> Social -> Instagram.', 'smt-toolkit' ),
				'classname'   => 'smt-instagram-widget',
			]
		);
	}

	/**
	 * Output the widget on the frontend.
	 *
	 * @param array $args     Widget display arguments.
	 * @param array $instance Widget settings (unused - settings are in SMT options).
	 */
	public function widget( $args, $instance ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed

		$settings = SMTTOOL_Data_Provider::get_social();
		$ig       = $settings['instagram'] ?? [];
		$fb       = is_array( $settings['post_share']['facebook'] ?? null ) ? $settings['post_share']['facebook'] : [];

		$user_id      = trim( $ig['user_id'] ?? '' );
		$access_token = trim( $fb['access_token'] ?? '' );

		if ( ! $user_id || ! $access_token ) {
			self::debug_comment( 'missing_user_id_or_token' );
			return;
		}

		$count     = max( 1, min( 30, absint( $ig['count'] ?? 6 ) ) );
		$show_text = ! empty( $ig['show_text'] );

		// Stale-while-revalidate: a stale cache is served instantly and
		// refreshed by a background cron event — the page render only blocks
		// on the Graph API on a completely cold cache (first render / flush).
		$media = SMTTOOL_Social_Instagram::get_feed( $user_id, $access_token, $count );

		// Render nothing (not even an empty wrapper) when there is no media,
		// so themes that style the widget shell don't leave a blank box.
		if ( empty( $media ) ) {
			self::debug_comment( 'empty_media' );
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $args['before_widget'];

		echo '<ul class="smt-instagram-feed">';

		foreach ( $media as $item ) {
			$media_type = strtoupper( (string) ( $item['media_type'] ?? '' ) );
			$media_url  = ( 'VIDEO' === $media_type || 'REELS' === $media_type )
				? ( $item['thumbnail_url'] ?? ( $item['media_url'] ?? '' ) )
				: ( $item['media_url'] ?? ( $item['thumbnail_url'] ?? '' ) );
			$permalink = $item['permalink'] ?? '#';
			$caption   = $item['caption']   ?? '';

			if ( ! $media_url ) {
				self::debug_comment( 'media_without_url: ' . (string) ( $item['id'] ?? '' ) );
				continue;
			}

			$caption_text = $show_text && $caption
				? '<span class="smt-ig-caption">' . esc_html( $caption ) . '</span>'
				: '';

			printf(
				'<li><a href="%s" target="_blank" rel="noopener"><img src="%s" alt="%s" loading="lazy"></a>%s</li>',
				esc_url( $permalink ),
				esc_url( $media_url ),
				esc_attr( $caption ),
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				$caption_text
			);
		}

		echo '</ul>';

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $args['after_widget'];
	}

	private static function debug_comment( string $message ): void {
		// Opt-in via explicit query flag so a passing admin never sees
		// internal diagnostic strings (incl. partial token errors) in the
		// rendered HTML unless they actively requested them.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['smt_ig_debug'] ) ) {
			return;
		}
		if ( current_user_can( 'manage_options' ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			echo "\n<!-- SMT Instagram Feed: " . esc_html( $message ) . " -->\n";
		}
	}

	/**
	 * Widget admin form - just shows where to configure.
	 *
	 * @param array $instance Current settings.
	 */
	public function form( $instance ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		echo '<p>' . esc_html__( 'Settings are managed in SMT Toolkit -> Social -> Instagram tab.', 'smt-toolkit' ) . '</p>';
	}

	/**
	 * Sanitize widget form values on save.
	 *
	 * @param  array $new_instance New settings.
	 * @param  array $old_instance Previous settings.
	 * @return array
	 */
	public function update( $new_instance, $old_instance ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		return $old_instance;
	}
}
