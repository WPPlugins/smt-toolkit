<?php
defined('ABSPATH') || exit;

/** Explicit manager commands. No status-change hook can initiate a bank mutation. */
trait SMTTOOL_Payment_Operations {
    protected function send_refund(array $attempt, array $refund): string { throw new RuntimeException('Unsupported'); }
    protected function fetch_receipt(array $attempt, string $email): array { throw new RuntimeException('Unsupported'); }
    protected function close_invoice(array $attempt): bool { throw new RuntimeException('Unsupported'); }

    public function has_open_refund($order): bool {
        foreach ((array) ($order->get_meta('_smttool_refunds') ?: []) as $refund) {
            if (!in_array($refund['status'], ['recorded','failed'], true)) return true;
        }
        return false;
    }

    private function validate_bank_identity(array $attempt, array $state): void {
        if (($state['reference'] ?? '') !== $attempt['reference'] || ($state['amount'] ?? -1) !== $attempt['amount']
            || ($state['currency'] ?? '') !== $attempt['currency']) throw new RuntimeException('Bank identity mismatch');
    }

    /** Resolve the paid attempt, not necessarily the most recently created attempt. */
    private function operation_attempt($order, bool $paid): array {
        $attempts = (array) ($order->get_meta(self::META) ?: []);
        if (!$paid) {
            $reference = (string) $order->get_meta('_smttool_payment_reference');
            if (isset($attempts[$reference])) return $attempts[$reference];
        } else {
            $reference = (string) $order->get_meta('_smttool_paid_reference');
            if (isset($attempts[$reference])) return $attempts[$reference];
            $matches = array_filter($attempts, function ($attempt) use ($order) {
                return ($attempt['transaction'] ?? $attempt['invoice'] ?? '') === $order->get_transaction_id()
                    || in_array($attempt['status'] ?? '', ['success','wait_compensation'], true);
            });
            if (count($matches) === 1) return reset($matches);
        }
        throw new RuntimeException(esc_html__('Не вдалося однозначно визначити платіж. Перевірте оплату в банку.', 'smt-toolkit'));
    }

    public function manager_operation(int $id, string $command, array $input, bool $crm=false): array {
        $crmAllowed=$crm&&in_array($command,['refund','check_refunds'],true)&&current_user_can('smttool_crm_refund')&&SMTTOOL_Data_Provider::is_module_enabled('crm_integration');
        if (!$crmAllowed&&(!current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order', $id))) throw new RuntimeException('Forbidden');
        $lock = $this->lock($id);
        try {
            $order = wc_get_order($id);
            if (!$order || $order->get_payment_method() !== $this->id || !$this->credentials_ready()) throw new RuntimeException('Unavailable');
            if ($command === 'check_refunds') {
                $attempt = $this->operation_attempt($order, true);
                $state = $this->remote_status($attempt);
                $this->validate_bank_identity($attempt, $state);
                $this->sync_refunds($order, $attempt['reference'], $state);
                return ['message'=>__('Перевірку завершено. Оновіть сторінку, щоб побачити стан повернення.', 'smt-toolkit')];
            }
            if (in_array($command, ['confirm_refund','reject_refund'], true)) {
                // Explicit, audited fallback when the provider cannot identify a partial refund after a timeout.
                $key = $input['request_id'] ?? '';
                $refunds = (array) ($order->get_meta('_smttool_refunds') ?: []);
                if (empty($refunds[$key]) || empty($input['evidence'])) throw new RuntimeException('Missing bank confirmation');
                if ($refunds[$key]['status'] === 'recorded') return ['message'=>__('Повернення вже зареєстровано.', 'smt-toolkit')];
                if ($refunds[$key]['status'] === 'failed') throw new RuntimeException('Failed operation');
                if ($command === 'reject_refund' && $refunds[$key]['status'] !== 'pending') throw new RuntimeException('Refund already confirmed');
                $refunds[$key]['status'] = $command === 'confirm_refund' ? 'confirmed' : 'failed';
                $refunds[$key]['verified_by'] = get_current_user_id();
                $refunds[$key]['evidence'] = $input['evidence'];
                $order->update_meta_data('_smttool_refunds', $refunds);
                $order->save();
                $order->add_order_note($this->method_title . ': ' . __('Менеджер звірив повернення у банку:', 'smt-toolkit')
                    . ' ' . $key . ' / ' . $refunds[$key]['status'] . ' / ' . $input['evidence']);
                if ($command === 'reject_refund') return ['message'=>__('Відмову банку зафіксовано. Повторний запит не надсилався.', 'smt-toolkit')];
                $this->record_refund($order, $key);
                return ['message'=>__('Повернення зареєстровано за підтвердженням менеджера. Запит до банку повторно не надсилався.', 'smt-toolkit')];
            }
            if ($command === 'refund') {
                $key = $input['request_id'] ?? '';
                if (!preg_match('/^[a-f0-9-]{36}$/D', $key)) throw new RuntimeException('Invalid request ID');
                $refunds = (array) ($order->get_meta('_smttool_refunds') ?: []);
                if (isset($refunds[$key])) {
                    if($crmAllowed&&(($refunds[$key]['crm_hash']??'')!==($input['crm_hash']??null)))throw new RuntimeException('Refund request identity differs');
                    return ['message'=>__('Цей запит уже збережено. Використайте перевірку повернення.', 'smt-toolkit')];
                }
                if (count($refunds) >= 100) throw new RuntimeException('Too many refund attempts');
                if ($this->has_open_refund($order)) throw new RuntimeException(esc_html__('Попереднє повернення ще не завершене. Новий запит заблоковано.', 'smt-toolkit'));
                if (!$order->get_date_paid() || $order->get_transaction_id() === '') throw new RuntimeException('Not paid');
                $amount = self::minor_units($input['amount'] ?? '');
                if ($amount <= 0 || $amount > self::minor_units($order->get_remaining_refund_amount())) throw new RuntimeException(esc_html__('Некоректна сума повернення.', 'smt-toolkit'));
                $attempt = $this->operation_attempt($order, true);
                $state = $this->remote_status($attempt);
                $this->validate_bank_identity($attempt, $state);
                if ($order->get_currency() !== $attempt['currency']) throw new RuntimeException('Order currency changed');
                if (!in_array($state['status'], ['success','wait_compensation'], true) || $state['transaction'] !== $order->get_transaction_id()) throw new RuntimeException('Payment not refundable');
                $local = self::minor_units($order->get_total_refunded());
                if (isset($state['refunded_amount']) && $state['refunded_amount'] !== $local) throw new RuntimeException(esc_html__('Сума повернень у банку та WooCommerce відрізняється. Потрібна ручна перевірка.', 'smt-toolkit'));
                if (!empty($state['refund_pending']) || $amount + $local > $attempt['amount']) throw new RuntimeException('Refund exceeds available bank amount');
                if (isset($state['settled_amount']) && $state['settled_amount'] !== $attempt['amount'] - $local) throw new RuntimeException('Bank remaining amount mismatch');
                $refund = ['reference'=>$attempt['reference'],'amount'=>$amount,'currency'=>$attempt['currency'],
                    'transaction'=>$state['transaction'],'status'=>'pending','requested_by'=>get_current_user_id(),
                    'created'=>time(),'reason'=>$input['reason'] ?? '', 'baseline'=>$local,'request_id'=>$key];
                if($crmAllowed){
                    require_once dirname(__DIR__).'/crm-integration/class-crm-order-refund.php';
                    $refund['crm_lines']=SMTTOOL_CRM_Order_Refund::line_items($order,$input['crm_lines']);
                    $refund['crm_hash']=$input['crm_hash'];
                }
                $refunds[$key] = $refund;
                $order->update_meta_data('_smttool_refunds', $refunds);
                $order->save(); // Durable intent BEFORE network; never resend this intent.
                $this->schedule($id, $attempt['reference'], 0);
                $order->add_order_note($this->method_title . ': ' . __('Менеджер ініціював повернення.', 'smt-toolkit') . ' ' . $key . ' / ' . $this->decimal_amount($amount) . ' ' . $attempt['currency']);
                try { $refunds[$key]['status'] = $this->send_refund($attempt, $refund); }
                catch (Throwable $e) { $this->log_failure('refund_outcome_unknown', $id); }
                $order->update_meta_data('_smttool_refunds', $refunds);
                $order->save();
                if ($refunds[$key]['status'] === 'confirmed') $this->record_refund($order, $key);
                return ['message'=>$refunds[$key]['status'] === 'failed'
                    ? __('Банк відхилив повернення. Кошти не позначено поверненими.', 'smt-toolkit')
                    : __('Запит збережено. Повернення буде зареєстровано лише після підтвердження; оновіть сторінку.', 'smt-toolkit')];
            }
            if ($command === 'receipt') {
                if (!$order->get_date_paid()) throw new RuntimeException('Not paid');
                $attempt = $this->operation_attempt($order, true);
                $state = $this->remote_status($attempt);
                $this->validate_bank_identity($attempt, $state);
                if (($state['transaction'] ?? '') !== $order->get_transaction_id()) throw new RuntimeException('Wrong transaction');
                if ((int) $order->get_meta('_smttool_receipt_requested') > time() - 60) throw new RuntimeException(esc_html__('Зачекайте хвилину перед повторним запитом квитанції.', 'smt-toolkit'));
                $order->update_meta_data('_smttool_receipt_requested', time());
                $order->save();
                $result = $this->fetch_receipt($attempt, (string) wp_get_current_user()->user_email);
                $order->add_order_note($this->method_title . ': ' . __('Менеджер запросив банківську квитанцію.', 'smt-toolkit'));
                return $result;
            }
            if ($command === 'close') {
                if ($order->get_date_paid() || $order->is_paid()) throw new RuntimeException(esc_html__('Оплачений рахунок не можна закрити цією дією.', 'smt-toolkit'));
                $attempt = $this->operation_attempt($order, false);
                if (!empty($attempt['closed'])) return ['message'=>__('Рахунок уже закрито.', 'smt-toolkit')];
                $state = $this->remote_status($attempt);
                $this->validate_bank_identity($attempt, $state);
                if (!in_array($state['status'], ['created','expired','failure','error'], true)) throw new RuntimeException(esc_html__('Платіж уже обробляється або оплачений. Спочатку перевірте його статус.', 'smt-toolkit'));
                $attempts = (array) ($order->get_meta(self::META) ?: []);
                $attempt['closing'] = true;
                $attempts[$attempt['reference']] = $attempt;
                $order->update_meta_data(self::META, $attempts);
                $order->save();
                $this->schedule($id, $attempt['reference'], 0);
                $closed = $state['status'] === 'expired'
                    || ($this->provider === 'liqpay' && in_array($state['status'], ['failure','error'], true))
                    || $this->close_invoice($attempt);
                $attempts[$attempt['reference']]['closed'] = $closed;
                $order->update_meta_data(self::META, $attempts);
                $order->save();
                $message = $closed ? __('Неоплачений рахунок закрито. Наступна оплата створить нову спробу.', 'smt-toolkit')
                    : __('Відкриття старої форми заблоковано на сайті. Очікуємо завершення строку дії та перевірки банку; вже відкрита сторінка банку ще може прийняти оплату.', 'smt-toolkit');
                $order->add_order_note($this->method_title . ': ' . $message);
                return ['message'=>$message];
            }
            throw new RuntimeException('Unknown command');
        } finally { $this->unlock($lock); }
    }

    protected function decimal_amount(int $minor): string { return intdiv($minor, 100) . '.' . str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT); }

    protected function sync_refunds($order, string $reference, array $state): void {
        $refunds = (array) ($order->get_meta('_smttool_refunds') ?: []);
        foreach ($refunds as $key => $refund) {
            if ($refund['reference'] !== $reference || in_array($refund['status'], ['recorded','failed'], true)) continue;
            foreach (($state['refunds'] ?? []) as $bank) {
                if (($bank['extRef'] ?? '') !== $key || ($bank['amount'] ?? -1) !== $refund['amount']
                    || ($bank['currency'] ?? '') !== $refund['currency']) continue;
                if (($bank['status'] ?? '') === 'success') $refunds[$key]['status'] = 'confirmed';
                elseif (($bank['status'] ?? '') === 'failure') $refunds[$key]['status'] = 'failed';
            }
            // LiqPay status alone does not identify a particular partial refund. Never guess.
            $order->update_meta_data('_smttool_refunds', $refunds);
            $order->save();
            if ($refunds[$key]['status'] === 'confirmed') {
                $this->record_refund($order, $key);
                $refunds = (array) ($order->get_meta('_smttool_refunds') ?: []);
            }
        }
    }

    private function record_refund($order, string $key): void {
        $refunds = (array) ($order->get_meta('_smttool_refunds') ?: []);
        $entry = $refunds[$key];
        if ($entry['status'] !== 'confirmed') return;
        $existing = null;
        foreach ($order->get_refunds() as $refund) {
            if ($refund->get_meta('_smttool_refund_request') === $key) { $existing = $refund; break; }
        }
        if (!$existing) {
            if (self::minor_units($order->get_total_refunded()) !== $entry['baseline']) throw new RuntimeException(esc_html__('Облік повернень змінився. Не створюйте дубль; звірте записи WooCommerce.', 'smt-toolkit'));
            // Marker is persisted WITH the refund, so a crash before ledger update cannot duplicate it.
            $mark = function ($refund, $args) use ($order, $key, $entry) {
                if ((int) $args['order_id'] !== $order->get_id()) return;
                $refund->update_meta_data('_smttool_refund_request', $key);
                $refund->set_refunded_by($entry['requested_by']);
                $refund->set_refunded_payment(true);
            };
            add_action('woocommerce_create_refund', $mark, 10, 2);
            try {
                $existing = wc_create_refund(['order_id'=>$order->get_id(), 'amount'=>$this->decimal_amount($entry['amount']),
                    'reason'=>$this->method_title . ': ' . $entry['reason'] . ' [' . $key . ']', 'refund_payment'=>false, 'restock_items'=>false,
                    'line_items'=>$entry['crm_lines']??[]]);
            } finally { remove_action('woocommerce_create_refund', $mark, 10); }
            if (is_wp_error($existing)) throw new RuntimeException('Refund accounting failed');
        }
        $refunds[$key]['status'] = 'recorded';
        $refunds[$key]['refund_id'] = $existing->get_id();
        // Reload: wc_create_refund may have updated parent status (full refund).
        $fresh = wc_get_order($order->get_id());
        $fresh->update_meta_data('_smttool_refunds', $refunds);
        if(isset($entry['crm_hash']))$fresh->update_meta_data('_smt_crm_refund_'.$key,['id'=>$existing->get_id(),'hash'=>$entry['crm_hash']]);
        $fresh->save();
        $order->update_meta_data('_smttool_refunds', $refunds);
    }
}
