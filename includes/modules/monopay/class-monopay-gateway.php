<?php
defined('ABSPATH') || exit;

final class SMTTOOL_Monopay_Gateway extends SMTTOOL_Payment_Gateway {
    protected string $provider = 'monopay';
    private const API = 'https://api.monobank.ua/api/merchant';
    private const CURRENCIES = ['UAH'=>980, 'EUR'=>978, 'USD'=>840];

    protected function credential_fields(): array {
        return ['token'=>['title'=>'X-Token', 'type'=>'password', 'default'=>'',
            'description'=>__('Токен інтернет-еквайрингу з кабінету monobank. Для тестування використовуйте тестовий токен.', 'smt-toolkit')]];
    }

    protected function credentials_ready(): bool {
        return trim((string) $this->get_option('token')) !== '' && function_exists('openssl_verify');
    }

    private function request(string $path, ?array $body = null, bool $allow_empty = false): array {
        return $this->http(self::API . $path, [
            'method'=>$body === null ? 'GET' : 'POST',
            'headers'=>['X-Token'=>trim((string) $this->get_option('token')), 'Content-Type'=>'application/json',
                'X-Cms'=>'SMT Toolkit/WooCommerce', 'X-Cms-Version'=>SMTTOOL_VERSION],
            'body'=>$body === null ? null : wp_json_encode($body),
        ], $allow_empty);
    }

    protected function create_payment($order, string $reference): array {
        $result = $this->request('/invoice/create', [
            'amount'=>self::minor_units($order->get_total()), 'ccy'=>self::CURRENCIES[$order->get_currency()],
            'merchantPaymInfo'=>['reference'=>$reference, 'destination'=>'Order ' . $order->get_order_number()],
            'redirectUrl'=>$this->get_return_url($order), 'webHookUrl'=>$this->callback_url(),
            'paymentType'=>'debit', 'validity'=>86400,
        ]);
        $url = $result['pageUrl'] ?? '';
        if (!is_string($url) || wp_parse_url($url, PHP_URL_SCHEME) !== 'https'
            || !in_array(wp_parse_url($url, PHP_URL_HOST), ['pay.mbnk.biz','pay.monobank.ua'], true)
            || empty($result['invoiceId']) || !is_string($result['invoiceId'])) {
            throw new RuntimeException('Invalid invoice response');
        }
        return ['invoice'=>$result['invoiceId'], 'url'=>$url];
    }

    protected function remote_status(array $attempt): array {
        if (empty($attempt['invoice'])) throw new RuntimeException('Invoice identifier unavailable');
        $data = $this->request('/invoice/status?invoiceId=' . rawurlencode($attempt['invoice']));
        if (($data['invoiceId'] ?? '') !== $attempt['invoice'] || !isset($data['amount'], $data['ccy'], $data['reference'], $data['status'])
            || !is_int($data['amount']) || !is_string($data['status'])) throw new RuntimeException('Invalid status response');
        $currency = array_search((int) $data['ccy'], self::CURRENCIES, true);
        $refunds = [];
        $refunded = 0;
        $pending = false;
        foreach (($data['cancelList'] ?? []) as $cancel) {
            if (!is_array($cancel) || !is_int($cancel['amount'] ?? null)) throw new RuntimeException('Invalid refund response');
            $refunds[] = ['extRef'=>$cancel['extRef'] ?? '', 'amount'=>$cancel['amount'],
                'currency'=>array_search((int) ($cancel['ccy'] ?? 0), self::CURRENCIES, true), 'status'=>$cancel['status'] ?? ''];
            if (($cancel['status'] ?? '') === 'success') $refunded += $cancel['amount'];
            if (($cancel['status'] ?? '') === 'processing') $pending = true;
        }
        return ['reference'=>$data['reference'], 'amount'=>$data['amount'], 'currency'=>$currency,
            'status'=>$data['status'], 'transaction'=>$data['invoiceId'], 'refunds'=>$refunds,
            'refunded_amount'=>$refunded,'refund_pending'=>$pending,'settled_amount'=>$data['finalAmount'] ?? $data['amount']];
    }

    protected function send_refund(array $attempt, array $refund): string {
        $data = $this->request('/invoice/cancel', ['invoiceId'=>$attempt['invoice'], 'amount'=>$refund['amount'], 'extRef'=>$refund['request_id']]);
        // Always confirm against cancelList/extRef before touching WooCommerce accounting.
        return ($data['status'] ?? '') === 'failure' ? 'failed' : 'pending';
    }

    protected function fetch_receipt(array $attempt, string $email): array {
        $data = $this->http(self::API . '/invoice/receipt?invoiceId=' . rawurlencode($attempt['invoice']), [
            'method'=>'GET','headers'=>['X-Token'=>trim((string) $this->get_option('token'))], 'limit_response_size'=>4194304]);
        $file = isset($data['file']) && is_string($data['file']) ? base64_decode($data['file'], true) : false;
        if (!$file || substr($file, 0, 5) !== '%PDF-') throw new RuntimeException('Invalid PDF receipt');
        return ['message'=>__('Банківську квитанцію отримано.', 'smt-toolkit'), 'pdf'=>base64_encode($file)];
    }

    protected function close_invoice(array $attempt): bool {
        $this->request('/invoice/remove', ['invoiceId'=>$attempt['invoice']], true);
        return true;
    }

    /** ECDSA/SHA-256 over the original bytes, using the merchant API public key. */
    public function callback(): void {
        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST' || !$this->credentials_ready()) throw new RuntimeException('Invalid method', 400);
        $body = file_get_contents('php://input', false, null, 0, 262145);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Signature bytes are verified cryptographically.
        $signature = isset($_SERVER['HTTP_X_SIGN']) && is_string($_SERVER['HTTP_X_SIGN']) ? base64_decode(wp_unslash($_SERVER['HTTP_X_SIGN']), true) : false;
        if (!$body || strlen($body) > 262144 || !$signature) throw new RuntimeException('Missing signature', 400);
        $cache = 'smttool_mono_pubkey_' . substr(hash('sha256', (string) $this->get_option('token')), 0, 24);
        $key = get_transient($cache);
        if (!$key) {
            // Bound network requests even when the bank is unavailable.
            if (get_transient($cache . '_fetch')) throw new RuntimeException('Public key unavailable');
            set_transient($cache . '_fetch', 1, 60);
            $response = $this->request('/pubkey');
            $key = isset($response['key']) && is_string($response['key']) ? base64_decode($response['key'], true) : false;
            if (!$key || !openssl_pkey_get_public($key)) throw new RuntimeException('Invalid public key');
            set_transient($cache, $key, HOUR_IN_SECONDS);
        }
        if (openssl_verify($body, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) throw new RuntimeException('Signature mismatch', 400);
        $data = json_decode($body, true);
        if (!is_array($data) || !is_string($data['reference'] ?? null) || !is_string($data['invoiceId'] ?? null)) {
            throw new RuntimeException('Invalid notification', 400);
        }
        $this->handle_notification($data['reference'], $data['invoiceId']);
    }
}
