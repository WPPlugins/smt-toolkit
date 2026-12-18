<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Reward notifications - popup queue + email with rate limiting.
 *
 * Email branding (logo, From, footer) is sourced from the Newsletter module's
 * Email Settings when available; falls back to hardcoded site defaults.
 * Emails are wrapped with SMTTOOL_Mailer::wrap_in_template() for a consistent,
 * Outlook-compatible layout identical to newsletter emails.
 *
 * Rate limiting is delegated to SMTTOOL_Mailer::can_send() / increment_hourly()
 * under the 'rewards' module key - no separate transient logic needed here.
 */
class SMTTOOL_Rewards_Emails {

	/* ============================================================
	   MAIN DISPATCHER
	============================================================ */

	/**
	 * Send notification based on settings.
	 *
	 * @param int    $user_id
	 * @param int    $points      Amount just credited.
	 * @param string $type        popup|email|both|none
	 * @param string $extra       Additional token value (e.g. order total).
	 * @param string $action_name Human-readable action name for {action_name} token.
	 */
	public static function notify( int $user_id, int $points, string $type = 'popup', string $extra = '', string $action_name = '' ): void {

		if ( $type === 'none' || $user_id <= 0 || $points <= 0 ) return;

		$settings     = SMTTOOL_Rewards_Points::get_settings();
		$notification = $settings['notification'] ?? [];
		$popup_on     = ! empty( $notification['popup_enabled'] );
		$email_on     = ! empty( $notification['email_enabled'] );

		if ( $popup_on && ( $type === 'popup' || $type === 'both' ) ) {
			self::queue_popup( $user_id, $points, $notification, $extra, $action_name );
		}

		if ( $email_on && ( $type === 'email' || $type === 'both' ) ) {
			self::send_email( $user_id, $points, $notification, $extra, $action_name );
		}
	}

	/* ============================================================
	   POPUP
	============================================================ */

	public static function queue_popup( int $user_id, int $points, array $notification, string $extra = '', string $action_name = '' ): void {

		$user      = get_userdata( $user_id );
		$user_name = $user ? $user->display_name : '';

		$subject = self::format( $notification['subject'] ?? '', $points, $extra, $action_name, $user_name );
		$body    = self::format( $notification['body']    ?? '', $points, $extra, $action_name, $user_name );

		// Skip empty notifications entirely so we don't render an empty box.
		if ( '' === trim( $subject ) && '' === trim( $body ) ) {
			return;
		}

		// Per-user advisory lock to serialise read-modify-write of the popup
		// queue and prevent a concurrent notify() call from dropping an entry.
		// add_option returns false if the option already exists → lock held.
		$lock_key = 'smttool_rwd_popup_lock_' . $user_id;
		$acquired = false;
		for ( $i = 0; $i < 5; $i++ ) {
			if ( add_option( $lock_key, time(), '', 'no' ) ) {
				$acquired = true;
				break;
			}
			usleep( 50000 ); // 50 ms
		}

		try {
			$raw     = get_user_meta( $user_id, SMTTOOL_Rewards_Points::META_POPUP, true ) ?: '[]';
			$pending = json_decode( $raw, true );
			if ( ! is_array( $pending ) ) $pending = [];

			// Store as {subject, body} pair. The JS frontend is backward-compatible
			// and still handles plain-string entries from older versions.
			$pending[] = [
				'subject' => wp_strip_all_tags( $subject ),
				'body'    => wp_kses_post( $body ),
			];

			// Cap queue length to prevent runaway meta growth from a misbehaving
			// cron — keep the newest 20 entries.
			if ( count( $pending ) > 20 ) {
				$pending = array_slice( $pending, -20 );
			}

			// user_meta is unslashed by WordPress before saving. JSON unicode
			// escapes must therefore be slashed, otherwise "\u0412" becomes
			// "u0412" and the frontend shows the escape text to customers.
			update_user_meta( $user_id, SMTTOOL_Rewards_Points::META_POPUP, wp_slash( wp_json_encode( $pending, JSON_UNESCAPED_UNICODE ) ) );
		} finally {
			if ( $acquired ) {
				delete_option( $lock_key );
			}
		}
	}

	/* ============================================================
	   EMAIL
	============================================================ */

	public static function send_email( int $user_id, int $points, array $notification, string $extra = '', string $action_name = '' ): void {

		$settings = SMTTOOL_Rewards_Points::get_settings();
		$max      = max( 1, (int) ( $settings['emails_per_hour'] ?? 10 ) );

		if ( ! SMTTOOL_Mailer::can_send( 'rewards', $max ) ) return;

		$user = get_userdata( $user_id );
		if ( ! $user ) return;

		$user_name      = $user->display_name;
		$email_settings = self::get_email_settings();

		$subject = wp_specialchars_decode(
			self::format( $notification['subject'] ?? '', $points, $extra, $action_name, $user_name )
		);
		$body    = self::format( $notification['body'] ?? '', $points, $extra, $action_name, $user_name );

		// Wrap in branded template (logo + footer) - same layout as newsletter emails.
		$html = SMTTOOL_Mailer::wrap_in_template( $body, $email_settings );

		SMTTOOL_Mailer::send_email(
			$user->user_email,
			$subject,
			$html,
			$email_settings['from_name'],
			$email_settings['from_address'],
			'rewards'
		);
	}

	/* ============================================================
	   EMAIL BRANDING SETTINGS
	============================================================ */

	/**
	 * Returns email settings (logo, From, footer) sourced from the Newsletter
	 * module when configured, otherwise falls back to hardcoded site defaults.
	 */
	protected static function get_email_settings(): array {

		$defaults = [
			'logo_url'     => '',
			'from_name'    => get_bloginfo( 'name' ),
			'from_address' => (string) get_option( 'admin_email' ),
			'footer'       => '',
		];

		$nl = SMTTOOL_Data_Provider::get_newsletter();

		return [
			'logo_url'     => $nl['logo_url']     ?? $defaults['logo_url'],
			'from_name'    => ( $nl['from_name']    ?? '' ) ?: $defaults['from_name'],
			'from_address' => ( $nl['from_address'] ?? '' ) ?: $defaults['from_address'],
			'footer'       => ( $nl['footer']       ?? '' ) ?: $defaults['footer'],
		];
	}

	/* ============================================================
	   FORMATTING
	============================================================ */

	/**
	 * Replace all supported tokens in a notification template.
	 *
	 * Available tokens: {points}, {point_name}, {extra}, {action_name}, {user_name}
	 */
	protected static function format(
		string $tpl,
		int    $points,
		string $extra       = '',
		string $action_name = '',
		string $user_name   = ''
	): string {

		$point_name = SMTTOOL_Rewards_Points::point_name( $points );

		return str_replace(
			[ '{points}', '{point_name}', '{extra}', '{action_name}', '{user_name}' ],
			[ $points,    $point_name,    $extra,    $action_name,    $user_name   ],
			$tpl
		);
	}

}
