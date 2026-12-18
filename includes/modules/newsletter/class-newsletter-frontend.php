<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Newsletter_Frontend {

	private const NOTICE_COOKIE = 'smttool_nl_unsub_notice';

	public static function init(): void {

		// Unsubscribe handler (early, before any output)
		add_action( 'init', [ __CLASS__, 'handle_unsubscribe' ], 1 );

		// Unsubscribe success notice
		add_action( 'wp_footer', [ __CLASS__, 'render_unsub_notice' ] );

		// Registration - WooCommerce
		add_action( 'woocommerce_register_form',      [ __CLASS__, 'render_registration_checkbox' ] );
		add_action( 'woocommerce_created_customer',   [ __CLASS__, 'save_registration_preference' ] );

		// Registration - default WordPress
		add_action( 'register_form',    [ __CLASS__, 'render_registration_checkbox' ] );
		add_action( 'user_register',    [ __CLASS__, 'save_registration_preference' ] );

		// Social Login new-user hook
		add_action( 'smttool_social_new_user', [ __CLASS__, 'subscribe_new_user' ] );

		// My Account - WooCommerce
		add_action( 'woocommerce_edit_account_form',        [ __CLASS__, 'render_account_checkbox' ] );
		add_action( 'woocommerce_save_account_details',     [ __CLASS__, 'save_account_preference' ] );

		// My Account - WordPress admin profile
		add_action( 'show_user_profile', [ __CLASS__, 'render_profile_checkbox' ] );
		add_action( 'edit_user_profile', [ __CLASS__, 'render_profile_checkbox' ] );
		add_action( 'personal_options_update',  [ __CLASS__, 'save_profile_preference' ] );
		add_action( 'edit_user_profile_update', [ __CLASS__, 'save_profile_preference' ] );
	}

	/* ------------------------------------------------------------------
	 * Unsubscribe via link
	 * ------------------------------------------------------------------ */

	public static function handle_unsubscribe(): void {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['smttool_nl_unsub'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token   = sanitize_text_field( wp_unslash( $_GET['smttool_nl_unsub'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$user_id = absint( $_GET['uid'] ?? 0 );

		if ( ! $user_id || ! $token ) {
			return;
		}

		require_once __DIR__ . '/class-newsletter-mailer.php';
		$expected = SMTTOOL_Newsletter_Mailer::get_unsub_token( $user_id );

		if ( ! hash_equals( $expected, $token ) ) {
			wp_die( esc_html__( 'Invalid unsubscribe link.', 'smt-toolkit' ) );
		}

		update_user_meta( $user_id, 'smttool_newsletter_subscribed', '0' );

		self::set_unsub_notice_cookie( true );
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}

	public static function render_unsub_notice(): void {
		if ( empty( $_COOKIE[ self::NOTICE_COOKIE ] ) || '1' !== $_COOKIE[ self::NOTICE_COOKIE ] ) {
			return;
		}

		self::set_unsub_notice_cookie( false );
		echo '<div style="position:fixed;bottom:24px;right:24px;background:#333;color:#fff;padding:14px 22px;border-radius:8px;z-index:99999;font-size:14px;box-shadow:0 4px 16px rgba(0,0,0,.2)">'
			. esc_html__( 'You have been unsubscribed from the newsletter.', 'smt-toolkit' )
			. '</div>';
		// Headers are already sent in wp_footer, so the setcookie() above is a
		// no-op — expire the cookie client-side so the notice shows only once.
		echo '<script>document.cookie=' . wp_json_encode( self::NOTICE_COOKIE . '=; Max-Age=0; path=' . ( COOKIEPATH ? COOKIEPATH : '/' ) ) . ';</script>';
	}

	private static function set_unsub_notice_cookie( bool $enabled ): void {
		if ( headers_sent() ) {
			return;
		}

		$params = [
			'expires'  => $enabled ? time() + MINUTE_IN_SECONDS : time() - HOUR_IN_SECONDS,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		];

		setcookie( self::NOTICE_COOKIE, $enabled ? '1' : '', $params );

		if ( $enabled ) {
			$_COOKIE[ self::NOTICE_COOKIE ] = '1';
		} else {
			unset( $_COOKIE[ self::NOTICE_COOKIE ] );
		}
	}

	/* ------------------------------------------------------------------
	 * Registration checkbox
	 * ------------------------------------------------------------------ */

	public static function render_registration_checkbox(): void {
		?>
		<p class="form-row form-row-wide">
			<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
				<input type="hidden" name="smttool_nl_subscribe_present" value="1">
				<input
					type="checkbox"
					class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox"
					name="smttool_nl_subscribe"
					id="smttool_nl_subscribe"
					value="1"
					checked
				>
				<span><?php esc_html_e( 'Receive news and offers', 'smt-toolkit' ); ?></span>
			</label>
		</p>
		<?php
	}

	public static function save_registration_preference( int $user_id ): void {
		// Only act when the registration form actually contained our checkbox.
		// user_register fires for EVERY user creation (wp-admin "Add User",
		// REST, imports, checkout) — without this marker, all of those would
		// be silently marked '0' (unsubscribed) just because no checkbox was
		// posted, breaking the "no meta = subscribed" default model.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST['smttool_nl_subscribe_present'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$subscribed = isset( $_POST['smttool_nl_subscribe'] ) ? '1' : '0';
		update_user_meta( $user_id, 'smttool_newsletter_subscribed', $subscribed );
	}

	/* ------------------------------------------------------------------
	 * Auto-subscribe on Social Login
	 * ------------------------------------------------------------------ */

	public static function subscribe_new_user( int $user_id ): void {
		update_user_meta( $user_id, 'smttool_newsletter_subscribed', '1' );
	}

	/* ------------------------------------------------------------------
	 * My Account (WooCommerce)
	 * ------------------------------------------------------------------ */

	public static function render_account_checkbox(): void {
		$user_id    = get_current_user_id();
		$subscribed = get_user_meta( $user_id, 'smttool_newsletter_subscribed', true );
		$checked    = $subscribed !== '0'; // empty = new user = subscribed by default
		?>
		<p class="woocommerce-form-row form-row form-row-wide">
			<label for="smttool_nl_subscribe_account">
				<input
					type="checkbox"
					name="smttool_nl_subscribe"
					id="smttool_nl_subscribe_account"
					value="1"
					<?php checked( $checked ); ?>
				>
				<?php esc_html_e( 'Receive news and offers', 'smt-toolkit' ); ?>
			</label>
		</p>
		<?php
	}

	public static function save_account_preference( int $user_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$subscribed = isset( $_POST['smttool_nl_subscribe'] ) ? '1' : '0';
		update_user_meta( $user_id, 'smttool_newsletter_subscribed', $subscribed );
	}

	/* ------------------------------------------------------------------
	 * WordPress admin profile
	 * ------------------------------------------------------------------ */

	public static function render_profile_checkbox( WP_User $user ): void {
		$subscribed = get_user_meta( $user->ID, 'smttool_newsletter_subscribed', true );
		$checked    = $subscribed !== '0';
		?>
		<table class="form-table">
			<tr>
				<th><?php esc_html_e( 'Newsletter', 'smt-toolkit' ); ?></th>
				<td>
					<label>
						<input
							type="checkbox"
							name="smttool_nl_subscribe"
							value="1"
							<?php checked( $checked ); ?>
						>
						<?php esc_html_e( 'Receive news and offers', 'smt-toolkit' ); ?>
					</label>
				</td>
			</tr>
		</table>
		<?php
	}

	public static function save_profile_preference( int $user_id ): void {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$subscribed = isset( $_POST['smttool_nl_subscribe'] ) ? '1' : '0';
		update_user_meta( $user_id, 'smttool_newsletter_subscribed', $subscribed );
	}
}
