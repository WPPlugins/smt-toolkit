<?php
defined('ABSPATH') || exit;

require_once __DIR__ . '/../payments/class-payment-module.php';

final class SMTTOOL_Liqpay_Module extends SMTTOOL_Payment_Module {
    protected string $provider = 'liqpay';
}
