<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Extracted discounts responsibilities; public hooks and signatures are unchanged. */
trait SMTTOOL_Discounts_Promo_Presentation {
	protected static function build_notices_html(): string {
		$profiles = self::get_all_profiles();
		if ( empty( $profiles ) ) return '';

		$cart_items = WC()->cart ? WC()->cart->get_cart() : [];
		$html       = '';

		foreach ( $profiles as $profile ) {
			$pid        = (int) $profile['id'];
			$conditions = self::get_profile_conditions( $pid );
			$rewards    = self::get_profile_rewards( $pid );
			if ( empty( $conditions ) || empty( $rewards ) ) continue;

			$non_reward_items = array_filter(
				$cart_items,
				static fn( $ci ) => empty( $ci[ self::CART_ITEM_PROMO_KEY ] ) || (int) $ci[ self::CART_ITEM_PROMO_KEY ] !== $pid
			);

			$progress = self::get_promo_progress( $profile, $conditions, $non_reward_items );

			// Only surface a promo that the customer is actually progressing
			// towards — keeps the cart/checkout quiet when many promos exist.
			//   1) Conditions fully met → prompt to add the reward (hidden once
			//      every product reward is already in the cart, or when the promo
			//      only grants auto-applied discounts with nothing to add).
			//   2) Conditions partially met (started but short) → show how many
			//      more items unlock the reward.
			//   Everything else (no qualifying items yet) is omitted entirely.
			if ( $progress['multiplier'] >= 1 ) {
				$block = self::build_promo_cart_complete_block( $profile, $rewards, $progress['multiplier'] );
			} elseif ( $progress['started'] && $progress['remaining'] > 0 ) {
				$block = self::build_promo_cart_partial_block( $profile, $conditions, $rewards, $progress );
			} else {
				continue;
			}

			if ( $block ) $html .= $block;
		}

		return $html ? '<div class="smt-promo-notices">' . $html . '</div>' : '';
	}

	public static function render_cart_promo_info(): void {
		// The wrapper div must ALWAYS be output (even when empty) so that
		// WC's AJAX fragment system can find and replace it.
		echo '<div class="smt-promo-notices-wrapper">';
		echo self::build_notices_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}

	public static function add_promo_notice_fragment( array $fragments ): array {
		$inner                                    = self::build_notices_html();
		$fragments['.smt-promo-notices-wrapper'] = '<div class="smt-promo-notices-wrapper">' . $inner . '</div>';
		return $fragments;
	}

	public static function render_product_promo_info( int $product_id = 0 ): void {

		// Resolve the product without mutating the global $product.
		if ( $product_id ) {
			$current = wc_get_product( $product_id );
		} else {
			global $product;
			$current = $product instanceof WC_Product ? $product : wc_get_product( get_the_ID() );
		}

		if ( ! $current instanceof WC_Product ) return;

		$pid      = (int) $current->get_id();
		$profiles = self::get_all_profiles();
		if ( empty( $profiles ) ) return;

		// Collect all IDs to check: parent + all variations (for variable products)
		$all_ids = self::get_product_id_family( $pid );

		$html = '';
		foreach ( $profiles as $profile ) {
			$profile_id = (int) $profile['id'];
			$conditions = self::get_profile_conditions( $profile_id );
			$rewards    = self::get_profile_rewards( $profile_id );
			if ( empty( $conditions ) && empty( $rewards ) ) continue;

			$in_condition = false;
			foreach ( $all_ids as $check_id ) {
				if ( self::product_in_any_condition( $check_id, $conditions ) ) {
					$in_condition = true;
					break;
				}
			}

			$in_reward = false;
			foreach ( $all_ids as $check_id ) {
				if ( self::product_in_any_reward( $check_id, $rewards ) ) {
					$in_reward = true;
					break;
				}
			}

			if ( ! $in_condition && ! $in_reward ) continue;

			$block = self::build_promo_block( $profile, $conditions, $rewards, false, 'product', 0 );
			if ( $block ) $html .= $block;
		}

		if ( $html ) {
			echo '<div class="smt-promo-product-info">' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	protected static function describe_profile_requirement_html( array $profile ): string {
		$threshold = self::profile_threshold( $profile );

		if ( 'sum' === $threshold['type'] ) {
			$amount = function_exists( 'wc_price' )
				? wp_strip_all_tags( wc_price( $threshold['value'] ) )
				: number_format_i18n( $threshold['value'], 2 );

			return '<strong>' . esc_html__( 'Amount (sum)', 'smt-toolkit' ) . ': ' . esc_html( $amount ) . '</strong>';
		}

		$quantity = max( 1, (int) round( $threshold['value'] ) );

		return '<strong>' . esc_html__( 'Quantity (pcs)', 'smt-toolkit' ) . ': ' . esc_html( (string) $quantity ) . '</strong>';
	}

	protected static function describe_product_buy_requirements_html( array $profile, array $conditions ): string {
		$items_html      = self::describe_conditions_intersection_html( $conditions );
		$items_sentence  = $items_html . '.';
		$threshold      = self::profile_threshold( $profile );

		if ( 'sum' === $threshold['type'] ) {
			$amount = function_exists( 'wc_price' )
				? wp_strip_all_tags( wc_price( $threshold['value'] ) )
				: number_format_i18n( $threshold['value'], 2 );

			/* translators: %s: minimum promo amount */
			$requirement = sprintf( esc_html__( 'For a total from %s.', 'smt-toolkit' ), esc_html( $amount ) );
		} else {
			$quantity = max( 1, (int) round( $threshold['value'] ) );

			/* translators: %d: minimum product quantity */
			$requirement = sprintf( esc_html__( 'At least %d pcs.', 'smt-toolkit' ), $quantity );
		}

		return $items_sentence . ' <strong>' . $requirement . '</strong>';
	}

	protected static function describe_conditions_intersection_html( array $conditions ): string {
		$parts = [];
		foreach ( array_values( $conditions ) as $index => $condition ) {
			$parts[] = self::describe_condition_html( $condition, 0 === $index );
		}
		$parts = array_values( array_filter( $parts ) );

		if ( empty( $parts ) ) {
			return '';
		}

		return implode( ' <em>' . esc_html__( 'with', 'smt-toolkit' ) . '</em> ', $parts );
	}

	protected static function describe_condition( array $condition ): string {
		$values  = json_decode( $condition['values_json'] ?? '[]', true );
		$labels  = is_array( $values ) ? array_column( $values, 'label' ) : [];
		$qty_min = (int) ( $condition['quantity_min'] ?? 1 );
		$match   = $condition['match_type'] ?? 'any';

		$names = implode( ', ', $labels );
		if ( $match === 'all' ) return $names;
		if ( $qty_min > 1 ) {
			/* translators: 1: qty, 2: names */
			return sprintf( __( '%1$d× %2$s', 'smt-toolkit' ), $qty_min, $names );
		}
		return $names;
	}

	protected static function describe_reward( array $reward ): string {
		$values       = json_decode( $reward['values_json'] ?? '[]', true );
		$labels       = is_array( $values ) ? array_column( $values, 'label' ) : [];
		$discount_pct = max( 0.0, min( 100.0, (float) ( $reward['discount_percent'] ?? 100 ) ) );
		$names        = implode( ', ', $labels );

		if ( $discount_pct >= 100 ) {
			/* translators: %s: product name(s) */
			return sprintf( __( '%s for free', 'smt-toolkit' ), $names );
		}
		/* translators: 1: product name(s), 2: discount percentage value */
		return sprintf( __( '%1$s at %2$s%% off', 'smt-toolkit' ), $names, number_format_i18n( $discount_pct ) );
	}

	protected static function clean_item_name( array $v ): string {
		if ( ! empty( $v['name'] ) ) {
			return $v['name'];
		}
		$label = $v['label'] ?? '';
		// Strip "(#12345)" suffix
		$label = preg_replace( '/\s*\(#\d+\)\s*$/', '', $label );
		// Strip "[SKU]" suffix
		$label = preg_replace( '/\s*\[[^\]]+\]\s*$/', '', $label );
		return trim( $label );
	}

	protected static function describe_condition_html( array $condition, bool $include_prefix = true ): string {
		$type    = $condition['condition_type'] ?? 'product';
		$match   = $condition['match_type']     ?? 'any';
		$values  = json_decode( $condition['values_json'] ?? '[]', true );
		if ( ! is_array( $values ) || empty( $values ) ) return '';

		$parts = [];
		foreach ( $values as $v ) {
			$name = self::clean_item_name( $v );
			if ( $type === 'product' ) {
				$url = get_permalink( (int) $v['id'] );
				$parts[] = $url
					? '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>'
					: esc_html( $name );
			} elseif ( $type === 'category' ) {
				$term_url = get_term_link( (int) $v['id'], 'product_cat' );
				$parts[]  = ( ! is_wp_error( $term_url ) && $term_url )
					? '<a href="' . esc_url( $term_url ) . '">' . esc_html( $name ) . '</a>'
					: esc_html( $name );
			} elseif ( $type === 'attribute' ) {
				// id is stored as "taxonomy:term_id", e.g. "pa_color:5"
				$parts_id  = explode( ':', (string) ( $v['id'] ?? '' ), 2 );
				$taxonomy  = $parts_id[0] ?? '';
				$term_id   = isset( $parts_id[1] ) ? (int) $parts_id[1] : 0;
				$term_url  = $term_id && $taxonomy ? get_term_link( $term_id, $taxonomy ) : '';
				$parts[] = ( $term_url && ! is_wp_error( $term_url ) )
					? '<a href="' . esc_url( $term_url ) . '">' . esc_html( $name ) . '</a>'
					: esc_html( $name );
			} else {
				$parts[] = esc_html( $name );
			}
		}

		$names = implode( ', ', $parts );

		// Prefix with "Any of" / "All of" for category & attribute conditions (always),
		// and for product conditions when there are multiple items.
		$needs_prefix = ( $type === 'category' || $type === 'attribute' )
			|| ( $type === 'product' && count( $values ) > 1 );

		if ( $include_prefix && $needs_prefix ) {
			$prefix = $match === 'all'
				? '<em>' . esc_html__( 'All of', 'smt-toolkit' ) . '</em> '
				: '<em>' . esc_html__( 'Any of', 'smt-toolkit' ) . '</em> ';
			$names = $prefix . $names;
		}

		return $names;
	}

	protected static function describe_reward_html( array $reward ): string {
		$type         = $reward['reward_type']      ?? 'product';
		$discount_pct = max( 0.0, min( 100.0, (float) ( $reward['discount_percent'] ?? 100 ) ) );
		$values       = json_decode( $reward['values_json'] ?? '[]', true );
		if ( ! is_array( $values ) ) $values = [];

		$parts = [];
		foreach ( $values as $v ) {
			$name = self::clean_item_name( $v );
			if ( $type === 'product' ) {
				$url     = get_permalink( (int) $v['id'] );
				$parts[] = $url
					? '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>'
					: esc_html( $name );
			} elseif ( $type === 'category_discount' ) {
				$term_url = get_term_link( (int) $v['id'], 'product_cat' );
				$parts[]  = ( ! is_wp_error( $term_url ) && $term_url )
					? '<a href="' . esc_url( $term_url ) . '">' . esc_html( $name ) . '</a>'
					: esc_html( $name );
			} else {
				$parts[] = esc_html( $name );
			}
		}

		$names = implode( ', ', $parts );

		if ( $discount_pct >= 100 ) {
			/* translators: %s: linked product name(s) */
			return sprintf( esc_html__( '%s for free', 'smt-toolkit' ), $names );
		}
		return sprintf(
			/* translators: 1: linked product name(s), 2: discount percent */
			esc_html__( '%1$s at %2$s%% off', 'smt-toolkit' ),
			$names,
			number_format_i18n( $discount_pct )
		);
	}

	public static function collect_promo_badge( array $badges, WC_Product $product ): array {
		$product_id = (int) $product->get_id();

		if ( is_product() ) {
			// Single product - check parent + all variations
			$badge_html = '';
			foreach ( self::get_product_id_family( $product_id ) as $pid ) {
				$badge_html = self::build_promo_badge_html( $pid );
				if ( $badge_html ) break;
			}
		} else {
			$badge_html = self::build_promo_badge_html( $product_id );
		}

		if ( $badge_html ) {
			$badges[] = $badge_html;
		}

		return $badges;
	}

	protected static function build_promo_badge_html( int $pid ): string {
		if ( isset( self::$badge_html_by_pid[ $pid ] ) ) {
			return self::$badge_html_by_pid[ $pid ];
		}

		$badge = self::get_badge();
		if ( empty( $badge['text'] ) && empty( $badge['use_svg'] ) ) {
			return self::$badge_html_by_pid[ $pid ] = '';
		}

		$profiles = self::get_all_profiles();
		if ( empty( $profiles ) ) {
			return self::$badge_html_by_pid[ $pid ] = '';
		}

		foreach ( $profiles as $profile ) {
			$conditions = self::get_profile_conditions( (int) $profile['id'] );
			if ( ! empty( $conditions ) && self::product_in_any_condition( $pid, $conditions ) ) {
				return self::$badge_html_by_pid[ $pid ] = self::render_badge_span( $badge );
			}
			$rewards = self::get_profile_rewards( (int) $profile['id'] );
			if ( ! empty( $rewards ) && self::product_in_any_reward( $pid, $rewards ) ) {
				return self::$badge_html_by_pid[ $pid ] = self::render_badge_span( $badge );
			}
		}
		return self::$badge_html_by_pid[ $pid ] = '';
	}

	protected static function render_badge_span( array $badge ): string {
		if ( ! empty( $badge['use_svg'] ) ) {
			return '<span class="smt-badge smt-promo-badge smt-svg-badge"></span>';
		}

		$style = sprintf(
			'color:%s;background:%s;',
			esc_attr( $badge['text_color'] ),
			esc_attr( $badge['bg_color'] )
		);
		return '<span class="smt-badge smt-promo-badge" style="' . $style . '">' . esc_html( $badge['text'] ) . '</span>';
	}
}
