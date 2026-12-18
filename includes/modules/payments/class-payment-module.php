<?php
defined('ABSPATH') || exit;

/** Lazy gateway loading, including callbacks and cron with no checkout session. */
abstract class SMTTOOL_Payment_Module {
    protected string $provider;

    public function gateway() {
        require_once __DIR__ . '/class-payment-gateway.php';
        require_once __DIR__ . '/../' . $this->provider . '/class-' . $this->provider . '-gateway.php';
        $class = 'SMTTOOL_' . ucfirst($this->provider) . '_Gateway';
        return new $class();
    }

    public function init(): void {
        require_once __DIR__ . '/class-payment-admin.php';
        new SMTTOOL_Payment_Admin($this, $this->provider);
        add_filter('woocommerce_payment_gateways', function ($gateways) {
            $gateways[] = $this->gateway();
            return $gateways;
        });
        add_action('woocommerce_api_smttool_' . $this->provider, function () {
            $gateway = $this->gateway();
            try {
                $gateway->callback();
                status_header(200);
                echo 'OK';
            } catch (Throwable $e) {
                // A transient failure must be retried by the provider. Never expose payloads/keys.
                $code = $e->getCode() === 400 ? 400 : 503;
                status_header($code);
                echo $code === 400 ? 'Invalid notification' : 'Retry later';
            }
            exit;
        });
        add_action('smttool_' . $this->provider . '_reconcile', function ($order_id, $reference, $round) {
            $this->gateway()->reconcile((int) $order_id, (string) $reference, (int) $round);
        }, 10, 3);
        add_action('woocommerce_receipt_smttool_' . $this->provider, function ($order_id) {
            $this->gateway()->receipt((int) $order_id);
        });
        add_action('woocommerce_update_options_payment_gateways_smttool_' . $this->provider, function () {
            $this->gateway()->process_admin_options();
        });
        add_action('woocommerce_order_action_smttool_check_' . $this->provider, function ($order) {
            $this->gateway()->reconcile($order->get_id(), (string) $order->get_meta('_smttool_payment_reference'), 0, true);
        });
        add_filter('woocommerce_order_actions', function ($actions, $order) {
            if ($order && $order->get_payment_method() === 'smttool_' . $this->provider) {
                $actions['smttool_check_' . $this->provider] = __('Перевірити оплату в банку (SMT)', 'smt-toolkit');
            }
            return $actions;
        }, 10, 2);
        add_filter('woocommerce_payment_complete_order_status', function ($status, $id, $order) {
            return $order && $order->get_payment_method() === 'smttool_' . $this->provider ? 'processing' : $status;
        }, 20, 3);
        add_filter('woocommerce_valid_order_statuses_for_payment', function ($statuses, $order) {
            if ($order && $order->get_payment_method() === 'smttool_' . $this->provider && !$order->get_date_paid()) {
                $statuses[] = 'on-hold';
            }
            return array_unique($statuses);
        }, 10, 2);
        add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
            require_once __DIR__ . '/class-payment-blocks.php';
            $registry->register(new SMTTOOL_Payment_Blocks($this->provider));
        });
    }

    public function render_admin(): void {
        if (!current_user_can(SMTTOOL_CAPABILITY)) return;
        $gateway = $this->gateway();
        echo '<div class="smt-card"><h3>' . esc_html($gateway->method_title) . '</h3><p>';
        esc_html_e('Ключі, назва способу оплати та статус невдалої оплати налаштовуються у WooCommerce → Налаштування → Платежі.', 'smt-toolkit');
        echo '</p><p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=' . $gateway->id)) . '">';
        esc_html_e('Налаштувати оплату', 'smt-toolkit');
        echo '</a></p><p>';
        esc_html_e('Перед переходом завершіть очікувані платежі старого плагіна, вимкніть його та введіть ключі тут. Автоматичного перенесення незавершених платежів немає.', 'smt-toolkit');
        echo '</p><p>';
        esc_html_e('Успішна оплата переводить замовлення в обробку. У замовленні доступні банківські операції: повернення за підтвердженою дією менеджера, квитанція та закриття неоплаченого рахунку. Зміна статусу замовлення не запускає повернення.', 'smt-toolkit');
        echo '</p></div>';
    }
}
