<?php
if (!defined('ABSPATH')) exit;

final class SMTTOOL_CRM_Integration_Admin {
    public static function render_page(): void {
        ?>
        <div class="smt-card smt-module-header">
            <p class="smt-card-desc"><?php esc_html_e('Connect CRM using a dedicated service account. Synchronization directions and mappings remain in CRM.', 'smt-toolkit'); ?></p>
        </div>
        <div class="smt-card">
            <div class="smt-card-title"><h3><?php esc_html_e('CRM Service Account', 'smt-toolkit'); ?></h3></div>
            <p><?php esc_html_e('The module creates and maintains this technical role automatically. Do not use Administrator or Shop Manager for the connection.', 'smt-toolkit'); ?></p>
            <ul>
                <li><?php esc_html_e('Allowed: CRM API reads and updates to mapped product content, prices and stock.', 'smt-toolkit'); ?></li>
                <li><?php esc_html_e('Not granted: product creation or deletion, editing orders, customers, users or store settings.', 'smt-toolkit'); ?></li>
            </ul>
            <p><?php esc_html_e('Create a separate user with the CRM Service Account role. Then open that user profile and create a WordPress Application Password for the CRM gateway.', 'smt-toolkit'); ?></p>
            <p><?php esc_html_e('Store the application password only in the private CRM gateway configuration. Do not use the normal login password. This module does not store or display credentials.', 'smt-toolkit'); ?></p>
            <?php if (current_user_can('create_users')): ?>
                <a class="button button-primary" href="<?php echo esc_url(admin_url('user-new.php')); ?>"><?php esc_html_e('Create service user', 'smt-toolkit'); ?></a>
            <?php endif; ?>
            <?php if (current_user_can('list_users')): ?>
                <a class="button button-secondary" href="<?php echo esc_url(add_query_arg('role', SMTTOOL_CRM_Integration_Module::ROLE, admin_url('users.php'))); ?>"><?php esc_html_e('Service users and application passwords', 'smt-toolkit'); ?></a>
            <?php endif; ?>
        </div>
        <div class="smt-card">
            <div class="smt-card-title"><h3><?php esc_html_e('Connection status and scope', 'smt-toolkit'); ?></h3></div>
            <p><?php esc_html_e('The CRM API is enabled. Verify the actual connection from CRM after configuring the gateway.', 'smt-toolkit'); ?></p>
            <p><?php esc_html_e('Product exchange checks the saved CRM mapping and product revision before applying changes.', 'smt-toolkit'); ?></p>
            <p><?php esc_html_e('Product catalog export is available for read-only SKU reconciliation.', 'smt-toolkit'); ?></p>
            <p><?php esc_html_e('Turn off this module in Modules to block its API. Existing service users and application passwords are retained; revoke passwords separately when retiring access.', 'smt-toolkit'); ?></p>
        </div>
        <?php
    }
}
