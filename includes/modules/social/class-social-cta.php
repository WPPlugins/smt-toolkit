<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Social_Cta {

	public static function init(): void {
		add_shortcode( 'smttool_social_cta', [ __CLASS__, 'render_shortcode' ] );
	}

	public static function enqueue_assets(): void {

		$settings = SMTTOOL_Data_Provider::get_social();
		$channels = $settings['cta']['channels'] ?? [];

		if ( empty( $channels ) ) {
			return;
		}

		wp_enqueue_script(
			'smttool-social-cta',
			SMTTOOL_URL . 'includes/modules/social/assets/js/social-cta.js',
			[],
			SMTTOOL_VERSION,
			true
		);
	}

	public static function render_cta_widget(): void {

		// Guard: block-widget-editor REST calls invoke wp_footer to capture scripts;
		// bail early so CTA HTML is not injected below every widget in the editor.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}

		$settings          = SMTTOOL_Data_Provider::get_social();
		$cta               = $settings['cta'] ?? [];
		$channels          = $cta['channels']          ?? [];
		$whatsapp_facebook = ! empty( $cta['whatsapp_facebook'] );

		// Allow viber:// protocol (not in wp_allowed_protocols() by default)
		$allowed_protocols = array_merge( wp_allowed_protocols(), [ 'viber' ] );

		if ( empty( $channels ) ) {
			return;
		}

		?>
		<div class="smt-cta" id="smt-cta">
			<button class="smt-cta-toggle" id="smt-cta-toggle" aria-expanded="false" aria-label="<?php esc_attr_e( 'Contact', 'smt-toolkit' ); ?>">
				<span class="smt-cta-icon" aria-hidden="true"></span>
			</button>
			<ul class="smt-cta-list" id="smt-cta-list" hidden>
				<?php
				foreach ( $channels as $channel ) :
					$type  = sanitize_key( $channel['type']  ?? '' );
					$label = sanitize_text_field( $channel['label'] ?? '' );
					$value = sanitize_text_field( $channel['value'] ?? '' );

					if ( ! $type || ! $value ) {
						continue;
					}

					$href   = self::build_href( $type, $value, $whatsapp_facebook );
					$target = in_array( $type, [ 'phone', 'email' ], true ) ? '_self' : '_blank';
					$display_label = $label ? $label : ucfirst( $type );
				?>
				<li class="smt-cta-item smt-cta-<?php echo esc_attr( $type ); ?>">
					<a
						href="<?php echo esc_url( $href, $allowed_protocols ); ?>"
						<?php if ( '_blank' === $target ) : ?>target="_blank"<?php endif; ?>
						rel="noopener noreferrer"
						class="smt-cta-link"
					>
						<span class="smt-cta-channel-label"><?php echo esc_html( $display_label ); ?></span>
					</a>
				</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	public static function render_shortcode(): string {
		self::enqueue_assets();

		ob_start();
		self::render_cta_widget();
		return (string) ob_get_clean();
	}

	/* ------------------------------------------------------------------
	 * Href builders
	 * ------------------------------------------------------------------ */

	private static function build_href( string $type, string $value, bool $whatsapp_facebook ): string {

		switch ( $type ) {
			case 'phone':
				// Strip everything except digits and leading +
				$clean = '+' === substr( $value, 0, 1 )
					? '+' . preg_replace( '/[^0-9]/', '', substr( $value, 1 ) )
					: preg_replace( '/[^0-9]/', '', $value );
				return 'tel:' . $clean;

			case 'email':
				return 'mailto:' . sanitize_email( $value );

			case 'viber':
				$clean = preg_replace( '/[^0-9+]/', '', $value );
				return 'viber://chat?number=' . rawurlencode( $clean );

			case 'telegram':
				$handle = ltrim( $value, '@' );
				return 'https://t.me/' . rawurlencode( $handle );

			case 'whatsapp':
				if ( $whatsapp_facebook && self::is_facebook_for_woocommerce_active() ) {
					$fb_number = get_option( 'wc_facebook_messenger_chat_dialog_whatsapp_number', '' );
					if ( $fb_number ) {
						$clean = preg_replace( '/[^0-9+]/', '', $fb_number );
						return 'https://wa.me/' . rawurlencode( $clean );
					}
				}
				$clean = preg_replace( '/[^0-9+]/', '', $value );
				return 'https://wa.me/' . rawurlencode( $clean );

			case 'instagram':
				$handle = ltrim( $value, '@' );
				return 'https://instagram.com/' . rawurlencode( $handle );

			default:
				return '#';
		}
	}

	private static function is_facebook_for_woocommerce_active(): bool {
		return defined( 'WC_FACEBOOK_PLUGIN_VERSION' ) || class_exists( 'WC_Facebookcommerce' );
	}
}
