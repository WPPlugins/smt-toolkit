<?php
if (!defined('ABSPATH')) exit;

final class SMTTOOL_CRM_Line_Sku {
    private const KEY = '_smt_crm_sale_sku';

    public static function capture($item): void {
        if (!$item instanceof WC_Order_Item_Product || $item->get_id() || $item->meta_exists(self::KEY)) return;
        $product = $item->get_product();
        if ($product) $item->add_meta_data(self::KEY, (string)$product->get_sku(), true);
    }

    public static function read($item): string {
        foreach ([self::KEY, '_sku'] as $key) {
            $sku = $item->get_meta($key);
            if (is_string($sku) && $sku !== '') return $sku;
        }
        // A pre-upgrade row without a snapshot needs reconciliation if the
        // catalogue has changed since the order. An empty SKU routes it to review.
        $product = $item->get_product();
        if (!$product) return '';
        $order = $item->get_order();
        $created = $order ? $order->get_date_created() : null;
        $modified = $product->get_date_modified();
        if (!$created || !$modified || $modified->getTimestamp() > $created->getTimestamp()) return '';
        return (string)$product->get_sku();
    }
}
