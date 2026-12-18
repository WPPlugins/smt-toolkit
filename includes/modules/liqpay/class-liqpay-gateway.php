<?php
defined('ABSPATH') || exit;

final class SMTTOOL_Liqpay_Gateway extends SMTTOOL_Payment_Gateway {
    protected string $provider = 'liqpay';

    protected function credential_fields(): array {
        return [
            'public_key'=>['title'=>__('Public key', 'smt-toolkit'), 'type'=>'text', 'default'=>''],
            'private_key'=>['title'=>__('Private key', 'smt-toolkit'), 'type'=>'password', 'default'=>''],
            'api_version'=>['title'=>__('Версія API LiqPay', 'smt-toolkit'), 'type'=>'select', 'default'=>'7',
                'options'=>['7'=>'7 (SHA3-256)', '3'=>'3 (SHA-1, legacy)'],
                'description'=>__('Версія 7 відповідає актуальній документації; версія 3 — для сумісності з чинною інтеграцією. Не змінюйте версію до завершення відкритих оплат.', 'smt-toolkit')],
        ];
    }

    protected function credentials_ready(): bool {
        return trim((string) $this->get_option('public_key')) !== '' && trim((string) $this->get_option('private_key')) !== '';
    }

    private function version(): int {
        return $this->get_option('api_version', '7') === '3' ? 3 : 7;
    }

    public static function signature(string $data, string $key, int $version): string {
        return base64_encode(hash($version === 7 ? 'sha3-256' : 'sha1', $key . $data . $key, true));
    }

    private function signed(array $payload): array {
        $payload['public_key'] = trim((string) $this->get_option('public_key'));
        $data = base64_encode(wp_json_encode($payload));
        return ['data'=>$data, 'signature'=>self::signature($data, trim((string) $this->get_option('private_key')), (int) $payload['version'])];
    }

    protected function create_payment($order, string $reference): array {
        return ['version'=>$this->version(), 'url'=>$order->get_checkout_payment_url(true)];
    }

    protected function send_refund(array $attempt, array $refund): string {
        $data = $this->http('https://www.liqpay.ua/api/request', ['method'=>'POST', 'body'=>$this->signed([
            'version'=>$attempt['version'], 'action'=>'refund', 'order_id'=>$attempt['reference'], 'amount'=>$this->decimal_amount($refund['amount']),
        ])]);
        if (($data['result'] ?? '') === 'error') return 'failed';
        // An accepted request funded by future receipts is not completed yet.
        if (($data['result'] ?? '') === 'ok' && ($data['status'] ?? '') === 'reversed'
            && isset($data['wait_amount']) && in_array($data['wait_amount'], [false, 'false', 0, '0'], true)
            && (string) ($data['payment_id'] ?? '') === $refund['transaction']) return 'confirmed';
        return 'pending';
    }

    protected function fetch_receipt(array $attempt, string $email): array {
        if (!is_email($email)) throw new RuntimeException(esc_html__('У вашому профілі немає коректного email для квитанції.', 'smt-toolkit'));
        $data = $this->http('https://www.liqpay.ua/api/request', ['method'=>'POST', 'body'=>$this->signed([
            'version'=>$attempt['version'], 'action'=>'ticket', 'order_id'=>$attempt['reference'], 'email'=>$email, 'language'=>'uk',
        ])]);
        if (($data['result'] ?? '') !== 'ok') throw new RuntimeException('Receipt request failed');
        return ['message'=>__('LiqPay прийняв запит на надсилання квитанції на email вашого профілю. Клієнту квитанція не надсилається.', 'smt-toolkit')];
    }

    protected function close_invoice(array $attempt): bool {
        // invoice_cancel applies to invoice_send, NOT the signed checkout form used here.
        // Keep replacement payments blocked until bank status/expiry proves the old attempt inactive.
        return false;
    }

    protected function remote_status(array $attempt): array {
        $data = $this->http('https://www.liqpay.ua/api/request', [
            'method'=>'POST', 'body'=>$this->signed(['version'=>$attempt['version'], 'action'=>'status', 'order_id'=>$attempt['reference']]),
        ]);
        // A never-submitted checkout form has no bank transaction yet.
        if (($data['err_code'] ?? '') === 'payment_not_found') {
            return ['reference'=>$attempt['reference'], 'amount'=>$attempt['amount'], 'currency'=>$attempt['currency'], 'status'=>time() > $attempt['created'] + DAY_IN_SECONDS ? 'expired' : 'created', 'transaction'=>''];
        }
        if (($data['public_key'] ?? '') !== trim((string) $this->get_option('public_key'))
            || !is_string($data['status'] ?? null) || !isset($data['amount'], $data['currency'], $data['order_id'])) {
            throw new RuntimeException('Invalid status response');
        }
        // Test payments must never fulfil a real order.
        if ($data['status'] === 'sandbox') throw new RuntimeException('Sandbox is not a live payment', 400);
        return ['reference'=>$data['order_id'], 'amount'=>self::minor_units($data['amount']), 'currency'=>$data['currency'],
            'status'=>$data['status'], 'transaction'=>is_scalar($data['payment_id'] ?? null) ? (string) $data['payment_id'] : ''];
    }

    public function receipt(int $order_id): void {
        $order = wc_get_order($order_id);
        // WC's order-pay page checks ownership/key as well. Repeat the key check for direct template calls.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce order key authorizes this read-only payment form.
        $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        if (!$order || !hash_equals($order->get_order_key(), $key) || $order->get_payment_method() !== $this->id
            || $order->is_paid() || !$order->has_status(['pending','failed','on-hold']) || !$this->is_available()) return;
        $attempts = (array) ($order->get_meta(self::META) ?: []);
        $reference = (string) $order->get_meta('_smttool_payment_reference');
        $attempt = $attempts[$reference] ?? null;
        if (!$attempt || !empty($attempt['closing']) || !empty($attempt['closed'])
            || time() >= $attempt['created'] + DAY_IN_SECONDS
            || $attempt['amount'] !== self::minor_units($order->get_total()) || $attempt['currency'] !== $order->get_currency()) return;
        $payload = $this->signed([
            'version'=>$attempt['version'], 'action'=>'pay', 'order_id'=>$reference,
            'amount'=>number_format($attempt['amount'] / 100, 2, '.', ''), 'currency'=>$attempt['currency'],
            'description'=>'Order ' . $order->get_order_number(), 'language'=>'uk',
            'result_url'=>$this->get_return_url($order), 'server_url'=>$this->callback_url(),
            'expired_date'=>gmdate('Y-m-d H:i:s', $attempt['created'] + DAY_IN_SECONDS),
            'paytypes'=>'card,privat24,apay,gpay',
        ]);
        echo '<form id="smttool-liqpay-form" method="post" action="https://www.liqpay.ua/api/3/checkout" accept-charset="utf-8">';
        foreach ($payload as $name => $value) echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        echo '<button type="submit" class="button alt">' . esc_html__('Перейти до LiqPay', 'smt-toolkit') . '</button></form>';
        SMTTOOL_Assets::inline('smttool-liqpay-redirect', SMTTOOL_Assets::LIQPAY_REDIRECT);
        wp_enqueue_script('smttool-liqpay-redirect');
    }

    public function callback(): void {
        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST' || !$this->credentials_ready()) throw new RuntimeException('Invalid method', 400);
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Bank callback authenticated by its signature; preserve exact signed bytes.
        $data = isset($_POST['data']) && is_string($_POST['data']) ? wp_unslash($_POST['data']) : '';
        $signature = isset($_POST['signature']) && is_string($_POST['signature']) ? wp_unslash($_POST['signature']) : '';
        // phpcs:enable
        if ($data === '' || strlen($data) > 262144 || strlen($signature) > 128) throw new RuntimeException('Invalid body', 400);
        $decoded = json_decode((string) base64_decode($data, true), true);
        if (!is_array($decoded) || !in_array((int) ($decoded['version'] ?? 0), [3,7], true)) throw new RuntimeException('Invalid version', 400);
        $expected = self::signature($data, trim((string) $this->get_option('private_key')), (int) $decoded['version']);
        if (!hash_equals($expected, $signature) || ($decoded['public_key'] ?? '') !== trim((string) $this->get_option('public_key'))
            || !is_string($decoded['order_id'] ?? null)) throw new RuntimeException('Signature mismatch', 400);
        $this->handle_notification($decoded['order_id']);
    }
}
