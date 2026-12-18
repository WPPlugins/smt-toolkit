<?php
if (!defined('ABSPATH')) exit;

/** Opt-in connection only; configuration belongs to CRM and the private gateway. */
final class SMTTOOL_CRM_Integration_Module {
    public const ROLE = 'smttool_crm_service';

    public function init(): void {
        self::ensure_role();
        add_filter('editable_roles', [self::class, 'role_labels']);
        require_once __DIR__ . '/class-crm-export.php';
        SMTTOOL_CRM_Export::init();
        require_once __DIR__ . '/class-crm-product-changes.php';
        SMTTOOL_CRM_Product_Changes::init();
        require_once __DIR__ . '/class-crm-product-sync.php';
        SMTTOOL_CRM_Product_Sync::init();
        require_once __DIR__ . '/class-crm-import-export.php';
        SMTTOOL_CRM_Import_Export::init();
        add_action('woocommerce_before_order_item_object_save',[SMTTOOL_CRM_Line_Sku::class,'capture']);
        require_once __DIR__ . '/class-crm-order-sync.php';
        SMTTOOL_CRM_Order_Sync::init();
        require_once __DIR__ . '/class-crm-order-refund.php';
        SMTTOOL_CRM_Order_Refund::init();
        require_once __DIR__.'/class-crm-refund-payment.php';
        SMTTOOL_CRM_Refund_Payment::init();
        require_once __DIR__.'/class-crm-order-pricing.php';
        add_action('woocommerce_checkout_create_order_line_item',[SMTTOOL_CRM_Order_Pricing::class,'capture_promo'],10,4);
    }

    public static function ensure_role(): void {
        $capabilities = ['read'=>true, 'smttool_crm_read'=>true, 'smttool_crm_write'=>true, 'smttool_crm_refund'=>true];
        $role = get_role(self::ROLE);
        if (!$role) {
            add_role(self::ROLE, __('CRM Service Account', 'smt-toolkit'), $capabilities);
            return;
        }
        // This plugin-owned service role must not drift into a shop-manager role.
        foreach (array_keys($role->capabilities) as $capability) {
            if (!array_key_exists($capability, $capabilities)) $role->remove_cap($capability);
        }
        foreach ($capabilities as $capability => $granted) {
            if (($role->capabilities[$capability] ?? null) !== $granted) $role->add_cap($capability, $granted);
        }
    }

    public static function role_labels(array $roles): array {
        if (isset($roles[self::ROLE])) $roles[self::ROLE]['name'] = __('CRM Service Account', 'smt-toolkit');
        return $roles;
    }

    public function render_admin(): void {
        if (!current_user_can(SMTTOOL_CAPABILITY)) return;
        require_once __DIR__ . '/class-crm-integration-admin.php';
        SMTTOOL_CRM_Integration_Admin::render_page();
    }
}
