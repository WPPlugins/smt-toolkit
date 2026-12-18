<?php
defined( 'ABSPATH' ) || exit;

/** Small scripts are embedded here and incur no separate file read or HTTP request. */
final class SMTTOOL_Assets {
    public const PAYMENT_BLOCKS = <<<'JS'
(function(){'use strict';['smttool_monopay','smttool_liqpay'].forEach(function(name){var settings=window.wc.wcSettings.getSetting(name+'_data',null);if(!settings)return;var title=window.wp.htmlEntities.decodeEntities(settings.title);var content=window.wp.element.createElement('span',null,window.wp.htmlEntities.decodeEntities(settings.description||''));window.wc.wcBlocksRegistry.registerPaymentMethod({name:name,label:window.wp.element.createElement('span',null,title),content:content,edit:content,canMakePayment:function(){return true;},ariaLabel:title,supports:{features:settings.supports||['products']}});});})();
JS;
    public const LIQPAY_REDIRECT = <<<'JS'
(function(){'use strict';var form=document.getElementById('smttool-liqpay-form');if(form)form.submit();})();
JS;
    public const ROLE_PRICING_PRODUCT = <<<'JS'
jQuery(document).ready(function($){var PREFIX='smttool_rp_set_';var roles=SMTTOOL_RP_PRODUCT.roles;var i18n=SMTTOOL_RP_PRODUCT.i18n;function registerBulkActions(){$.each(roles,function(roleKey,label){var action=PREFIX+roleKey;var eventKey=action+'_ajax_data';$('select.variation_actions').off(eventKey).on(eventKey,function(event,data){var value=window.prompt(label+': '+i18n.enter_price);if(value===null)return;value=String(value).trim();if(value==='')return;data.value=value;return data;});});}registerBulkActions();$('#variable_product_options').on('reload',function(){registerBulkActions();});});
JS;
    public const SOCIAL_SHARE = <<<'JS'
(function(){document.addEventListener('click',function(e){var btn=e.target.closest('.smt-share-btn[data-share-popup="1"]');if(!btn)return;e.preventDefault();window.open(btn.href,'smttool_share','width=640,height=480,left='+Math.round((screen.width-640)/2)+',top='+Math.round((screen.height-480)/2)+',toolbar=no,menubar=no,scrollbars=yes,resizable=yes');});})();
JS;
    private static array $inline = [];
    public static function nonces(): void {
        nocache_headers();
        wp_send_json_success( [
            'rest' => wp_create_nonce( 'wp_rest' ),
            'wishlist' => wp_create_nonce( 'smttool_wishlist_nonce' ),
            'promo' => wp_create_nonce( 'smttool_promo_nonce' ),
            'rewards' => wp_create_nonce( 'smttool_rewards_nonce' ),
        ] );
    }
    public static function request_dependencies(): void {
        $scripts = wp_scripts();
        wp_register_script( 'smttool-request', SMTTOOL_URL . 'assets/js/request.js', [], SMTTOOL_VERSION, true );
        wp_localize_script( 'smttool-request', 'SMTTOOL_REQUEST', [ 'nonceUrl' => admin_url( 'admin-ajax.php?action=smttool_frontend_nonces' ) ] );
        foreach ( $scripts->registered as $handle => $script ) {
            if ( $handle !== 'smttool-request' && is_string( $script->src ) && str_starts_with( $script->src, SMTTOOL_URL ) && ! in_array( 'smttool-request', $script->deps, true ) ) $script->deps[] = 'smttool-request';
        }
    }
    public static function inline( string $handle, string $source, array $dependencies = [] ): void {
        if ( isset( self::$inline[$handle] ) ) return;
        wp_register_script( $handle, false, $dependencies, SMTTOOL_VERSION, true );
        wp_add_inline_script( $handle, $source );
        self::$inline[$handle] = true;
    }
}
