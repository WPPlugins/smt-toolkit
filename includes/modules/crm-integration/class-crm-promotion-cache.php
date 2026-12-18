<?php
if (!defined('ABSPATH')) exit;

final class SMTTOOL_CRM_Promotion_Cache {
    private const VERSION = 'smttool_crm_promotion_catalog_version';
    private static bool $dirty = false;

    public static function init(): void {
        add_action('shutdown', [self::class, 'flush'], PHP_INT_MAX);
        add_action('smttool_deactivate', [self::class, 'changed']);
        add_action('smttool_module_disabled', static function ($module) {
            if (in_array($module, ['crm_integration', 'discounts'], true)) self::changed();
        });
        add_action('wp_after_insert_post', static function ($id, $post, $update, $before) {
            if (!in_array($post->post_type, ['product', 'product_variation'], true)) return;
            if (!$before || $post->post_type !== $before->post_type || $post->post_parent !== $before->post_parent
                || $post->post_status !== $before->post_status) self::changed();
        }, 10, 4);
        add_action('deleted_post', static function ($id, $post) {
            if (in_array($post->post_type, ['product', 'product_variation'], true)) {
                SMTTOOL_Cache::forget_cached('smttool_discounts_all_product_ids');
                self::changed();
            }
        }, 10, 2);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, static function ($meta, $id, $key) {
                if (in_array($key, ['_sku', '_regular_price', '_price', '_stock_status'], true)
                    && in_array(get_post_type($id), ['product', 'product_variation'], true)) self::changed();
            }, 10, 3);
        }
        foreach (['woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status'] as $hook) {
            add_action($hook, [self::class, 'changed']);
        }
        foreach (['added_term_relationship', 'deleted_term_relationships', 'edited_term', 'delete_term'] as $hook) {
            add_action($hook, static function ($id, $term, $taxonomy) {
                if ($taxonomy === 'product_cat' || $taxonomy === 'product_type' || str_starts_with($taxonomy, 'pa_')) self::changed();
            }, 10, 3);
        }
        foreach (['woocommerce_attribute_updated', 'woocommerce_attribute_deleted'] as $hook) {
            add_action($hook, [self::class, 'changed']);
        }
    }

    public static function changed(): void {
        self::$dirty = true;
    }

    public static function flush(): void {
        if (!self::$dirty) return;
        update_option(self::VERSION, wp_generate_uuid4(), false);
        self::$dirty = false;
    }

    public static function catalog_version(): string {
        self::flush();
        return (string) get_option(self::VERSION, 'initial');
    }

    public static function scope(int $profile_id, string $version, array $configuration, callable $calculate): array {
        // One expiring slot per profile. A concurrent old build cannot pass a newer fingerprint.
        $key = 'smttool_crm_promotion_scope_v1_' . $profile_id;
        $signature = hash('sha256', wp_json_encode([$version, $configuration], JSON_THROW_ON_ERROR));
        $cached = get_transient($key);
        if (($cached['signature'] ?? null) === $signature && is_array($cached['scope'] ?? null)) return $cached['scope'];

        $scope = $calculate();
        if (strlen(wp_json_encode($scope, JSON_THROW_ON_ERROR)) <= 900000) {
            set_transient($key, ['signature' => $signature, 'scope' => $scope], DAY_IN_SECONDS);
        }
        return $scope;
    }
}
