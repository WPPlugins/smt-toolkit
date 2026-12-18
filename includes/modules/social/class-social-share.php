<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Social_Share {

	public static function init(): void {
		add_shortcode( 'smttool_social_share', [ __CLASS__, 'render_shortcode' ] );
	}

	/**
	 * Render share buttons for a specific product.
	 * Legacy helper kept for templates that want product-specific rendering.
	 *
	 * @param int $product_id
	 */
	public static function render_for_product( int $product_id ): void {
		if ( ! $product_id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside render_buttons()
		echo self::render_buttons( $product_id );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Return an array of { id, url } share objects for a given product.
	 * Used by Quick View to build social buttons from enabled providers only.
	 *
	 * @param int $product_id
	 * @return array<array{id:string,url:string}>
	 */
	public static function get_share_urls( int $product_id ): array {

		$providers = self::get_enabled();
		if ( empty( $providers ) ) return [];

		$product = wc_get_product( $product_id );
		if ( ! $product ) return [];

		$url   = get_permalink( $product_id );
		$title = html_entity_decode( $product->get_name(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$desc  = html_entity_decode( wp_strip_all_tags( $product->get_short_description() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$image = (string) get_the_post_thumbnail_url( $product_id, 'large' );

		$result = [];
		foreach ( $providers as $provider ) {
			$result[] = [
				'id'  => $provider,
				'url' => self::build_url( $provider, $url, $title, $desc, $image ),
			];
		}

		return $result;
	}

	private static function get_enabled(): array {
		$s       = SMTTOOL_Data_Provider::get_social();
		$enabled = $s['social_share']['enabled'] ?? [];

		return array_keys( array_filter( [
			'facebook'  => ! empty( $enabled['facebook'] ),
			'twitter'   => ! empty( $enabled['twitter'] ),
			'pinterest' => ! empty( $enabled['pinterest'] ),
			'viber'     => ! empty( $enabled['viber'] ),
			'whatsapp'  => ! empty( $enabled['whatsapp'] ),
			'telegram'  => ! empty( $enabled['telegram'] ),
		] ) );
	}

	/* ------------------------------------------------------------------
	 * Enqueue - only popup opener script, no CSS (theme handles styling)
	 * ------------------------------------------------------------------ */

	public static function enqueue_assets(): void {
		if ( empty( self::get_enabled() ) ) {
			return;
		}

		SMTTOOL_Assets::inline( 'smttool-social-share', SMTTOOL_Assets::SOCIAL_SHARE, [] );
		wp_enqueue_script( 'smttool-social-share' );
	}

	/* ------------------------------------------------------------------
	 * Share URL builders
	 * Each URL includes all supported parameters (title, image, desc).
	 * ------------------------------------------------------------------ */

	private static function build_url( string $provider, string $url, string $title, string $desc, string $image ): string {

		$eu    = rawurlencode( $url );
		$et    = rawurlencode( $title );
		$ei    = rawurlencode( $image );

		// Build a compact text snippet for messengers (title + first 120 chars of desc)
		$snippet = $title;
		if ( $desc ) {
			$snippet .= ' - ' . mb_substr( $desc, 0, 120 );
		}
		$es = rawurlencode( $snippet );

		switch ( $provider ) {
			case 'facebook':
				// sharer.php reads OG tags first; `picture` / `title` / `description`
				// serve as fallback when OG tags are absent on the shared page.
				$fb = [ 'u' => $url ];
				if ( $image ) {
					$fb['picture'] = $image;
				}
				$fb['title'] = $title;
				if ( $desc ) {
					$fb['description'] = mb_substr( $desc, 0, 100 );
				}
				return 'https://www.facebook.com/sharer/sharer.php?' . http_build_query( $fb );

			case 'twitter':
				// `text` accepts title; the URL is appended automatically by Twitter.
				return 'https://twitter.com/intent/tweet?url=' . $eu . '&text=' . $et;

			case 'pinterest':
				// `media` = direct image URL, `description` = caption text.
				$media = $image ? '&media=' . $ei : '';
				$pdesc = $desc ? rawurlencode( $title . ' - ' . mb_substr( $desc, 0, 500 ) ) : $et;
				return 'https://pinterest.com/pin/create/button/?url=' . $eu . '&description=' . $pdesc . $media;

			case 'viber':
				// App protocol - opens Viber and forwards a message.
				return 'viber://forward?text=' . $es . '%0A' . $eu;

			case 'whatsapp':
				// wa.me opens WhatsApp Web on desktop, app on mobile.
				return 'https://wa.me/?text=' . $es . '%0A' . $eu;

			case 'telegram':
				// `text` is shown above the URL preview.
				return 'https://t.me/share/url?url=' . $eu . '&text=' . rawurlencode( $snippet );
		}

		return '#';
	}

	/* ------------------------------------------------------------------
	 * Render share buttons
	 * ------------------------------------------------------------------ */

	/**
	 * Render share buttons for an arbitrary URL + title.
	 * Respects the same enabled-provider settings and mobile rules as the
	 * post-based render. Used by contexts without a post ID (e.g. wishlist
	 * share link, custom landing pages).
	 *
	 * @param string $url   The canonical URL to share.
	 * @param string $title Share title / text (plain, not HTML-escaped).
	 * @return string       HTML string or empty string when no providers enabled.
	 */
	public static function render_for_url( string $url, string $title ): string {
		$providers = self::get_enabled();
		if ( empty( $providers ) ) {
			return '';
		}
		return self::render_buttons_core( $providers, $url, $title, '', '' );
	}

	private static function render_buttons( int $post_id = 0 ): string {

		// Fall back to global $post when no specific ID is given (standard loop context).
		if ( ! $post_id ) {
			global $post;
			if ( ! $post ) {
				return '';
			}
			$post_id = $post->ID;
		}

		$providers = self::get_enabled();
		if ( empty( $providers ) ) {
			return '';
		}

		$url   = get_permalink( $post_id );
		$title = html_entity_decode( get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// Short description (product) or excerpt (post)
		$desc      = '';
		$post_type = get_post_type( $post_id );
		if ( $post_type === 'product' && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post_id );
			if ( $product ) {
				$desc = html_entity_decode( wp_strip_all_tags( $product->get_short_description() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		if ( ! $desc && has_excerpt( $post_id ) ) {
			$desc = html_entity_decode( wp_strip_all_tags( get_the_excerpt( $post_id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		// Featured image (large enough for OG / Pinterest)
		$image = '';
		if ( has_post_thumbnail( $post_id ) ) {
			$image = (string) get_the_post_thumbnail_url( $post_id, 'large' );
		}

		return self::render_buttons_core( $providers, $url, $title, $desc, $image );
	}

	/**
	 * Core rendering loop shared by render_buttons() and render_for_url().
	 * Applies enabled-provider list, Viber mobile-only rule, and uniform markup.
	 */
	private static function render_buttons_core(
		array  $providers,
		string $url,
		string $title,
		string $desc,
		string $image
	): string {

		$labels = [
			'facebook'  => 'Facebook',
			'twitter'   => 'X / Twitter',
			'pinterest' => 'Pinterest',
			'viber'     => 'Viber',
			'whatsapp'  => 'WhatsApp',
			'telegram'  => 'Telegram',
		];

		// App protocols that should NOT be opened in a popup window
		$app_protocols = [ 'viber' ];

		$html      = '<div class="smt-social-share">';
		$is_mobile = wp_is_mobile();

		foreach ( $providers as $provider ) {
			// Viber uses app protocol (viber://) - only functional on mobile
			if ( 'viber' === $provider && ! $is_mobile ) {
				continue;
			}

			$share_url = self::build_url( $provider, $url, $title, $desc, $image );
			$label     = $labels[ $provider ] ?? $provider;
			$is_app    = in_array( $provider, $app_protocols, true );

			$html .= sprintf(
				'<a href="%s" class="smt-share-btn smt-share-%s"%s rel="noopener noreferrer">%s</a>',
				esc_url( $share_url, array_merge( wp_allowed_protocols(), [ 'viber' ] ) ),
				esc_attr( $provider ),
				$is_app ? '' : ' data-share-popup="1"',
				esc_html( $label )
			);
		}

		$html .= '</div>';

		return $html;
	}

	/* ------------------------------------------------------------------
	 * Output hooks
	 * ------------------------------------------------------------------ */

	public static function append_to_content( string $content ): string {

		// Legacy auto-append path. init() no longer hooks this automatically.
		if ( ! is_singular( 'post' ) ) {
			return $content;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside render_buttons()
		return $content . self::render_buttons();
	}

	public static function render_on_product(): void {

		if ( ! is_singular( 'product' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside render_buttons()
		echo self::render_buttons();
	}

	public static function render_shortcode( $atts = [] ): string {
		$atts = shortcode_atts(
			[
				'id'    => 0,
				'url'   => '',
				'title' => '',
			],
			(array) $atts,
			'smttool_social_share'
		);

		self::enqueue_assets();

		$url   = esc_url_raw( $atts['url'] );
		$title = sanitize_text_field( $atts['title'] );
		if ( $url && $title ) {
			return self::render_for_url( $url, $title );
		}

		return self::render_buttons( absint( $atts['id'] ) );
	}
}
