<?php
defined('ABSPATH') || exit;

require_once __DIR__ . '/../payments/class-payment-module.php';

final class SMTTOOL_Monopay_Module extends SMTTOOL_Payment_Module {
    protected string $provider = 'monopay';
}
