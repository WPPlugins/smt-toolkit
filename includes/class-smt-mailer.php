<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * SMTTOOL_Mailer - shared email helper used by Newsletter, Abandon Cart, and future mailer modules.
 *
 * Responsibilities:
 *  - Branded HTML template wrapping (logo, body, footer, Outlook compatibility)
 *  - Common user + site placeholder replacement
 *  - Atomic per-module hourly send-attempt reservations in the database
 *  - Thin wp_mail() wrapper with From/Reply-To headers
 */
class SMTTOOL_Mailer {

	/* ------------------------------------------------------------------
	 * Rate limiting
	 * Each module reserves attempts independently in fixed hourly windows.
	 * Failed attempts consume quota; expired counters are cleaned by cron.
	 * ------------------------------------------------------------------ */

	public static function get_hourly_count( string $module ): int {
		return SMTTOOL_Concurrency::count( 'mailer:' . $module, HOUR_IN_SECONDS );
	}
	public static function increment_hourly( string $module ): void {
		SMTTOOL_Concurrency::reserve( 'mailer:' . $module, PHP_INT_MAX, HOUR_IN_SECONDS );
	}
	public static function can_send( string $module, int $limit ): bool {
		return self::get_hourly_count( $module ) < $limit;
	}

	/* ------------------------------------------------------------------
	 * Core send
	 * ------------------------------------------------------------------ */

	/**
	 * Send a single HTML email.
	 *
	 * @param string $to_email       Recipient email address.
	 * @param string $subject        Email subject (plain text).
	 * @param string $html_body      Full HTML document (use wrap_in_template() first).
	 * @param string $from_name      Sender display name.
	 * @param string $from_address   Sender email address.
	 * @param string $module         Module identifier for rate-limit tracking ('' to skip).
	 * @return bool                  true if wp_mail() succeeded.
	 */
	public static function send_email(
		string $to_email,
		string $subject,
		string $html_body,
		string $from_name,
		string $from_address,
		string $module = ''
	): bool {

		$headers = [
			'Content-Type: text/html; charset=UTF-8',
			"From: {$from_name} <{$from_address}>",
			"Reply-To: {$from_name} <{$from_address}>",
		];

		if ( $module ) {
			$settings = match ( $module ) {
				'newsletter' => SMTTOOL_Data_Provider::get_newsletter(),
				'abandon_cart' => SMTTOOL_Data_Provider::get_abandon_cart(),
				'rewards' => SMTTOOL_Data_Provider::get_rewards(),
				default => [],
			};
			$limit = max( 1, (int) ( $settings['rate_limit'] ?? $settings['emails_per_hour'] ?? 50 ) );
			if ( ! SMTTOOL_Concurrency::reserve( 'mailer:' . $module, $limit, HOUR_IN_SECONDS ) ) return false;
		}
		$result = wp_mail( $to_email, $subject, $html_body, $headers );

		return $result;
	}

	/* ------------------------------------------------------------------
	 * Common placeholder replacement
	 * ------------------------------------------------------------------ */

	/**
	 * Replace common user + site placeholders in a template string.
	 * Module-specific placeholders (e.g. {{unsubscribe}}, {{cart_items}})
	 * should be replaced by the calling module before or after this method.
	 *
	 * @param WP_User $user
	 * @param string  $template
	 * @param array   $settings  Module settings array (used for {{from_name}}).
	 * @return string
	 */
	public static function replace_common_placeholders(
		WP_User $user,
		string $template,
		array $settings = []
	): string {

		$map = [
			'{{username}}'          => $user->user_login,
			'{{user_display_name}}' => $user->display_name,
			'{{user_first_name}}'   => $user->first_name ?: $user->display_name,
			'{{user_last_name}}'    => $user->last_name,
			'{{user_email}}'        => $user->user_email,
			'{{site_name}}'         => get_bloginfo( 'name' ),
			'{{site_url}}'          => esc_url( home_url( '/' ) ),
			'{{date}}'              => wp_date( get_option( 'date_format' ) ),
			'{{current_year}}'      => wp_date( 'Y' ),
			'{{admin_email}}'       => get_option( 'admin_email' ),
			'{{from_name}}'         => sanitize_text_field( $settings['from_name'] ?? get_bloginfo( 'name' ) ),
		];

		return str_replace( array_keys( $map ), array_values( $map ), $template );
	}

	/* ------------------------------------------------------------------
	 * HTML template wrapper
	 * ------------------------------------------------------------------ */

	/**
	 * Wrap a body HTML fragment in a complete, email-client-compatible HTML document.
	 *
	 * Features:
	 *  - role="presentation" on all tables
	 *  - Explicit height attribute on logo <img> (Outlook ignores CSS max-height)
	 *  - bgcolor attribute on outer table (Outlook ignores CSS background)
	 *  - padding on <td>, not <table> (Outlook ignores table padding)
	 *  - MSO conditional comments for Outlook 600 px width fix
	 *  - Site name text fallback when no logo URL is provided
	 *
	 * @param string $body      Email body HTML (pre-processed, may contain tables).
	 * @param array  $settings  ['logo_url', 'from_name', 'footer'] from any module's settings.
	 * @return string           Complete HTML document ready for wp_mail().
	 */
	public static function wrap_in_template( string $body, array $settings ): string {

		$logo_url    = esc_url( $settings['logo_url'] ?? '' );
		$site_name   = esc_html( get_bloginfo( 'name' ) );
		$footer_text = wp_kses_post( $settings['footer'] ?? '' );

		// Logo - explicit height attribute (not CSS max-height) for Outlook.
		// alt = site name so the brand is visible when image is blocked / broken.
		$logo_html = $logo_url
			? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
				. '<td align="center" style="padding:20px 0 14px">'
				. '<img src="' . $logo_url . '" height="60" border="0" alt="' . $site_name . '" style="height:60px;width:auto;display:block;margin:0 auto">'
				. '</td></tr></table>'
			: '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
				. '<td align="center" style="padding:20px 0 14px;font-size:20px;font-weight:bold;color:#333">'
				. $site_name
				. '</td></tr></table>';

		$footer_html = $footer_text
			? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
				. '<td style="padding-top:24px;border-top:1px solid #e5e5e5;font-size:12px;color:#999;text-align:center;line-height:1.6">'
				. $footer_text
				. '</td></tr></table>'
			: '';

		return '<!DOCTYPE html>
<html lang="' . esc_attr( str_replace( '_', '-', get_locale() ) ) . '">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
</head>
<body style="margin:0;padding:0;background-color:#f4f4f4;font-family:Arial,Helvetica,sans-serif;color:#333333;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f4f4f4">
<tr><td style="padding:28px 16px" align="center">
<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#ffffff;border-radius:8px">
<tr>
<td style="padding:32px 36px;font-size:15px;line-height:1.7;color:#333333">
' . $logo_html . '
' . $body . '
' . $footer_html . '
</td>
</tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr>
</table>
</body></html>';
	}
}
