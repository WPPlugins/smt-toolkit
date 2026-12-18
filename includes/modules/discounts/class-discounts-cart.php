<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Discounts_Cart {

    public static function init() {

        if ( SMTTOOL_Data_Provider::get_option( 'smttool_discounts_disable_coupons' ) ) {
			add_filter('woocommerce_coupon_is_valid_for_product', [__CLASS__, 'disable_coupon_for_discounted_products'], 10, 4);
		}

		if ( ! SMTTOOL_Data_Provider::get_option( 'smttool_discounts_show_savings' ) ) {
            return;
        }

		add_action('woocommerce_before_calculate_totals', [SMTTOOL_Discounts_Cart::class, 'prepare_cart_discounts'], 20);

        // cart + minicart
        add_filter('woocommerce_cart_item_price',    [__CLASS__, 'filter_cart_item_price'],    10, 3);
        add_filter('woocommerce_cart_item_subtotal', [__CLASS__, 'filter_cart_item_subtotal'], 10, 3);
		add_filter('woocommerce_widget_cart_item_quantity', [__CLASS__, 'filter_mini_cart_price'], 10, 3);

        // cart + checkout (classic shortcode checkout and cart)
        add_action('woocommerce_cart_totals_after_order_total',    [__CLASS__, 'render_cart_saving_row']);
        add_action('woocommerce_review_order_after_order_total',   [__CLASS__, 'render_cart_saving_row']);

        // order
        add_action('woocommerce_checkout_create_order', [__CLASS__, 'store_order_savings'], 20, 2);

        // email
        add_filter('woocommerce_get_order_item_totals', [__CLASS__, 'add_order_saving_total'], 10, 3);

    }

    public static function prepare_cart_discounts($cart) {

		if (is_admin() && !defined('DOING_AJAX')) return;

		foreach ($cart->get_cart() as $key => $cart_item) {

			// Skip items that are promo rewards - they are already priced by SMTTOOL_Discounts_Promo
			if ( ! empty( $cart_item['smttool_promo_reward'] ) ) {
				continue;
			}

			if (empty($cart_item['data']) || !is_a($cart_item['data'], 'WC_Product')) {
				continue;
			}

			$product = $cart_item['data'];
			$pid     = $product->get_id();

			$profile_id = (int) get_post_meta(
				$pid,
				SMTTOOL_Discounts_Module::META_ACTIVE_PROFILE,
				true
			);

			if (!$profile_id) {
				unset($cart->cart_contents[$key]['smttool_discount']);
				continue;
			}

			$qty     = max(1, (int) ($cart_item['quantity'] ?? 1));
			$regular = (float) $product->get_regular_price();
			$price   = (float) $product->get_price();

			if (!$regular || $price >= $regular) {
				unset($cart->cart_contents[$key]['smttool_discount']);
				continue;
			}

			$hash = md5($profile_id . '|' . $regular . '|' . $price . '|' . $qty);

			if (!empty($cart_item['smttool_discount']['hash'])
				&& $cart_item['smttool_discount']['hash'] === $hash
			) {
				continue;
			}

			$cart->cart_contents[$key]['smttool_discount'] = [
				'hash'            => $hash,
				'profile_id'      => $profile_id,
				'regular_price'   => $regular,
				'discount_price'  => $price,
				'qty'             => $qty,
				'regular_total'   => $regular * $qty,
				'discount_total'  => $price * $qty,
				'saving'          => ($regular - $price) * $qty,
			];
		}
	}

	/**
	 * Price column - show regular_price so the customer sees the original
	 * list price; the Subtotal column carries the strikethrough. Applied ONLY
	 * to items discounted by this module (discount profile or promo reward) —
	 * a product on a plain WooCommerce sale must keep WC's own price display,
	 * otherwise the column shows a higher price than the subtotal charges
	 * with no strikethrough to explain it.
	 */
	public static function filter_cart_item_price( string $price_html, array $cart_item, string $cart_item_key ): string {
		if ( empty( $cart_item['smttool_discount'] ) && empty( $cart_item['smttool_promo_reward'] ) ) {
			return $price_html;
		}
		$product = $cart_item['data'] ?? null;
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
			return $price_html;
		}
		$regular = (float) $product->get_regular_price();
		if ( $regular <= 0 ) {
			return $price_html;
		}
		return wc_price( $regular );
	}

	/**
	 * Subtotal column - show strikethrough regular total + actual total when
	 * a discount-profile or promo discount is active on the item.
	 *
	 * Note: User Level discount is now a cart-level fee, not a per-item price
	 * change, so it does NOT appear here - it has its own fee row in totals.
	 */
    public static function filter_cart_item_subtotal( string $subtotal_html, array $cart_item, string $cart_item_key ): string {

		// --- Case 1: discount-profile item (pre-calculated by prepare_cart_discounts) ---
		if ( ! empty( $cart_item['smttool_discount'] ) ) {
			$d = $cart_item['smttool_discount'];
			if ( $d['saving'] <= 0 ) {
				return $subtotal_html;
			}
			return sprintf(
				'<div class="smt-cart-price">
					<del class="smt-cart-regular">%s</del>
					<ins class="smt-cart-discounted">%s</ins>
				</div>',
				wc_price( $d['regular_total'] ),
				wc_price( $d['discount_total'] )
			);
		}

		// --- Case 2: promo reward/discounted item ---
		if ( ! empty( $cart_item['smttool_promo_reward'] ) ) {
			$product = $cart_item['data'] ?? null;
			if ( $product && is_a( $product, 'WC_Product' ) ) {
				$regular = (float) $product->get_regular_price();
				$actual  = (float) $product->get_price();
				$qty     = (int) ( $cart_item['quantity'] ?? 1 );
				if ( $regular > 0 && $actual < $regular ) {
					return sprintf(
						'<div class="smt-cart-price">
							<del class="smt-cart-regular">%s</del>
							<ins class="smt-cart-discounted">%s</ins>
						</div>',
						wc_price( $regular * $qty ),
						wc_price( $actual  * $qty )
					);
				}
			}
		}

		return $subtotal_html;
	}

	public static function filter_mini_cart_price($html, $cart_item) {

		if (empty($cart_item['smttool_discount'])) {
			return $html;
		}

		$d = $cart_item['smttool_discount'];

		return sprintf(
			'%d &times; <del>%s</del> <ins>%s</ins>',
			$d['qty'],
			wc_price($d['regular_price']),
			wc_price($d['discount_price'])
		);
	}

    /**
	 * Total discount saving across all items (discount-profile + promo).
	 * Does NOT include the User Level fee - that is added separately in
	 * render_cart_saving_row() and store_order_savings() so it can be read
	 * from the WC session at the correct point in the request lifecycle.
     */
    protected static function get_cart_total_saving(): float {

		if ( ! WC()->cart ) return 0.0;

		$saving = 0.0;

		foreach ( WC()->cart->get_cart() as $cart_item ) {

			// Discount-profile savings (pre-calculated by prepare_cart_discounts)
			if ( ! empty( $cart_item['smttool_discount']['saving'] ) ) {
				$saving += (float) $cart_item['smttool_discount']['saving'];
				continue;
			}

			// Promo savings (regular vs promo-set price)
			if ( ! empty( $cart_item['smttool_promo_reward'] ) ) {
				$product = $cart_item['data'] ?? null;
				if ( $product && is_a( $product, 'WC_Product' ) ) {
					$regular = (float) $product->get_regular_price();
					$actual  = (float) $product->get_price();
					$qty     = (int) ( $cart_item['quantity'] ?? 1 );
					if ( $regular > $actual ) {
						$saving += ( $regular - $actual ) * $qty;
					}
				}
			}
		}

		return $saving;
	}

    /**
     * "You saved X" row - discount/promo savings + User Level discount fee.
     */
    public static function render_cart_saving_row(): void {

		$saving = self::get_cart_total_saving();

		// Add User Level fee (set in session by SMTTOOL_Discounts_User_Levels::apply_level_fee)
		$ul_fee = 0.0;
		if ( function_exists( 'WC' ) && WC()->session ) {
			$ul_fee = (float) WC()->session->get( 'smttool_ul_fee', 0 );
		}

		$total_saving = $saving + $ul_fee;
		if ( $total_saving <= 0.0 ) {
            return;
        }

        ?>
        <tr class="smt-discount-saving-total">
            <th><?php esc_html_e('You saved', 'smt-toolkit'); ?></th>
            <td data-title="<?php esc_attr_e('You saved', 'smt-toolkit'); ?>">
                <?php echo wp_kses_post( wc_price( $total_saving ) ); ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Persist total saving to order meta (discount/promo savings + UL fee).
     */
    public static function store_order_savings( \WC_Order $order, array $data ): void {

        if ( ! WC()->cart ) {
            return;
        }

		$saving = self::get_cart_total_saving();

		// Include User Level fee written to session by apply_level_fee (priority 5).
		// By the time this hook (priority 20) fires, the session key is set.
		$ul_fee = 0.0;
		if ( WC()->session ) {
			$ul_fee = (float) WC()->session->get( 'smttool_ul_fee', 0 );
		}

		$total = $saving + $ul_fee;
        if ( $total <= 0.0 ) {
            return;
        }

        $order->update_meta_data(
            '_smttool_discounts_saving_total',
            wc_format_decimal( $total, wc_get_price_decimals() )
        );
    }

    /**
     * save in front + email
     */
    public static function add_order_saving_total($totals, $order, $tax_display) {

        $saving = (float) $order->get_meta('_smttool_discounts_saving_total');
        if ($saving <= 0) {
            return $totals;
        }

        $new = [];

        foreach ($totals as $key => $row) {
            $new[$key] = $row;

            if ($key === 'order_total') {
                $new['smttool_discounts_saving'] = [
                    'label' => __('You saved', 'smt-toolkit'),
                    'value' => wc_price($saving),
                ];
            }
        }

        return $new;
    }

    /**
     * disable_coupons
     */
    public static function disable_coupon_for_discounted_products($valid, $product, $coupon, $values) {

		if (!$valid) {
			return $valid;
		}

		$profile_id = get_post_meta(
			$product->get_id(),
			SMTTOOL_Discounts_Module::META_ACTIVE_PROFILE,
			true
		);

		if (!$profile_id) {
			return $valid;
		}

		return false;
	}
}
