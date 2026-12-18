<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Social_Login {

	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'handle_oauth_callback' ], 5 );
		add_shortcode( 'smttool_social_login', [ __CLASS__, 'render_shortcode' ] );
	}

	/* ------------------------------------------------------------------
	 * Render login buttons
	 * ------------------------------------------------------------------ */

	public static function render_login_buttons(): void {

		$settings = SMTTOOL_Data_Provider::get_social();
		$sl       = $settings['social_login'] ?? [];
		$enabled  = $sl['enabled'] ?? [];

		if ( empty( $enabled ) ) {
			return;
		}

		$error_message = self::consume_login_error_message();
		if ( $error_message ) {
			printf(
				'<div class="woocommerce-error smt-social-login-error" role="alert">%s</div>',
				esc_html( $error_message )
			);
		}

		$providers = [
			'facebook' => [
				'label'    => __( 'Login with Facebook', 'smt-toolkit' ),
				'oauth_fn' => [ __CLASS__, 'facebook_oauth_url' ],
				'cfg_key'  => 'facebook',
			],
			'google'   => [
				'label'    => __( 'Login with Google', 'smt-toolkit' ),
				'oauth_fn' => [ __CLASS__, 'google_oauth_url' ],
				'cfg_key'  => 'google',
			],
		];

		echo '<div class="smt-social-login-buttons">';

		foreach ( $providers as $provider_key => $provider ) {
			if ( empty( $enabled[ $provider_key ] ) ) {
				continue;
			}

			$cfg       = $sl[ $provider['cfg_key'] ] ?? [];
			$callback  = home_url( '/?smttool_social_login=' . $provider_key );
			$state     = self::generate_state_nonce( $provider_key );
			$oauth_url = call_user_func( $provider['oauth_fn'], $cfg, $callback, $state );

			if ( ! $oauth_url ) {
				continue;
			}

			printf(
				'<a href="%s" class="smt-social-login-btn smt-login-%s">%s</a>',
				esc_url( $oauth_url ),
				esc_attr( $provider_key ),
				esc_html( $provider['label'] )
			);
		}

		echo '</div>';
	}

	public static function render_shortcode(): string {
		ob_start();
		self::render_login_buttons();
		return (string) ob_get_clean();
	}

	/* ------------------------------------------------------------------
	 * OAuth URL builders
	 * ------------------------------------------------------------------ */

	private static function facebook_oauth_url( array $cfg, string $callback, string $state ): string {

		$app_id = trim( $cfg['app_id'] ?? '' );
		if ( ! $app_id ) {
			return '';
		}

		return 'https://www.facebook.com/v19.0/dialog/oauth?' . http_build_query( [
			'client_id'    => $app_id,
			'redirect_uri' => $callback,
			'state'        => $state,
			'scope'        => 'email,public_profile',
		] );
	}

	private static function google_oauth_url( array $cfg, string $callback, string $state ): string {

		$client_id = trim( $cfg['client_id'] ?? '' );
		if ( ! $client_id ) {
			return '';
		}

		return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query( [
			'client_id'     => $client_id,
			'redirect_uri'  => $callback,
			'response_type' => 'code',
			'scope'         => 'email profile',
			'state'         => $state,
		] );
	}

	/* ------------------------------------------------------------------
	 * OAuth callback handler
	 * ------------------------------------------------------------------ */

	public static function handle_oauth_callback(): void {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$provider = isset( $_GET['smttool_social_login'] ) ? sanitize_key( wp_unslash( $_GET['smttool_social_login'] ) ) : '';

		if ( ! $provider ) {
			return;
		}

		// Refuse to switch the session of an already-privileged user via this
		// callback. Customers can complete the OAuth round-trip and have their
		// session set/replaced; admins/editors should not (defends against
		// session swap if a privileged user clicks a crafted callback URL).
		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			self::redirect_with_error( __( 'Social login is unavailable for administrative users while signed in. Sign out first.', 'smt-toolkit' ) );
			return;
		}

		// OAuth providers must return the original state on both successful and
		// rejected authorization requests. Validate it before handling any
		// provider-controlled response fields.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		if ( ! self::verify_state_nonce( $state, $provider ) ) {
			self::redirect_with_error( __( 'Invalid state parameter. Please try again.', 'smt-toolkit' ) );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$provider_error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		if ( $provider_error ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$provider_error_description = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';
			$message = $provider_error_description
				? $provider_error_description
				: __( 'Social login was canceled or rejected by the provider.', 'smt-toolkit' );
			self::redirect_with_error( $message );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		if ( ! $code ) {
			self::redirect_with_error( __( 'Missing authorization code. Please try again.', 'smt-toolkit' ) );
			return;
		}

		$settings = SMTTOOL_Data_Provider::get_social();
		$sl       = $settings['social_login'] ?? [];
		$enabled  = $sl['enabled'] ?? [];

		if ( empty( $enabled[ $provider ] ) ) {
			self::redirect_with_error( __( 'This social login provider is disabled.', 'smt-toolkit' ) );
			return;
		}

		$cfg      = $sl[ $provider ] ?? [];
		$callback = home_url( '/?smttool_social_login=' . $provider );

		$result = null;

		switch ( $provider ) {
			case 'facebook':
				$result = self::process_facebook_callback( $cfg, $code, $callback );
				break;
			case 'google':
				$result = self::process_google_callback( $cfg, $code, $callback );
				break;
			default:
				$result = new WP_Error( 'invalid_provider', __( 'Unknown social login provider.', 'smt-toolkit' ) );
				break;
		}

		if ( is_wp_error( $result ) ) {
			self::redirect_with_error( $result );
		}
	}

	/* ------------------------------------------------------------------
	 * Provider callback processors
	 * ------------------------------------------------------------------ */

	private static function process_facebook_callback( array $cfg, string $code, string $callback ): ?WP_Error {

		$app_id     = trim( $cfg['app_id'] ?? '' );
		$app_secret = trim( $cfg['app_secret'] ?? '' );

		if ( ! $app_id || ! $app_secret ) {
			return new WP_Error( 'facebook_config', __( 'Facebook login is not configured correctly.', 'smt-toolkit' ) );
		}

		$response = wp_remote_post( 'https://graph.facebook.com/v19.0/oauth/access_token', [
			'timeout' => 15,
			'body'    => [
				'client_id'     => $app_id,
				'client_secret' => $app_secret,
				'redirect_uri'  => $callback,
				'code'          => $code,
			],
		] );

		$error = self::get_remote_error( $response, 'facebook_token', __( 'Could not complete Facebook login.', 'smt-toolkit' ) );
		if ( $error ) {
			return $error;
		}

		$token_data = json_decode( wp_remote_retrieve_body( $response ), true );
		$token      = $token_data['access_token'] ?? '';

		if ( ! $token ) {
			return new WP_Error( 'facebook_token_missing', __( 'Facebook did not return an access token.', 'smt-toolkit' ) );
		}

		$user_response = wp_remote_get(
			'https://graph.facebook.com/me?fields=id,name,email&access_token=' . rawurlencode( $token ),
			[
				'timeout' => 10,
			]
		);

		$error = self::get_remote_error( $user_response, 'facebook_userinfo', __( 'Could not load your Facebook profile.', 'smt-toolkit' ) );
		if ( $error ) {
			return $error;
		}

		$user_data   = json_decode( wp_remote_retrieve_body( $user_response ), true );
		$provider_id = $user_data['id'] ?? '';
		$name        = $user_data['name'] ?? '';
		$email       = $user_data['email'] ?? '';

		if ( ! $email || ! is_email( $email ) ) {
			return new WP_Error(
				'facebook_email_missing',
				__( 'Facebook did not return your email address. Please use another login method or try again later.', 'smt-toolkit' )
			);
		}

		// Facebook's /me?fields=email generally returns only verified addresses
		// but this is not guaranteed by the platform contract. Treat as
		// UNverified so we never auto-link a returning FB email to an existing
		// WP account that wasn't already linked via meta — prevents account
		// takeover if FB ever leaks an unverified email.
		return self::login_or_create_user( 'facebook', $provider_id, $email, $name, false );
	}

	private static function process_google_callback( array $cfg, string $code, string $callback ): ?WP_Error {

		$client_id     = trim( $cfg['client_id'] ?? '' );
		$client_secret = trim( $cfg['client_secret'] ?? '' );

		if ( ! $client_id || ! $client_secret ) {
			return new WP_Error( 'google_config', __( 'Google login is not configured correctly.', 'smt-toolkit' ) );
		}

		$response = wp_remote_post( 'https://oauth2.googleapis.com/token', [
			'timeout' => 15,
			'body'    => [
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
				'redirect_uri'  => $callback,
				'code'          => $code,
				'grant_type'    => 'authorization_code',
			],
		] );

		$error = self::get_remote_error( $response, 'google_token', __( 'Could not complete Google login.', 'smt-toolkit' ) );
		if ( $error ) {
			return $error;
		}

		$token_data   = json_decode( wp_remote_retrieve_body( $response ), true );
		$access_token = $token_data['access_token'] ?? '';

		if ( ! $access_token ) {
			return new WP_Error( 'google_token_missing', __( 'Google did not return an access token.', 'smt-toolkit' ) );
		}

		$user_response = wp_remote_get( 'https://www.googleapis.com/oauth2/v2/userinfo', [
			'timeout' => 10,
			'headers' => [ 'Authorization' => 'Bearer ' . $access_token ],
		] );

		$error = self::get_remote_error( $user_response, 'google_userinfo', __( 'Could not load your Google profile.', 'smt-toolkit' ) );
		if ( $error ) {
			return $error;
		}

		$user_data      = json_decode( wp_remote_retrieve_body( $user_response ), true );
		$provider_id    = $user_data['id'] ?? '';
		$name           = $user_data['name'] ?? '';
		$email          = $user_data['email'] ?? '';
		$email_verified = ! empty( $user_data['verified_email'] ) && filter_var( $user_data['verified_email'], FILTER_VALIDATE_BOOLEAN );

		return self::login_or_create_user( 'google', $provider_id, $email, $name, $email_verified );
	}

	/* ------------------------------------------------------------------
	 * User handling
	 * ------------------------------------------------------------------ */

	/**
	 * True if the given email is a synthetic placeholder we generated for a
	 * provider that doesn't return a real email (currently: X / Twitter).
	 * Recognises both the legacy "@twitter.placeholder" form and the current
	 * "twitter+<id>@noreply.<host>" form.
	 */
	private static function is_placeholder_email( string $email ): bool {
		if ( strpos( $email, '@twitter.placeholder' ) !== false ) {
			return true;
		}
		if ( strpos( $email, '@noreply.' ) !== false && strpos( $email, 'twitter+' ) === 0 ) {
			return true;
		}
		return false;
	}

	private static function login_or_create_user( string $provider, string $provider_id, string $email, string $display_name, bool $email_verified = false ): ?WP_Error {

		if ( ! $provider_id ) {
			return new WP_Error( 'missing_provider_id', __( 'Social provider did not return a valid account ID.', 'smt-toolkit' ) );
		}

		$users = get_users( [
			'meta_key'   => 'smttool_social_' . $provider . '_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => $provider_id,                           // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'number'     => 1,
		] );

		$email_user = false;
		if ( $email && ! self::is_placeholder_email( $email ) ) {
			$email_user = get_user_by( 'email', $email );
		}

		$created_new_user = false;

		if ( ! empty( $users ) ) {
			$wp_user = $users[0];
		} elseif ( $email_user ) {
			if ( ! $email_verified ) {
				return new WP_Error(
					'unverified_email',
					__( 'This social account email is not verified enough to link to an existing account. Please sign in normally first.', 'smt-toolkit' )
				);
			}
			$wp_user = $email_user;
		} else {
			$wp_user = self::create_user( $provider, $provider_id, $email, $display_name );
			$created_new_user = ! is_wp_error( $wp_user ) && (bool) $wp_user;
		}

		if ( ! $wp_user || is_wp_error( $wp_user ) ) {
			return $wp_user instanceof WP_Error
				? $wp_user
				: new WP_Error( 'social_user', __( 'Could not create or load the user account.', 'smt-toolkit' ) );
		}

		update_user_meta( $wp_user->ID, 'smttool_social_' . $provider . '_id', $provider_id );

		if ( $created_new_user ) {
			do_action( 'smttool_social_new_user', $wp_user->ID, $provider );
		}

		wp_set_auth_cookie( $wp_user->ID, true );
		wp_set_current_user( $wp_user->ID );

		$redirect = function_exists( 'wc_get_account_endpoint_url' )
			? wc_get_account_endpoint_url( 'dashboard' )
			: home_url();

		wp_safe_redirect( $redirect );
		exit;
	}

	private static function create_user( string $provider, string $provider_id, string $email, string $display_name ): \WP_User|\WP_Error|false {

		$username = sanitize_user( $display_name ? $display_name : $provider . '_' . $provider_id, true );
		$username = strtolower( str_replace( ' ', '_', $username ) );

		$base = $username;
		$i    = 0;
		while ( username_exists( $username ) ) {
			$username = $base . '_' . wp_rand( 1000, 99999 );
			if ( ++$i > 5 ) {
				break;
			}
		}

		$role = function_exists( 'WC' ) ? 'customer' : 'subscriber';

		$user_data = [
			'user_login'   => $username,
			'user_pass'    => wp_generate_password( 20 ),
			'display_name' => $display_name,
			'role'         => $role,
		];

		if ( $email && ! self::is_placeholder_email( $email ) ) {
			$user_data['user_email'] = $email;
		}

		$user_id = wp_insert_user( $user_data );

		if ( is_wp_error( $user_id ) ) {
			return new WP_Error(
				'social_create_user',
				$user_id->get_error_message() ? $user_id->get_error_message() : __( 'Could not create the user account.', 'smt-toolkit' )
			);
		}

		return get_user_by( 'id', $user_id );
	}

	/* ------------------------------------------------------------------
	 * State nonce helpers
	 * ------------------------------------------------------------------ */

	private static function generate_state_nonce( string $provider ): string {
		$state = wp_generate_password( 32, false );
		SMTTOOL_Cache::set_transient( 'smttool_oauth_state_' . $state, $provider, 10 * MINUTE_IN_SECONDS );

		// Bind the state to THIS visitor's browser. The transient alone proves a
		// state was issued, but not that it was issued to the browser now hitting
		// the callback — that gap allows login-CSRF (an attacker lures a victim to
		// a callback URL carrying the attacker's own valid code+state, logging the
		// victim into the attacker's social-linked account). We mirror the state
		// into the visitor's WooCommerce session, whose cookie identifies the
		// browser and which an attacker cannot write to on the victim's behalf.
		self::bind_state_to_session( $provider, $state );

		return $state;
	}

	/**
	 * Store the issued state in the visitor's WC session (browser-bound).
	 * No-op when WooCommerce / its session is unavailable, in which case the
	 * flow degrades to transient-only validation (non-WC environments).
	 */
	private static function bind_state_to_session( string $provider, string $state ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		// Ensure a session (and its identifying cookie) exists so the binding
		// survives the provider round-trip and is readable on the callback.
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		WC()->session->set( 'smttool_oauth_state_' . $provider, $state );
	}

	private static function verify_state_nonce( string $state, string $provider ): bool {
		if ( ! $state ) {
			return false;
		}

		$stored_provider = SMTTOOL_Cache::get_transient( 'smttool_oauth_state_' . $state );
		if ( $stored_provider !== $provider ) {
			return false;
		}

		// Single-use: consume the transient regardless of the binding check below.
		SMTTOOL_Cache::delete_transient( 'smttool_oauth_state_' . $state );

		// Browser binding: when a WC session is present it MUST carry the same
		// state we issued for this provider. A login-CSRF victim's session holds
		// no (or a different) state, so the forged callback is rejected here.
		// Skipped only when no WC session exists at all (non-WC environments),
		// preserving the previous transient-only behaviour for those setups.
		if ( function_exists( 'WC' ) && WC()->session ) {
			$session_key   = 'smttool_oauth_state_' . $provider;
			$session_state = (string) WC()->session->get( $session_key, '' );
			WC()->session->__unset( $session_key );

			if ( '' === $session_state || ! hash_equals( $session_state, $state ) ) {
				return false;
			}
		}

		return true;
	}

	private static function get_remote_error( $response, string $code, string $default_message ): ?WP_Error {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( $code, $response->get_error_message() ?: $default_message );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 400 || $status === 0 ) {
			$body    = json_decode( wp_remote_retrieve_body( $response ), true );
			$message = $default_message;

			if ( is_array( $body ) ) {
				$error   = $body['error'] ?? null;
				$message = $body['error_description']
					?? $body['message']
					?? ( is_array( $error ) ? ( $error['message'] ?? null ) : null )
					?? ( is_string( $error ) ? $error : null )
					?? $default_message;
			}

			$message = sanitize_text_field( wp_strip_all_tags( (string) $message ) );

			return new WP_Error( $code, $message ?: $default_message, [ 'status' => $status ] );
		}

		return null;
	}

	private static function redirect_with_error( $error ): void {
		$message = is_wp_error( $error ) ? $error->get_error_message() : (string) $error;
		$message = $message ? $message : __( 'Social login failed. Please try again.', 'smt-toolkit' );
		$token   = wp_generate_password( 20, false );

		SMTTOOL_Cache::set_transient( 'smttool_social_login_error_' . $token, $message, 10 * MINUTE_IN_SECONDS );

		$url = add_query_arg( 'smttool_social_error', rawurlencode( $token ), self::get_login_page_url() );

		wp_safe_redirect( $url );
		exit;
	}

	private static function consume_login_error_message(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = isset( $_GET['smttool_social_error'] ) ? sanitize_text_field( wp_unslash( $_GET['smttool_social_error'] ) ) : '';
		if ( ! $token ) {
			return '';
		}

		$message = SMTTOOL_Cache::get_transient( 'smttool_social_login_error_' . $token );
		SMTTOOL_Cache::delete_transient( 'smttool_social_login_error_' . $token );

		return is_string( $message ) ? $message : '';
	}

	private static function get_login_page_url(): string {
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$my_account = wc_get_page_permalink( 'myaccount' );
			if ( $my_account ) {
				return $my_account;
			}
		}

		return wp_login_url();
	}
}
