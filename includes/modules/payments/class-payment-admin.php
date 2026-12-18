<?php
defined('ABSPATH') || exit;

final class SMTTOOL_Payment_Admin {
    private $module;
    private string $provider;

    public function __construct($module, string $provider) {
        $this->module = $module;
        $this->provider = $provider;
        add_action('add_meta_boxes', [$this, 'register_box'], 30, 2);
        add_action('wp_ajax_smttool_payment_' . $provider, [$this, 'handle']);
    }

    public function register_box($screen, $object): void {
        if (!in_array($screen, ['shop_order', 'woocommerce_page_wc-orders'], true)) return;
        $order = $object instanceof WC_Order ? $object : ($object instanceof WP_Post ? wc_get_order($object->ID) : false);
        if (!$order || $order->get_payment_method() !== 'smttool_' . $this->provider
            || !current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order', $order->get_id())) return;
        // Order actions use side/high; registering afterwards places this box beneath them.
        add_meta_box('smttool-bank-operations', __('Банківські операції (SMT)', 'smt-toolkit'), [$this, 'render'], $screen, 'side', 'high');
        wp_enqueue_style('smttool-payment-admin', SMTTOOL_URL . 'includes/modules/payments/assets/admin.css', [], SMTTOOL_VERSION);
        wp_enqueue_script('smttool-payment-admin', SMTTOOL_URL . 'includes/modules/payments/assets/admin.js', [], SMTTOOL_VERSION, true);
    }

    public function render($order): void {
        if ($order instanceof WP_Post) $order = wc_get_order($order->ID);
        if (!$order instanceof WC_Order) return;
        if ($order->get_payment_method() !== 'smttool_' . $this->provider || !current_user_can('manage_woocommerce')
            || !current_user_can('edit_shop_order', $order->get_id())) return;
        wp_enqueue_script('smttool-payment-admin', SMTTOOL_URL . 'includes/modules/payments/assets/admin.js', [], SMTTOOL_VERSION, true);
        echo '<div class="smttool-payment-operations" data-provider="' . esc_attr($this->provider) . '" data-order="' . esc_attr($order->get_id())
            . '" data-nonce="' . esc_attr(wp_create_nonce('smttool_payment_' . $this->provider . '_' . $order->get_id()))
            . '" data-request="' . esc_attr(wp_generate_uuid4()) . '" data-network-error="'
            . esc_attr__('Зв’язок перервано. Перевірте стан операції перед повторною дією.', 'smt-toolkit') . '">';
        echo '<details class="smttool-payment-help"><summary>' . esc_html__('Перед виконанням операції', 'smt-toolkit') . '</summary><p>' . esc_html__('Спочатку збережіть зміни замовлення. Дії виконуються лише після вашого підтвердження. Повернення тут — за сумою, без автоматичного повернення товарів на склад.', 'smt-toolkit') . '</p></details>';
        if ($order->get_date_paid()) {
            echo '<section class="smttool-payment-section"><h4>' . esc_html__('Квитанція', 'smt-toolkit') . '</h4>';
            $this->button('receipt', $this->provider === 'monopay' ? __('Завантажити квитанцію PDF', 'smt-toolkit') : __('Надіслати квитанцію мені', 'smt-toolkit'),
                $this->provider === 'liqpay' ? __('Надіслати квитанцію на email вашого профілю менеджера?', 'smt-toolkit') : '');
            echo '</section><section class="smttool-payment-section"><h4>' . esc_html__('Повернення коштів', 'smt-toolkit') . '</h4>';
            echo '<p><label>' . esc_html__('Сума повернення', 'smt-toolkit') . ' (' . esc_html($order->get_currency()) . ')<br>';
            echo '<input type="text" inputmode="decimal" class="smttool-refund-amount" placeholder="0.00"></label></p>';
            echo '<p><label>' . esc_html__('Причина повернення', 'smt-toolkit') . '<br><input type="text" maxlength="200" class="smttool-refund-reason"></label></p>';
            $this->button('refund', __('Повернути кошти через банк', 'smt-toolkit'), __('Підтверджуєте реальне повернення зазначеної суми клієнту?', 'smt-toolkit'));
            $this->button('check_refunds', __('Перевірити повернення', 'smt-toolkit'));
            $labels = ['pending'=>__('Очікує підтвердження банку', 'smt-toolkit'), 'confirmed'=>__('Підтверджено; очікує запису у WooCommerce', 'smt-toolkit'),
                'recorded'=>__('Повернення зареєстровано', 'smt-toolkit'), 'failed'=>__('Банк відхилив', 'smt-toolkit')];
            foreach ((array) ($order->get_meta('_smttool_refunds') ?: []) as $key=>$refund) {
                echo '<p><code>' . esc_html($key) . '</code><br>' . esc_html(number_format($refund['amount'] / 100, 2, '.', '') . ' ' . $refund['currency'])
                    . ' — ' . esc_html($labels[$refund['status']] ?? $refund['status']) . '</p>';
                if ($refund['status'] === 'pending') {
                    echo '<p>' . esc_html__('Якщо API не підтверджує результат, звірте точну суму у кабінеті банку. Не створюйте повторне повернення.', 'smt-toolkit') . '</p>';
                    echo '<div class="smttool-bank-confirmation" data-refund="' . esc_attr($key) . '"><label>'
                        . esc_html__('Номер / підтвердження виконаного повернення у банку', 'smt-toolkit')
                        . '<input type="text" class="smttool-refund-evidence" maxlength="200"></label>';
                    $this->button('confirm_refund', __('Зареєструвати підтверджене банком повернення', 'smt-toolkit'),
                        __('Ви перевірили в банку, що саме ця сума вже повернена? Дія лише створить обліковий запис WooCommerce, без повторного переказу.', 'smt-toolkit'));
                    $this->button('reject_refund', __('Зафіксувати підтверджену відмову банку', 'smt-toolkit'),
                        __('Банк підтвердив, що повернення остаточно відхилене, не виконане та не перебуває в черзі? Ця дія дозволить створити новий запит.', 'smt-toolkit'));
                    echo '</div>';
                }
            }
            echo '</section>';
        } else {
            $this->button('close', __('Закрити старий неоплачений рахунок', 'smt-toolkit'), __('Закрити поточну неоплачену спробу? Для LiqPay вже відкрита форма банку може залишатися дійсною до завершення строку.', 'smt-toolkit'));
        }
        echo '<p class="smttool-payment-result" role="status" aria-live="polite"></p></div>';
    }

    private function button(string $command, string $label, string $confirmation = ''): void {
        echo '<p><button type="button" class="button smttool-bank-action" data-command="' . esc_attr($command)
            . '" data-confirm="' . esc_attr($confirmation) . '">' . esc_html($label) . '</button></p>';
    }

    public function handle(): void {
        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') wp_send_json_error(['message'=>'Method not allowed'], 405);
        $id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        check_ajax_referer('smttool_payment_' . $this->provider . '_' . $id, 'nonce');
        if (!current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order', $id)) wp_send_json_error(['message'=>'Forbidden'], 403);
        $input = [];
        foreach (['command','amount','reason','request_id','evidence','confirmed'] as $field) {
            $input[$field] = isset($_POST[$field]) && is_string($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';
        }
        if (!in_array($input['command'], ['refund','receipt','close','check_refunds','confirm_refund','reject_refund'], true)) wp_send_json_error(['message'=>'Invalid command'], 400);
        if (in_array($input['command'], ['refund','close','confirm_refund','reject_refund','receipt'], true) && $input['confirmed'] !== '1') wp_send_json_error(['message'=>'Confirmation required'], 400);
        $input['amount'] = str_replace(',', '.', trim($input['amount']));
        $input['reason'] = mb_substr($input['reason'], 0, 200);
        $input['evidence'] = mb_substr($input['evidence'], 0, 200);
        try {
            $result = $this->module->gateway()->manager_operation($id, $input['command'], $input);
            wp_send_json_success($result);
        } catch (Throwable $e) {
            wp_send_json_error(['message'=>__('Операцію не завершено. Перевірте нотатки та стан у банку перед повторною дією.', 'smt-toolkit')], 409);
        }
    }
}
