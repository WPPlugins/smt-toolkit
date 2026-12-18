<?php
defined('ABSPATH') || exit;

final class SMTTOOL_Payment_Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
    public function __construct(string $provider) { $this->name = 'smttool_' . $provider; }
    public function initialize() { $this->settings = get_option('woocommerce_' . $this->name . '_settings', []); }
    public function is_active() {
        $gateways = WC()->payment_gateways()->payment_gateways();
        return isset($gateways[$this->name]) && $gateways[$this->name]->is_available();
    }
    public function get_payment_method_script_handles() {
        SMTTOOL_Assets::inline('smttool-payment-blocks', SMTTOOL_Assets::PAYMENT_BLOCKS,
            ['wc-blocks-registry','wc-settings','wp-element','wp-html-entities']);
        return ['smttool-payment-blocks'];
    }
    public function get_payment_method_data() {
        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway = $gateways[$this->name] ?? null;
        return ['title'=>$gateway ? wp_strip_all_tags($gateway->get_title()) : $this->name,
            'description'=>$gateway ? wp_strip_all_tags($gateway->get_description()) : '', 'supports'=>['products']];
    }
}
