<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/trait-payment-operations.php';
require_once dirname( __DIR__, 2 ) . '/class-smt-concurrency.php';
require_once dirname( __DIR__, 2 ) . '/class-smt-order.php';

/** Shared order lifecycle. All order data uses WooCommerce CRUD (HPOS safe). */
abstract class SMTTOOL_Payment_Gateway extends WC_Payment_Gateway {
    use SMTTOOL_Payment_Operations;
    protected string $provider;
    protected const META = '_smttool_payment_attempts';

    public function __construct() {
        $this->id = 'smttool_' . $this->provider;
        $this->method_title = $this->provider === 'monopay' ? 'Monopay' : 'LiqPay';
        $this->method_description = __('Оплата на захищеній сторінці банку. Статус підтверджується сервером банку.', 'smt-toolkit');
        $this->has_fields = false;
        $this->supports = ['products'];
        $this->init_form_fields();
        $this->init_settings();
        $this->enabled = $this->get_option('enabled', 'no');
        $this->title = $this->get_option('title', $this->method_title);
        $this->description = $this->get_option('description', '');
    }

    public function init_form_fields() {
        $this->form_fields = [
            'enabled' => ['title'=>__('Увімкнути', 'smt-toolkit'), 'type'=>'checkbox', 'default'=>'no'],
            'title' => ['title'=>__('Назва', 'smt-toolkit'), 'type'=>'text', 'default'=>$this->method_title],
            'description' => ['title'=>__('Опис', 'smt-toolkit'), 'type'=>'textarea', 'default'=>''],
            'failure_status' => ['title'=>__('Статус при невдалій оплаті', 'smt-toolkit'), 'type'=>'select', 'default'=>'pending',
                'options'=>['pending'=>__('Очікування оплати', 'smt-toolkit'), 'on-hold'=>__('На утриманні', 'smt-toolkit')]],
        ] + $this->credential_fields();
    }

    abstract protected function credential_fields(): array;
    abstract protected function credentials_ready(): bool;
    abstract protected function create_payment($order, string $reference): array;
    abstract protected function remote_status(array $attempt): array;
    abstract public function callback(): void;

    public function is_available() {
        return $this->credentials_ready() && !$this->legacy_active()
            && in_array(get_woocommerce_currency(), ['UAH', 'USD', 'EUR'], true) && parent::is_available();
    }

    protected function legacy_active(): bool {
        return $this->provider === 'monopay'
            ? (class_exists('Truffle_WC_Gateway_Mono') || class_exists('WC_Gateway_Mono'))
            : (class_exists('WC_Gateway_Morkva_Liqpay') || class_exists('WC_Gateway_Kmnd_Liqpay'));
    }

    public function admin_options() {
        if ($this->legacy_active()) {
            echo '<div class="notice notice-warning inline"><p>';
            esc_html_e('Старий платіжний плагін активний. Новий спосіб оплати приховано до його вимкнення.', 'smt-toolkit');
            echo '</p></div>';
        }
        parent::admin_options();
    }

    /** Only UAH/EUR/USD: exactly two minor-unit digits. Reject malformed input. */
    public static function minor_units($value): int {
        if (!is_scalar($value) || !preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $value)) {
            throw new RuntimeException('Invalid amount', 400);
        }
        $parts = explode('.', (string) $value);
        if (strlen($parts[0]) > 10) throw new RuntimeException('Amount too large', 400);
        return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
    }

    /** Atomic cross-request lock, with compare-and-delete for stale owners. */
    protected function lock(int $id): array {
        $lock = SMTTOOL_Concurrency::acquire( 'payment-order-' . $id, 900 );
        if ( ! $lock ) throw new RuntimeException( 'Payment busy' );
        return $lock;
    }

    protected function unlock(array $lock): void {
        SMTTOOL_Concurrency::release( $lock );
    }

    public function process_payment($order_id) {
        $lock = null;
        try {
            if (!$this->is_available()) throw new RuntimeException('Gateway unavailable');
            $lock = $this->lock((int) $order_id);
            $order = wc_get_order($order_id); // Reload only after obtaining lock.
            if (!$order || $order->get_payment_method() !== $this->id) throw new RuntimeException('Wrong order');
            if ($order->is_paid()) return ['result'=>'success', 'redirect'=>$this->get_return_url($order)];
            // Protect direct gateway calls too, even if Rewards was subsequently disabled.
            if (!SMTTOOL_Order_Payment::has_funded_points($order)) {
                throw new RuntimeException(esc_html__('Points payment is unavailable. Please refresh checkout.', 'smt-toolkit'));
            }
            if (!$order->has_status(['pending','failed','on-hold']) || !in_array($order->get_currency(), ['UAH','EUR','USD'], true)) {
                throw new RuntimeException('Order not payable');
            }
            $attempts = (array) ($order->get_meta(self::META) ?: []);
            $reference = (string) $order->get_meta('_smttool_payment_reference');
            if (isset($attempts[$reference])) {
                $attempt = $attempts[$reference];
                if (!empty($attempt['closing']) && empty($attempt['closed'])) throw new RuntimeException('Previous payment is closing');
                if (!empty($attempt['uncertain'])) throw new RuntimeException('Creation needs manual bank verification');
                // Verify the previous attempt before offering another payment page.
                $state = !empty($attempt['closed'])
                    ? ['reference'=>$reference,'amount'=>$attempt['amount'],'currency'=>$attempt['currency'],'status'=>'expired','transaction'=>'']
                    : $this->remote_status($attempt);
                $this->apply_state($order, $reference, $state);
                if ($order->is_paid()) return ['result'=>'success', 'redirect'=>$this->get_return_url($order)];
                if (!in_array($state['status'], ['failure','error','expired','reversed'], true)) {
                    if ($attempt['amount'] !== self::minor_units($order->get_total()) || $attempt['currency'] !== $order->get_currency()) {
                        throw new RuntimeException('Order changed; close previous payment in bank first');
                    }
                    if (in_array($state['status'], ['hold','hold_wait','wait_secure','wait_accept','wait_compensation','processing'], true)) {
                        throw new RuntimeException('Payment is still being processed');
                    }
                    return ['result'=>'success', 'redirect'=>$this->payment_url($order, $attempt)];
                }
            }
            if (count($attempts) >= 20) throw new RuntimeException('Too many payment attempts');
            $reference = 'smt-' . $order->get_id() . '-' . str_replace('-', '', wp_generate_uuid4());
            $attempt = ['reference'=>$reference, 'amount'=>self::minor_units($order->get_total()),
                'currency'=>$order->get_currency(), 'created'=>time(), 'status'=>'created', 'uncertain'=>true];
            if ($attempt['amount'] <= 0) throw new RuntimeException('Empty payment');
            // Persist BEFORE the network call. A timeout must not create a second invoice.
            $attempts = (array) ($order->get_meta(self::META) ?: []);
            $attempts[$reference] = $attempt;
            $order->update_meta_data(self::META, $attempts);
            $order->update_meta_data('_smttool_payment_reference', $reference);
            $order->save();
            $created = $this->create_payment($order, $reference);
            $attempt = array_merge($attempt, $created, ['uncertain'=>false]);
            $attempts[$reference] = $attempt;
            $order->update_meta_data(self::META, $attempts);
            $order->save();
            $this->schedule($order->get_id(), $reference, 0);
            return ['result'=>'success', 'redirect'=>$this->payment_url($order, $attempt)];
        } catch (Throwable $e) {
            $this->log_failure('payment_initialization', (int) $order_id);
            wc_add_notice(__('Не вдалося розпочати оплату або попередня оплата ще перевіряється. Спробуйте пізніше чи зверніться до магазину.', 'smt-toolkit'), 'error');
            return ['result'=>'failure'];
        } finally {
            if ($lock) $this->unlock($lock);
        }
    }

    protected function payment_url($order, array $attempt): string {
        return $attempt['url'];
    }

    public function receipt(int $order_id): void {}

    protected function callback_url(): string {
        return WC()->api_request_url($this->id);
    }

    /** An authenticated callback is a trigger; always obtain the current bank state. */
    protected function handle_notification(string $reference, string $invoice = ''): void {
        if (!preg_match('/^smt-([1-9][0-9]*)-[a-f0-9]{32}$/D', $reference, $matches)) throw new RuntimeException('Invalid reference', 400);
        $id = (int) $matches[1];
        $lock = $this->lock($id);
        try {
            $order = wc_get_order($id);
            $attempts = $order ? (array) ($order->get_meta(self::META) ?: []) : [];
            if (!$order || $order->get_payment_method() !== $this->id || !isset($attempts[$reference])) throw new RuntimeException('Unknown payment', 400);
            $attempt = $attempts[$reference];
            if ($invoice !== '' && !empty($attempt['invoice']) && !hash_equals($attempt['invoice'], $invoice)) throw new RuntimeException('Wrong invoice', 400);
            if ($invoice !== '') $attempt['invoice'] = $invoice;
            $state = $this->remote_status($attempt);
            // Recover a timed-out creation using its signed bank callback.
            $attempt['uncertain'] = false;
            $attempts[$reference] = $attempt;
            $order->update_meta_data(self::META, $attempts);
            $this->apply_state($order, $reference, $state);
        } finally {
            $this->unlock($lock);
        }
    }

    /** Called under the per-order lock, using authenticated provider data only. */
    public function apply_state($order, string $reference, array $state): void {
        $attempts = (array) ($order->get_meta(self::META) ?: []);
        $attempt = $attempts[$reference] ?? null;
        if ($order->get_payment_method() !== $this->id || !$attempt || ($state['reference'] ?? '') !== $reference
            || ($state['amount'] ?? -1) !== $attempt['amount'] || ($state['currency'] ?? '') !== $attempt['currency']) {
            throw new RuntimeException('Payment identity mismatch', 400);
        }
        $status = $state['status'];
        $previous = $attempt['status'];
        $attempts[$reference]['status'] = $status;
        if (!empty($state['transaction'])) $attempts[$reference]['transaction'] = $state['transaction'];
        if (!empty($attempt['closing']) && in_array($status, ['expired','failure','error'], true)) {
            $attempts[$reference]['closed'] = true;
        }
        $order->update_meta_data(self::META, $attempts);
        $current = $order->get_meta('_smttool_payment_reference') === $reference;
        $success = in_array($status, ['success','wait_compensation'], true);
        // Paid orders cannot be downgraded by delayed failure/processing events.
        $fulfilled_unpaid = $order->get_meta('_smt_crm_fulfilled_unpaid') === 'yes' && $order->get_transaction_id() === '';
        if ($success && ($fulfilled_unpaid || (!$order->is_paid() && !$order->get_date_paid())) && !$order->has_status('refunded')) {
            if (isset($state['settled_amount']) && $state['settled_amount'] !== $attempt['amount']) throw new RuntimeException('Partial settlement requires review');
            if ($attempt['amount'] !== self::minor_units($order->get_total()) || $attempt['currency'] !== $order->get_currency()
                || empty($state['transaction'])) throw new RuntimeException('Order/payment mismatch', 400);
            $notify_completed_payment = $fulfilled_unpaid && $order->has_status('completed');
            if ($notify_completed_payment) {
                // Fulfillment must stay completed; do not repeat stock/status hooks.
                $order->set_transaction_id($state['transaction']);
                $order->set_date_paid(time());
                $order->delete_meta_data('_smt_crm_fulfilled_unpaid');
                $order->save();
            } else {
                $order->payment_complete($state['transaction']);
            }
            if (!$order->get_date_paid()) throw new RuntimeException('Payment completion failed');
            // Save the marker before a subsequent notification can add another note.
            $order->update_meta_data('_smttool_payment_status', 'paid');
            $order->update_meta_data('_smttool_paid_reference', $reference);
            $order->save();
            $order->add_order_note($this->method_title . ': ' . __('Оплату підтверджено банком.', 'smt-toolkit') . ' ' . sanitize_text_field($state['transaction']));
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce compatibility hook after bank-confirmed payment of an already fulfilled order.
            if ($notify_completed_payment) do_action('woocommerce_payment_complete', $order->get_id(), $state['transaction']);
        } elseif ($success && $order->get_transaction_id() !== ($state['transaction'] ?? '') && $previous !== $status) {
            $order->add_order_note($this->method_title . ': ' . __('Виявлено іншу успішну транзакцію. Перевірте можливу повторну оплату в кабінеті банку.', 'smt-toolkit'));
        } elseif (!$order->is_paid() && !$order->get_date_paid() && $current && !$order->has_status(['cancelled','refunded'])) {
            if (in_array($status, ['failure','error','expired','reversed','try_again'], true)) {
                $target = $this->get_option('failure_status') === 'on-hold' ? 'on-hold' : 'pending';
                $order->update_meta_data('_smttool_payment_status', 'unpaid');
                if ($previous !== $status || !$order->has_status($target)) {
                    $order->update_status($target, $this->method_title . ': ' . __('Оплату не підтверджено.', 'smt-toolkit') . ' (' . $status . ')');
                }
            } elseif (in_array($status, ['hold','hold_wait','wait_secure','wait_accept'], true)) {
                $order->update_meta_data('_smttool_payment_status', 'unpaid');
                if (!$order->has_status('on-hold')) $order->update_status('on-hold', $this->method_title . ': ' . __('Очікується остаточне підтвердження банку.', 'smt-toolkit'));
            }
        }
        if ($status === 'reversed' && $order->get_date_paid() && $previous !== $status) {
            $order->add_order_note($this->method_title . ': ' . __('Банк повідомив про повернення. Перевірте стан банківської операції та облік повернення у WooCommerce.', 'smt-toolkit'));
        }
        $order->save();
        $this->sync_refunds($order, $reference, $state);
    }

    public function reconcile(int $id, string $reference, int $round, bool $manual = false): void {
        $lock = null;
        $order = null;
        $again = true;
        try {
            $lock = $this->lock($id);
            $order = wc_get_order($id);
            if (!$order || $order->get_payment_method() !== $this->id) return;
            $attempts = (array) ($order->get_meta(self::META) ?: []);
            if (!isset($attempts[$reference])) throw new RuntimeException('No payment attempt');
            $state = $this->remote_status($attempts[$reference]);
            $this->apply_state($order, $reference, $state);
            if ($manual) $order->add_order_note($this->method_title . ': ' . __('Повторна перевірка в банку. Статус:', 'smt-toolkit') . ' ' . sanitize_text_field($state['status']));
            $again = !in_array($state['status'], ['success','wait_compensation','failure','error','expired','reversed'], true);
            $again = $again || $this->has_open_refund($order);
        } catch (Throwable $e) {
            $this->log_failure('status_check', $id);
            if ($manual && $order) $order->add_order_note($this->method_title . ': ' . __('Не вдалося перевірити оплату. Статус замовлення не змінено; повторіть перевірку пізніше або звірте платіж у кабінеті банку.', 'smt-toolkit'));
        } finally {
            if ($lock) $this->unlock($lock);
        }
        if ($again && $round < 8) $this->schedule($id, $reference, $round + 1);
    }

    protected function schedule(int $id, string $reference, int $round): void {
        $delays = [120, 300, 900, 3600, 10800, 21600, 43200, 86400, 86400];
        $hook = 'smttool_' . $this->provider . '_reconcile';
        $args = [$id, $reference, $round];
        if (!wp_next_scheduled($hook, $args)) wp_schedule_single_event(time() + $delays[$round], $hook, $args);
    }

    protected function http(string $url, array $args, bool $allow_empty = false): array {
        $response = wp_safe_remote_request($url, $args + ['timeout'=>20, 'redirection'=>0, 'limit_response_size'=>262144]);
        if (is_wp_error($response)) throw new RuntimeException('Provider transport error');
        $code = wp_remote_retrieve_response_code($response);
        if ($allow_empty && $code >= 200 && $code < 300 && trim(wp_remote_retrieve_body($response)) === '') return [];
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($data)) throw new RuntimeException('Provider unavailable');
        return $data;
    }

    protected function log_failure(string $event, int $id): void {
        $key = 'smttool_pay_log_' . md5($this->id . $event . $id);
        if (get_transient($key)) return;
        set_transient($key, 1, 15 * MINUTE_IN_SECONDS);
        wc_get_logger()->warning($event . '; order=' . $id, ['source'=>$this->id]);
    }
}
