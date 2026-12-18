<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * SMTTOOL_Badges - unified product badge renderer.
 *
 * Owns the ONLY WC action hooks for badge output, guaranteeing a single
 * <div class="smt-badges"> wrapper regardless of how many modules are active.
 *
 * Modules contribute their badge HTML via the 'smttool_product_badges' filter:
 *
 *   add_filter( 'smttool_product_badges', function( array $badges, WC_Product $product ): array {
 *       $badges[] = '<span class="smt-badge my-type">Label</span>';
 *       return $badges;
 *   }, 10, 2 );
 *
 * Registered filter priorities (by convention):
 *   5  - Discount Engine onsale badge (fallback when Store Configuration is disabled)
 *   10 - Store Configuration badges (onsale / new / sold-out / featured / attribute / best-seller)
 *   20 - Discount Engine promo badge
 */
class SMTTOOL_Badges {

	public static function init(): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		add_action( 'smttool_product_badges_render', [ __CLASS__, 'all_badges' ], 10, 2 );
	}

	/**
	 * Collect all badge HTML strings via filter, then render the wrapper div.
	 * Called on both loop and single-product hooks.
	 */
	public static function all_badges( int $product_id = 0, array $args = [] ): void {

		// Resolve the product without mutating the global $product (which other
		// hooks/templates downstream may still rely on).
		if ( $product_id ) {
			$current = wc_get_product( $product_id );
		} else {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			global $product;
			$current = $product instanceof WC_Product ? $product : wc_get_product( get_the_ID() );
		}

		if ( ! $current instanceof WC_Product ) {
			return;
		}

		/**
		 * smttool_product_badges
		 *
		 * Each callback appends already-escaped HTML strings representing
		 * individual badge <span> elements.
		 *
		 * @param string[]   $badges  Accumulating array of badge HTML strings.
		 * @param WC_Product $product Current product object.
		 */
		$badges = (array) apply_filters( 'smttool_product_badges', [], $current );

		if ( empty( $badges ) ) {
			return;
		}

		$compact = array_key_exists( 'compact', $args ) ? (bool) $args['compact'] : true;
		$compact = (bool) apply_filters( 'smttool_product_badges_compact', $compact, $current, $product_id );

		self::render_badges( $badges, $compact );
	}

	private static function render_badges( array $badges, bool $compact ): void {
		$badges = array_values( array_filter( array_map( 'strval', $badges ) ) );
		$count  = count( $badges );
		$labels = [];

		foreach ( $badges as $html ) {
			$label = self::badge_label( $html );
			if ( $label !== '' ) {
				$labels[] = $label;
			}
		}

		$show_compact = $compact && $count > 1;
		$tooltip     = implode( ' ', $labels );
		$aria_label  = implode( ', ', $labels );

		// Compact-mode classes are filterable so themes can append their own
		// scoped class names (e.g. "smt-compact-hidden truffle-compact-hidden")
		// without forcing this plugin to hardcode theme-specific identifiers.
		$hidden_class  = (string) apply_filters( 'smttool_compact_hidden_class',  'smt-compact-hidden' );
		$count_class   = (string) apply_filters( 'smttool_compact_count_class',   'smt-compact-count' );
		$tooltip_class = (string) apply_filters( 'smttool_compact_tooltip_class', 'smt-compact-tooltip' );

		echo '<div class="smt-badges"';
		if ( $show_compact && $tooltip !== '' ) {
			echo ' data-tooltip="' . esc_attr( $tooltip ) . '" aria-label="' . esc_attr( $aria_label ) . '"';
		}
		echo '>';

		$first_classes = self::first_class_attr( $badges[0] ?? '' );
		if ( $first_classes === '' ) {
			$first_classes = 'smt-badge';
		}

		foreach ( $badges as $index => $html ) {
			if ( $show_compact && $index > 0 ) {
				$html = self::add_class_to_badge( $html, $hidden_class );
			}

			echo wp_kses_post( $html );

			if ( $show_compact && $index === 0 ) {
				echo '<span class="' . esc_attr( trim( $first_classes . ' ' . $count_class ) ) . '">+' . esc_html( (string) ( $count - 1 ) ) . '</span>';
			}
		}

		if ( $show_compact && ! empty( $labels ) ) {
			echo '<span class="' . esc_attr( $tooltip_class ) . '" aria-hidden="true">';
			foreach ( $labels as $label ) {
				echo '<span>' . esc_html( $label ) . '</span>';
			}
			echo '</span>';
		}

		echo '</div>';
	}

	private static function badge_label( string $html ): string {
		$text = trim( wp_strip_all_tags( $html ) );
		if ( $text !== '' ) {
			return $text;
		}

		foreach ( [ 'aria-label', 'title', 'data-label', 'data-badge' ] as $attr ) {
			$value = self::html_attr( $html, $attr );
			if ( $value !== '' ) {
				return $value;
			}
		}

		return '';
	}

	private static function first_class_attr( string $html ): string {
		return self::html_attr( $html, 'class' );
	}

	private static function html_attr( string $html, string $attr ): string {
		$pattern = '/\s' . preg_quote( $attr, '/' ) . '\s*=\s*([\'"])(.*?)\1/i';
		if ( preg_match( $pattern, $html, $matches ) ) {
			return trim( html_entity_decode( $matches[2], ENT_QUOTES, 'UTF-8' ) );
		}

		return '';
	}

	private static function add_class_to_badge( string $html, string $class ): string {
		if ( preg_match( '/\sclass\s*=\s*([\'"])(.*?)\1/i', $html ) ) {
			return (string) preg_replace(
				'/\sclass\s*=\s*([\'"])(.*?)\1/i',
				' class=$1$2 ' . esc_attr( $class ) . '$1',
				$html,
				1
			);
		}

		return (string) preg_replace( '/<([a-z0-9:-]+)/i', '<$1 class="' . esc_attr( $class ) . '"', $html, 1 );
	}
}
