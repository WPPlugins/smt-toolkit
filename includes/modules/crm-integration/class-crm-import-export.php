<?php
require_once __DIR__.'/class-crm-line-sku.php';
require_once __DIR__.'/class-crm-promotion-cache.php';
if(!defined('ABSPATH'))exit;
/** Read-only source documents for the CRM inbox. Never marks Woo orders paid or fulfilled. */
final class SMTTOOL_CRM_Import_Export {
    public static function init(): void {
        SMTTOOL_CRM_Promotion_Cache::init();
        add_action('rest_api_init',static function():void{
            register_rest_route('smt-crm/v1','/orders/read',['methods'=>'POST','permission_callback'=>[SMTTOOL_CRM_Export::class,'allowed'],'callback'=>[self::class,'read_order']]);
            foreach(['orders','promotions'] as $route)register_rest_route('smt-crm/v1','/'.$route,[
                'methods'=>'GET','permission_callback'=>[SMTTOOL_CRM_Export::class,'allowed'],'callback'=>[self::class,$route],
                'args'=>['after'=>['default'=>0,'validate_callback'=>static fn($v)=>ctype_digit((string)$v)&&strlen((string)$v)<16]],
            ]);
        });
    }
    public static function read_order(WP_REST_Request $request){
        $id=$request->get_json_params()['id']??null;
        if(!is_int($id)||$id<=0||!($order=wc_get_order($id)))return new WP_Error('crm_order_missing','Order unavailable.',['status'=>404]);
        $row=self::snapshot($order);
        if(($request->get_json_params()['bounded']??false)===true&&strlen(wp_json_encode($row))+33>900000)
            return self::response(['id'=>$id,'revision'=>$row['revision'],'sourceError'=>'order_too_large']);
        return self::response($row);
    }
    private static function response(array $data): WP_REST_Response {$r=new WP_REST_Response($data);$r->header('Cache-Control','no-store, private');return $r;}
    private static function paid($order):bool {
        // CRM completion means the order is settled, unless it was explicitly
        // exported as fulfilled but unpaid. Refunds always require review.
        if((float)$order->get_total_refunded()!==0.0)return false;
        if($order->get_status()==='completed'&&$order->get_meta('_smt_crm_fulfilled_unpaid')!=='yes')return true;
        if(!$order->get_date_paid()||!$order->is_paid()||(float)$order->get_total_refunded()!==0.0)return false;
        if(in_array($order->get_payment_method(),['smttool_monopay','smttool_liqpay'],true))
            return $order->get_meta('_smttool_payment_status')==='paid'&&$order->get_meta('_smttool_paid_reference')!==''&&$order->get_transaction_id()!=='';
        return $order->get_meta('_smt_crm_fulfilled_unpaid')!=='yes'||$order->get_transaction_id()!=='';
    }
    public static function snapshot($order):array {
        require_once __DIR__.'/class-crm-delivery.php';
        $lines=[];
        foreach($order->get_items('line_item') as $line){
            $item=['sku'=>SMTTOOL_CRM_Line_Sku::read($line),'name'=>(string)$line->get_name(),'quantity'=>(float)$line->get_quantity(),
                'subtotal'=>(float)$line->get_subtotal()+(float)$line->get_subtotal_tax(),'total'=>(float)$line->get_total()+(float)$line->get_total_tax()];
            $regular=$line->get_meta('_smt_crm_regular_unit_incl_tax');
            if(is_numeric($regular) && (float)$regular>0)
                $item['regularSubtotal']=max($item['subtotal'],round((float)$regular*$item['quantity'],2));
            $lines[]=$item;
        }
        $row=['id'=>$order->get_id(),'number'=>(string)$order->get_order_number(),'status'=>$order->get_status(),'currency'=>$order->get_currency(),
            'createdUtc'=>$order->get_date_created()->date('c'),'customerId'=>$order->get_customer_id(),
            'customerName'=>trim($order->get_billing_first_name().' '.$order->get_billing_last_name()),'email'=>$order->get_billing_email(),'phone'=>$order->get_billing_phone(),
            'shipping'=>wp_strip_all_tags(str_replace('<br/>',', ',$order->get_formatted_shipping_address())).' · '.$order->get_shipping_method(),
            'paymentMethod'=>$order->get_payment_method(),'notes'=>$order->get_customer_note(),'total'=>(float)$order->get_total(),
            // CRM business rule: completed orders count as paid; other statuses require payment evidence.
            'paid'=>self::paid($order),'sourceCrmId'=>(string)$order->get_meta('_smt_crm_order_id'),
            'paidUtc'=>$order->get_date_paid()?$order->get_date_paid()->date('c'):null,
            'paymentReference'=>(string)$order->get_transaction_id(),
            'shippingTotal'=>(float)$order->get_shipping_total()+(float)$order->get_shipping_tax(),'lines'=>$lines,
            'shippingMethods'=>array_values(array_map(static fn($item)=>(string)$item->get_method_id(),$order->get_items('shipping'))),
            'delivery'=>SMTTOOL_CRM_Delivery::order($order),
            'bonusAmount'=>max(0,(float)(class_exists('SMTTOOL_Rewards_Refunds')?SMTTOOL_Rewards_Refunds::funded_redemption($order):$order->get_meta('_smttool_rewards_redeemed')))];
        $row['revision']=hash('sha256',wp_json_encode($row));
        return $row;
    }
    public static function orders(WP_REST_Request $request) {
        require_once __DIR__.'/class-crm-delivery.php';
        try{
            $after=(int)$request->get_param('after');
            // WC CRUD query supports both HPOS and legacy post storage.
            $query=['type'=>'shop_order','limit'=>51,'offset'=>$after,'orderby'=>'ID','order'=>'ASC','status'=>array_keys(wc_get_order_statuses())];
            foreach(['createdFrom','createdUntil','modifiedFrom'] as $key){$v=$request->get_param($key);if($v!==null&&(!ctype_digit((string)$v)||(int)$v<1))throw new InvalidArgumentException('Invalid date range');}
            if($request->get_param('createdFrom'))$query['date_created']=(string)$request->get_param('createdFrom').'...'.(string)($request->get_param('createdUntil')?:time());
            if($request->get_param('modifiedFrom'))$query['date_modified']='>='.(string)$request->get_param('modifiedFrom');
            $seek=$request->get_param('afterId');
            if($seek!==null){
                $until=$request->get_param('modifiedUntil');$from=$request->get_param('modifiedFrom');
                if(!ctype_digit((string)$seek)||!ctype_digit((string)$until)||!$from)throw new InvalidArgumentException('Invalid order cursor');
                global $wpdb;
                $hpos=class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)&&\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
                $table=$hpos?$wpdb->prefix.'wc_orders':$wpdb->posts;
                $type=$hpos?'type':'post_type';$status=$hpos?'status':'post_status';$modified=$hpos?'date_updated_gmt':'post_modified_gmt';
                $statuses=array_keys(wc_get_order_statuses());$placeholders=implode(',',array_fill(0,count($statuses),'%s'));
                $orders=[];
                if ($statuses) {
                    $args=array_merge([$table,$type,'shop_order',(int)$seek,$modified,gmdate('Y-m-d H:i:s',(int)$from),gmdate('Y-m-d H:i:s',(int)$until),$status],$statuses);
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Live order cursor. Eight fixed arguments and one bound string per registered status match the generated IN list.
                    $orders=$wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE %i=%s AND id>%d AND %i BETWEEN %s AND %s AND %i IN ($placeholders) ORDER BY id LIMIT 51",$args));
                    if($wpdb->last_error!=='')throw new RuntimeException('Order cursor unavailable.');
                }
            }else $orders=wc_get_orders($query);
            $items=[];$bytes=32;
            foreach(array_slice($orders,0,50) as $order){
                if($seek!==null){
                    $sourceId=(int)$order;$order=wc_get_order($sourceId);
                    if(!$order){$items[]=['id'=>$sourceId,'sourceError'=>'order_unavailable'];continue;}
                }
                $row=self::snapshot($order);
                $size=strlen(wp_json_encode($row))+1;
                if($size+32>900000&&$seek!==null){
                    $row=['id'=>(int)$row['id'],'revision'=>$row['revision'],'sourceError'=>'order_too_large'];
                    $size=strlen(wp_json_encode($row))+1;
                }
                if($bytes+$size>900000){if(!$items)throw new RuntimeException('Order exceeds the import size limit.');break;}
                $items[]=$row;$bytes+=$size;
            }
            $page=['items'=>$items,'nextAfter'=>$after+count($items),'hasMore'=>count($orders)>count($items)];
            if($seek!==null)$page['nextId']=$items?(int)end($items)['id']:(int)$seek;
            return self::response($page);
        }catch(Throwable $e){return new WP_Error('crm_orders_failed','Could not read complete order data.',['status'=>503]);}
    }
    public static function promotions(WP_REST_Request $request) {
        if(!class_exists('SMTTOOL_Discounts_Module'))return new WP_Error('crm_promotions_disabled','Discounts module is disabled.',['status'=>503]);
        global $wpdb;$after=(int)$request->get_param('after');$stage='profiles';$profileId=0;
        try{
            $discount=SMTTOOL_Discounts_Module::get_profiles_table();$promo=SMTTOOL_Discounts_Module::get_promo_profiles_table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded live export of custom tables; cached profiles can disagree with their rules.
            $rows=$wpdb->get_results($wpdb->prepare("SELECT id*2 AS cursor_id,id,'discount' AS kind FROM %i WHERE id*2>%d UNION ALL SELECT id*2+1 AS cursor_id,id,'promo' AS kind FROM %i WHERE id*2+1>%d ORDER BY cursor_id LIMIT 51",$discount,$after,$promo,$after),ARRAY_A);
            if($wpdb->last_error!=='')throw new RuntimeException('Profiles query failed.');
            $items=[];$bytes=32;
            $version = SMTTOOL_CRM_Promotion_Cache::catalog_version();
            $skus = null;
            foreach(array_slice($rows,0,50) as $row){
                $stage='profile';$profileId=(int)$row['cursor_id'];
                $table=$row['kind']==='discount'?$discount:$promo;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live custom-table profile for the bounded CRM export.
                $profile=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$table,$row['id']),ARRAY_A);
                if(!$profile||$wpdb->last_error!=='')throw new RuntimeException('Profile changed during export.');
                $configuration=['profile'=>$profile];
                $tables=$row['kind']==='discount'?['rules'=>SMTTOOL_Discounts_Module::get_rules_table()]:['conditions'=>SMTTOOL_Discounts_Module::get_promo_conditions_table(),'rewards'=>SMTTOOL_Discounts_Module::get_promo_rewards_table()];
                $stage='rules';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live, bounded custom-table rules; identifier and ID are prepared.
                foreach($tables as $key=>$child){$children=$wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE profile_id=%d ORDER BY id LIMIT 1001",$child,$row['id']),ARRAY_A);if($wpdb->last_error!==''||count($children)>1000)throw new RuntimeException('Profile rules unavailable or too large.');$configuration[$key]=$children;}
                $stage='scope';
                $configuration['crm'] = SMTTOOL_CRM_Promotion_Cache::scope($profileId, $version, $configuration,
                    static function () use ($row, $configuration, &$skus) {
                        return self::promotion_scope($row['kind'], $configuration, $skus);
                    });
                $stage='size';
                $item=['id'=>(int)$row['cursor_id'],'kind'=>$row['kind'],'title'=>(string)$profile['title'],'dateStart'=>(string)($profile['date_start']??''),'dateEnd'=>(string)($profile['date_end']??''),'enabled'=>(bool)$profile['enabled'],'configuration'=>$configuration];
                $size=strlen(wp_json_encode($item))+1;if($bytes+$size>900000){if(!$items)throw new RuntimeException('Promotion too large.');break;}
                $items[]=$item;$bytes+=$size;
            }
            $stage='response';
            return self::response(['items'=>$items,'nextAfter'=>$items?end($items)['id']:$after,'hasMore'=>count($rows)>count($items)]);
        }catch(Throwable $e){
            // Keep details on the server; only a fixed stage code crosses the API boundary.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational CRM failure diagnostics, not debug output to the API caller.
            error_log(sprintf('[SMT CRM promotions] stage=%s profile=%d after=%d %s at %s:%d: %s',$stage,$profileId,$after,get_class($e),basename($e->getFile()),$e->getLine(),str_replace(["\r","\n"],' ',substr($e->getMessage(),0,1000))));
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Server-only database failure diagnostics for support.
            if(in_array($stage,['profiles','profile','rules'],true)&&$wpdb->last_error!=='')error_log('[SMT CRM promotions] database_error='.str_replace(["\r","\n"],' ',substr($wpdb->last_error,0,1000)));
            return new WP_Error('crm_promotions_'.$stage,'Could not read complete promotion profiles.',['status'=>503]);
        }
    }
    /** Use the stock CPT representation for standard types. Respect custom SKU getters and stores. */
    private static function catalog_skus(array $ids): array {
        $skus = [];
        // Custom product classes, stores and read filters retain the WooCommerce getter.
        $native = [];
        if (!has_action('woocommerce_product_read')) {
            $stores = [
                'simple' => ['WC_Product_Simple', 'WC_Product_Data_Store_CPT'],
                'external' => ['WC_Product_External', 'WC_Product_Data_Store_CPT'],
                'grouped' => ['WC_Product_Grouped', 'WC_Product_Grouped_Data_Store_CPT'],
                'variable' => ['WC_Product_Variable', 'WC_Product_Variable_Data_Store_CPT'],
                'variation' => ['WC_Product_Variation', 'WC_Product_Variation_Data_Store_CPT'],
            ];
            foreach ($stores as $type => [$class, $store]) {
                $prefix = $type === 'variation' ? 'woocommerce_product_variation_get_' : 'woocommerce_product_get_';
                if (!has_filter($prefix . 'sku') && WC_Data_Store::load('product-' . $type)->get_current_class_name() === $store) {
                    $native[$type] = $class;
                }
            }
        }
        foreach (array_chunk($ids, 200) as $batch) {
            _prime_post_caches($batch, true, true);
            $parents = array_filter(array_map('wp_get_post_parent_id', $batch));
            if ($parents) update_meta_cache('post', array_unique($parents));
            foreach ($batch as $id) {
                $type = WC_Product_Factory::get_product_type($id);
                if (isset($native[$type]) && $native[$type] === WC_Product_Factory::get_product_classname($id, $type)) {
                    if ($type === 'variable') continue;
                    $sku = get_post_meta($id, '_sku', true);
                    if ($type === 'variation' && empty($sku)) {
                        $sku = get_post_meta(wp_get_post_parent_id($id), '_sku', true);
                    }
                } else {
                    $product = wc_get_product($id);
                    if (!$product || $product->is_type('variable')) continue;
                    $sku = $product->get_sku();
                }
                $sku = trim((string) $sku);
                if ($sku !== '') $skus[(int) $id] = $sku;
            }
        }
        return $skus;
    }

    private static function promotion_scope(string $kind,array $configuration,?array &$skus): array {
        require_once __DIR__.'/class-crm-promotion-scope.php';
        if($skus===null){
            $skus=[];$ids=SMTTOOL_Discounts_Module::get_all_product_ids();
            if(count($ids)>100000)throw new RuntimeException('Promotion catalog exceeds export limit.');
            $skus = self::catalog_skus($ids);
        }
        $ids=array_keys($skus);$scope=[];$rewards=[];
        if($kind==='discount'){
            foreach (array_chunk($ids, 200) as $batch) {
                foreach (SMTTOOL_CRM_Discount_Scope::product_ids($batch, $configuration['profile'], $configuration['rules'] ?? []) as $id) {
                    $scope[] = $skus[$id];
                }
            }
        }else{
            foreach($ids as $id)if(SMTTOOL_CRM_Promo_Scope::qualifies($id,$configuration['conditions']??[]))$scope[]=$skus[$id];
            foreach($configuration['rewards']??[] as $reward){
                $targets=[];foreach($ids as $id)if(SMTTOOL_CRM_Promo_Scope::reward_matches($id,$reward))$targets[]=$skus[$id];
                $rewards[]=['skus'=>array_values(array_unique($targets)),'percent'=>(float)($reward['discount_percent']??100),'limited'=>($reward['reward_type']??'product')==='product'];
            }
        }
        return ['skus'=>array_values(array_unique($scope)),'rewards'=>$rewards];
    }
}
