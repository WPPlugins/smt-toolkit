<?php
if (!defined('ABSPATH')) exit;

/** A non-autoloaded outbox row per WooCommerce object. A newer edit invalidates an older acknowledgement. */
final class SMTTOOL_CRM_Product_Changes {
    private const PREFIX = 'smttool_crm_dirty_product_';

    private static array $pending=[];

    public static function init(): void {
        add_action('shutdown',[self::class,'flush'],PHP_INT_MAX);
        add_action('smttool_discount_batch_refreshed', [self::class,'flush'], 10, 0);
        add_action('smttool_crm_retry_product_changes',[self::class,'retry']);
        foreach (['save_post_product','save_post_product_variation','trashed_post','untrashed_post'] as $hook)
            add_action($hook, [self::class,'mark']);
        foreach (['woocommerce_new_product','woocommerce_update_product','woocommerce_new_product_variation',
            'woocommerce_update_product_variation','woocommerce_product_set_stock_status','woocommerce_variation_set_stock_status'] as $hook)
            add_action($hook,[self::class,'mark']);
        add_action('deleted_post',static function($id,$post) {
            if(in_array($post->post_type,['product','product_variation'],true)) self::retry([(int)$id=>false]);
        },10,2);
        foreach (['added_post_meta','updated_post_meta','deleted_post_meta'] as $hook)
            add_action($hook, static function($metaId,$id,$key) {
                if (!in_array($key, ['_edit_lock','_edit_last'], true)) self::mark($id);
            }, 10, 3);
        add_action('set_object_terms', [self::class,'mark']);
        add_action('deleted_term_relationships', [self::class,'mark']);
        add_action('edited_term', static function($termId,$taxonomyId,$taxonomy) {
            if (!is_object_in_taxonomy('product',$taxonomy)) return;
            $ids=get_objects_in_term($termId,$taxonomy);
            if (!is_wp_error($ids)) {
                foreach (array_chunk($ids, 100) as $chunk) {
                    _prime_post_caches($chunk, false, false);
                    foreach ($chunk as $id) self::mark($id);
                }
            }
        }, 10, 3);
        foreach (['woocommerce_product_set_stock','woocommerce_variation_set_stock'] as $hook)
            add_action($hook, static function($product) { self::mark($product->get_id()); });
        add_action('rest_api_init', static function() {
            register_rest_route('smt-crm/v1','/products/changes',[
                'methods'=>'GET','permission_callback'=>[SMTTOOL_CRM_Export::class,'allowed'],'callback'=>[self::class,'read'],
            ]);
            register_rest_route('smt-crm/v1','/products/changes/ack',[
                'methods'=>'POST','permission_callback'=>[SMTTOOL_CRM_Product_Sync::class,'can_write'],'callback'=>[self::class,'ack'],
            ]);
        });
    }

    public static function mark($id): void {
        $id=(int)$id;
        $type=get_post_type($id);
        if (!in_array($type,['product','product_variation'],true)) return;
        self::record($id,$type==='product');
    }

    private static function record(int $id,bool $expand):void {
        // Keep a bounded batch. Deletes are recorded synchronously as the post is already gone.
        self::$pending[$id] = $expand || !empty(self::$pending[$id]);
        if (count(self::$pending) >= 100 || did_action('shutdown')) self::flush();
    }

    public static function flush(): void {
        $work = self::$pending;
        self::$pending = [];
        if ($work) self::retry($work);
    }

    public static function retry(array $work):void {
        global $wpdb;
        try{
            $ids=array_keys($work);
            foreach(array_chunk(array_keys(array_filter($work)),100) as $parents){
                $params=implode(',',array_fill(0,count($parents),'%d'));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read current child IDs for the outbox. The list contains only generated %d placeholders.
                $children=$wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE post_parent IN ($params) AND post_type='product_variation'",array_merge([$wpdb->posts],$parents)));
                if ($wpdb->last_error!=='') throw new RuntimeException('Could not read changed product variations.');
                array_push($ids,...$children);
            }
            self::enqueue(array_values(array_unique($ids)));
        }catch(Throwable $error){
            $result=wp_schedule_single_event(time()+60,'smttool_crm_retry_product_changes',[$work],true);
            if(is_wp_error($result)&&$result->get_error_code()!=='duplicate_event')
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- An outbox write and its scheduled retry both failed. Keep this operational signal even when WooCommerce logging is unavailable.
                error_log('CRM Integration: product queue retry unavailable. Weekly reconciliation will recover.');
        }
    }

    private static function enqueue(array $ids): void {
        global $wpdb;
        foreach (array_chunk($ids,100) as $chunk) {
            $rows=implode(',',array_fill(0,count($chunk),"(%s,%s,'no')"));
            $args=[$wpdb->options];
            foreach ($chunk as $productId) {
                $args[]=self::PREFIX.$productId;
                $args[]=wp_generate_uuid4();
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Atomic outbox upsert. Each generated tuple binds its option name and revision separately.
            if ($wpdb->query($wpdb->prepare("INSERT INTO %i (option_name,option_value,autoload) VALUES $rows ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",$args))===false) throw new RuntimeException('Could not record CRM product change.');
        }
    }

    public static function read() {
        self::flush();
        global $wpdb;
        if (!function_exists('wc_get_product')) return new WP_Error('crm_changes_read','WooCommerce is unavailable.',['status'=>503]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acknowledgeable revision tokens must be read from the live outbox.
        $rows=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM {$wpdb->options}
            WHERE option_name LIKE %s ORDER BY option_name LIMIT 101",$wpdb->esc_like(self::PREFIX).'%'),ARRAY_A);
        if ($wpdb->last_error!=='') return new WP_Error('crm_changes_read','Could not read product changes.',['status'=>503]);
        $items=[];
        foreach (array_slice($rows,0,100) as $row) {
            $id=(int)substr($row['option_name'],strlen(self::PREFIX));
            $product=wc_get_product($id);
            if ($wpdb->last_error!=='') return new WP_Error('crm_changes_read','Could not read changed product.',['status'=>503]);
            $statuses=['publish','private','draft','pending','future'];
            if (!$product) {
                $post=get_post($id);
                if ($wpdb->last_error!=='' || ($post && in_array($post->post_type,['product','product_variation'],true)
                    && in_array($post->post_status,$statuses,true))) {
                    return new WP_Error('crm_changes_read','Could not load an existing changed product.',['status'=>503]);
                }
            }
            $present=$product && in_array($product->get_status('edit'),$statuses,true);
            $items[]=['id'=>$id,'token'=>$row['option_value'],'sku'=>$present?(string)$product->get_sku('edit'):'',
                'type'=>$present?$product->get_type():'deleted'];
        }
        $response=new WP_REST_Response(['items'=>$items,'hasMore'=>count($rows)>100]);
        $response->header('Cache-Control','no-store, private');
        return $response;
    }

    public static function ack(WP_REST_Request $request) {
        self::flush();
        global $wpdb;
        $items=$request->get_json_params()['items']??null;
        if (!is_array($items)||!array_is_list($items)||!$items||count($items)>100)
            return new WP_Error('crm_changes_ack','Invalid acknowledgement.',['status'=>400]);
        $pairs=implode(',',array_fill(0,count($items),'(%s,%s)'));
        $args=[$wpdb->options];
        foreach ($items as $item) {
            if (!is_int($item['id']??null)||$item['id']<1||!is_string($item['token']??null)||!wp_is_uuid($item['token'],4))
                return new WP_Error('crm_changes_ack','Invalid change token.',['status'=>400]);
            $args[]=self::PREFIX.$item['id'];$args[]=$item['token'];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Match each bound option name and token in one delete so a stale acknowledgement preserves a newer edit.
        if ($wpdb->query($wpdb->prepare("DELETE FROM %i WHERE (option_name,option_value) IN ($pairs)",$args))===false)
            return new WP_Error('crm_changes_ack','Could not acknowledge product changes.',['status'=>503]);
        return ['ok'=>true];
    }
}
