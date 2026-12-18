<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Social_Ajax {

	public static function init(): void {
		add_action( 'wp_ajax_smttool_social_save', [ __CLASS__, 'save' ] );
	}

	public static function save(): void {

		check_ajax_referer( 'smttool_social_nonce', 'nonce' );

		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_data = isset( $_POST['data'] ) ? wp_unslash( $_POST['data'] ) : '';

		if ( ! $tab || ! $raw_data ) {
			wp_send_json_error( [ 'message' => __( 'Invalid payload.', 'smt-toolkit' ) ] );
			return;
		}

		// Hard cap before json_decode to prevent memory-exhaustion DoS.
		if ( strlen( $raw_data ) > 65536 ) {
			wp_send_json_error( [ 'message' => __( 'Payload too large.', 'smt-toolkit' ) ], 413 );
			return;
		}

		$data = json_decode( $raw_data, true );

		if ( ! is_array( $data ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid JSON.', 'smt-toolkit' ) ] );
			return;
		}

		$allowed_tabs = [ 'post_share', 'social_share', 'social_login', 'instagram', 'cta' ];
		if ( ! in_array( $tab, $allowed_tabs, true ) ) {
			wp_send_json_error( [ 'message' => __( 'Unknown tab.', 'smt-toolkit' ) ] );
			return;
		}

		// Serialise concurrent admin saves so a second writer cannot overwrite
		// an unrelated tab change made by the first writer.
		$lock_acquired = false;
		for ( $i = 0; $i < 10; $i++ ) {
			if ( add_option( 'smttool_social_save_lock', time(), '', 'no' ) ) {
				$lock_acquired = true;
				break;
			}
			usleep( 100000 ); // 100 ms
		}

		// Refuse rather than write unlocked — proceeding would silently defeat
		// the read-modify-write protection this lock exists for. (A crashed
		// holder is cleaned up: stale locks older than a minute are replaced.)
		if ( ! $lock_acquired ) {
			$started = (int) get_option( 'smttool_social_save_lock', 0 );
			if ( $started && ( time() - $started ) > MINUTE_IN_SECONDS ) {
				delete_option( 'smttool_social_save_lock' );
				$lock_acquired = (bool) add_option( 'smttool_social_save_lock', time(), '', 'no' );
			}
		}
		if ( ! $lock_acquired ) {
			wp_send_json_error( [ 'message' => __( 'Another save is in progress. Please try again in a moment.', 'smt-toolkit' ) ], 409 );
			return;
		}

		try {
			$stored = SMTTOOL_Data_Provider::get_social();

			switch ( $tab ) {
				case 'post_share':
					$stored['post_share'] = self::preserve_token_meta(
						self::sanitize_post_share( $data ),
						is_array( $stored['post_share'] ?? null ) ? $stored['post_share'] : []
					);
					break;

				case 'social_share':
					$stored['social_share'] = self::sanitize_social_share( $data );
					break;

				case 'social_login':
					$stored['social_login'] = self::sanitize_social_login( $data );
					break;

				case 'instagram':
					$old_ig    = $stored['instagram'] ?? [];

					$stored['instagram'] = self::sanitize_instagram( $data );

					// Drop any cached feed so the new user_id is reflected
					// immediately instead of waiting for the hourly cache to expire.
					if ( class_exists( 'SMTTOOL_Social_Instagram' ) ) {
						SMTTOOL_Social_Instagram::flush_feed_cache();
					}
					break;

				case 'cta':
					$stored['cta'] = self::sanitize_cta( $data );
					break;
			}

			SMTTOOL_Data_Provider::update_social( $stored );
		} finally {
			if ( $lock_acquired ) {
				delete_option( 'smttool_social_save_lock' );
			}
		}

		wp_send_json_success( [ 'message' => 'saved' ] );
	}

	/* ------------------------------------------------------------------
	 * Sanitizers
	 * ------------------------------------------------------------------ */

	private static function sanitize_post_share( array $data ): array {

		$ps_providers = [ 'facebook', 'twitter', 'threads', 'linkedin', 'tumblr', 'mastodon' ];

		$out = [
			'enabled' => [],
		];

		// Enabled flags
		$enabled_raw = isset( $data['enabled'] ) && is_array( $data['enabled'] ) ? $data['enabled'] : [];
		foreach ( $ps_providers as $p ) {
			$out['enabled'][ $p ] = ! empty( $enabled_raw[ $p ] ) ? 1 : 0;
		}

		// Per-provider credentials
		$cred_fields = [
			'facebook' => [ 'app_id', 'app_secret', 'page_id', 'access_token' ],
			'twitter'  => [ 'client_id', 'client_secret', 'access_token', 'refresh_token' ],
			'threads'  => [ 'user_id', 'access_token' ],
			'linkedin' => [ 'client_id', 'client_secret', 'access_token', 'refresh_token', 'author_urn' ],
			'tumblr'   => [ 'consumer_key', 'consumer_secret', 'access_token', 'refresh_token', 'oauth_token', 'oauth_secret', 'blog_name' ],
			'mastodon' => [ 'instance_url', 'access_token' ],
		];

		foreach ( $cred_fields as $provider => $fields ) {
			$raw = isset( $data[ $provider ] ) && is_array( $data[ $provider ] ) ? $data[ $provider ] : [];
			$out[ $provider ] = [];
			foreach ( $fields as $field ) {
				$val = isset( $raw[ $field ] ) ? (string) $raw[ $field ] : '';
				if ( $provider === 'mastodon' && $field === 'instance_url' ) {
					$out[ $provider ][ $field ] = esc_url_raw( $val );
				} else {
					$out[ $provider ][ $field ] = sanitize_text_field( $val );
				}
			}
		}

		return $out;
	}

	private static function preserve_token_meta( array $new, array $old ): array {
		// Meta we always preserve (these survive an admin re-save).
		$keep_fields = [
			'token_updated',
			'token_refreshed',
			'token_expires_at',
		];
		// Status meta we only preserve when the credentials didn't change —
		// on a real token rotation we want the next cron run to re-check
		// freshness, so these get reset.
		$status_fields = [
			'token_refresh_checked',
			'token_refresh_status',
			'token_refresh_message',
		];

		foreach ( [ 'facebook', 'twitter', 'threads', 'linkedin', 'tumblr', 'mastodon' ] as $provider ) {
			$new_cfg = is_array( $new[ $provider ] ?? null ) ? $new[ $provider ] : [];
			$old_cfg = is_array( $old[ $provider ] ?? null ) ? $old[ $provider ] : [];

			if ( ! $new_cfg ) {
				continue;
			}

			$token_changed = ( $new_cfg['access_token'] ?? '' ) !== ( $old_cfg['access_token'] ?? '' )
				|| ( $new_cfg['refresh_token'] ?? '' ) !== ( $old_cfg['refresh_token'] ?? '' );

			// Always carry the kept fields forward so refresh history isn't
			// lost when the admin just resaves with the same credentials
			// (or only edits an unrelated field).
			foreach ( $keep_fields as $field ) {
				if ( array_key_exists( $field, $old_cfg ) ) {
					$new[ $provider ][ $field ] = $old_cfg[ $field ];
				}
			}

			if ( $token_changed ) {
				// Stamp the rotation time and let the next cron re-check.
				$new[ $provider ]['token_updated'] = time();
				foreach ( $status_fields as $field ) {
					unset( $new[ $provider ][ $field ] );
				}
			} else {
				foreach ( $status_fields as $field ) {
					if ( array_key_exists( $field, $old_cfg ) ) {
						$new[ $provider ][ $field ] = $old_cfg[ $field ];
					}
				}
			}
		}

		return $new;
	}

	private static function sanitize_social_share( array $data ): array {

		$ss_providers = [ 'facebook', 'twitter', 'pinterest', 'viber', 'whatsapp', 'telegram' ];
		$enabled_raw  = isset( $data['enabled'] ) && is_array( $data['enabled'] ) ? $data['enabled'] : [];
		$enabled      = [];

		foreach ( $ss_providers as $p ) {
			$enabled[ $p ] = ! empty( $enabled_raw[ $p ] ) ? 1 : 0;
		}

		return [ 'enabled' => $enabled ];
	}

	private static function sanitize_social_login( array $data ): array {

		$sl_providers = [ 'facebook', 'google' ];

		$out = [
			'enabled' => [],
		];

		$enabled_raw = isset( $data['enabled'] ) && is_array( $data['enabled'] ) ? $data['enabled'] : [];
		foreach ( $sl_providers as $p ) {
			$out['enabled'][ $p ] = ! empty( $enabled_raw[ $p ] ) ? 1 : 0;
		}

		$cred_fields = [
			'facebook' => [ 'app_id', 'app_secret' ],
			'google'   => [ 'client_id', 'client_secret' ],
		];

		foreach ( $cred_fields as $provider => $fields ) {
			$raw = isset( $data[ $provider ] ) && is_array( $data[ $provider ] ) ? $data[ $provider ] : [];
			$out[ $provider ] = [];
			foreach ( $fields as $field ) {
				$val = isset( $raw[ $field ] ) ? (string) $raw[ $field ] : '';
				$out[ $provider ][ $field ] = sanitize_text_field( $val );
			}
		}

		return $out;
	}

	private static function sanitize_instagram( array $data ): array {

		$count = isset( $data['count'] ) ? absint( $data['count'] ) : 6;
		$count = max( 1, min( 30, $count ) );

		return [
			'count'        => $count,
			'show_text'    => ! empty( $data['show_text'] ) ? 1 : 0,
			'user_id'      => isset( $data['user_id'] ) ? sanitize_text_field( (string) $data['user_id'] ) : '',
		];
	}

	private static function sanitize_cta( array $data ): array {

		$allowed_types = [ 'phone', 'email', 'viber', 'telegram', 'whatsapp', 'instagram' ];

		$channels = [];
		$raw_channels = isset( $data['channels'] ) && is_array( $data['channels'] ) ? $data['channels'] : [];

		foreach ( $raw_channels as $ch ) {
			if ( ! is_array( $ch ) ) {
				continue;
			}
			$type = isset( $ch['type'] ) ? sanitize_key( $ch['type'] ) : '';
			if ( ! in_array( $type, $allowed_types, true ) ) {
				continue;
			}
			$channels[] = [
				'type'  => $type,
				'label' => isset( $ch['label'] ) ? sanitize_text_field( $ch['label'] ) : '',
				'value' => isset( $ch['value'] ) ? sanitize_text_field( $ch['value'] ) : '',
			];
		}

		return [
			'channels'          => $channels,
			'whatsapp_facebook' => ! empty( $data['whatsapp_facebook'] ) ? 1 : 0,
		];
	}
}
