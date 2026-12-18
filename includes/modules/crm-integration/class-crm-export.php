<?php
if (!defined('ABSPATH')) exit;

/** Read-only CRM endpoints. Dedicated capability; no product selection rules are rerun. */
final class SMTTOOL_CRM_Export {
    public static function init(): void {
        require_once __DIR__.'/class-crm-feed-revisions.php';
        SMTTOOL_CRM_Feed_Revisions::init();
        add_action('rest_api_init', static function (): void {
            register_rest_route('smt-crm/v1', '/health', [
                'methods'=>'GET', 'permission_callback'=>[self::class,'allowed'],
                'callback'=>[self::class,'health'],
            ]);
            register_rest_route('smt-crm/v1', '/discount-memberships', [
                'methods'=>'GET', 'permission_callback'=>[self::class,'allowed'],
                'callback'=>[self::class,'discount_memberships'],
                'args'=>['after'=>['default'=>0,'validate_callback'=>static fn($value)=>ctype_digit((string)$value)&&strlen((string)$value)<19]],
            ]);
            register_rest_route('smt-crm/v1', '/customers', [
                'methods'=>'GET','permission_callback'=>[self::class,'allowed'],'callback'=>[self::class,'customers'],
                'args'=>['after'=>['default'=>0,'validate_callback'=>static fn($v)=>ctype_digit((string)$v)&&strlen((string)$v)<19]],
            ]);
            register_rest_route('smt-crm/v1','/customers/states',['methods'=>'POST','permission_callback'=>[self::class,'allowed'],'callback'=>[self::class,'customer_states']]);
            register_rest_route('smt-crm/v1', '/products', [
                'methods'=>'GET','permission_callback'=>[self::class,'allowed'],'callback'=>[self::class,'products'],
                'args'=>['after'=>['default'=>0,'validate_callback'=>static fn($v)=>ctype_digit((string)$v)&&strlen((string)$v)<19]],
            ]);
        });
    }
    public static function allowed(): bool {
        return SMTTOOL_Data_Provider::is_module_enabled('crm_integration') && current_user_can('smttool_crm_read');
    }
    public static function customer_states(WP_REST_Request $request) {
        global $wpdb;
        $ids=$request->get_json_params()['ids']??null;
        if(!is_array($ids)||!array_is_list($ids)||count($ids)<1||count($ids)>100||count(array_unique($ids,SORT_REGULAR))!==count($ids))return new WP_Error('crm_customer_ids','Invalid customer IDs.',['status'=>400]);
        $items=[];
        foreach($ids as $id){
            if(!is_int($id)||$id<=0)return new WP_Error('crm_customer_ids','Invalid customer ID.',['status'=>400]);
            $wpdb->last_error='';$user=get_userdata($id);
            if($wpdb->last_error!=='')return new WP_Error('crm_customer_states_unavailable','Could not verify customer registration.',['status'=>503]);
            $registered=$user&&array_values((array)$user->roles)===['customer'];
            $items[]=['id'=>$id,'registered'=>(bool)$registered,'deleted'=>!$user];
        }
        return self::response(['items'=>$items]);
    }
    public static function health(?WP_REST_Request $request=null): WP_REST_Response {
        if ($request?->get_param('probe')==='1') return self::response(['protocol'=>1,'pluginVersion'=>SMTTOOL_VERSION]);
        return self::response(['protocol'=>1,'pluginVersion'=>SMTTOOL_VERSION,
            'discountMemberships'=>class_exists('SMTTOOL_Discounts_Module'),'promoMemberships'=>class_exists('SMTTOOL_Discounts_Module'),
            'timezone'=>wp_timezone_string(),'priceFields'=>self::price_fields(),'paymentMethods'=>self::payment_methods(),
            'productMetaFields'=>self::product_meta_fields()]);
    }
    private static function product_meta_fields(): array {
        if(!is_callable(['SMTTOOL_Data_Provider','get_custom_fields']))return [];
        $fields=[];
        foreach(SMTTOOL_Data_Provider::get_custom_fields() as $field) {
            if(!is_array($field)||!is_string($field['key']??null)||$field['key']==='')continue;
            $key='_smttool_cf_'.$field['key'];
            if(!preg_match('/^[A-Za-z_][A-Za-z0-9_\-]{0,99}$/D',$key)||preg_match('/password|secret|token|credential/i',$key))continue;
            $label=wp_strip_all_tags((string)($field['label']??$field['key']));
            $fields[$key]=['key'=>'meta_data:'.$key,'title'=>($label!==''?$label:$field['key']).' ('.$key.')'];
            if(count($fields)>=100)break;
        }
        return array_values($fields);
    }
    private static function payment_methods(): array {
        $items=[];
        $manager=function_exists('WC')?WC()?->payment_gateways():null;
        if($manager)foreach($manager->payment_gateways() as $id=>$gateway)
            if($gateway->enabled==='yes')$items[]=['key'=>'payment_method:'.$id,'title'=>'Оплата: '.wp_strip_all_tags($gateway->get_title()).' ('.$id.')'];
        return $items;
    }
    private static function price_fields(): array {
        $result=[];
        if(class_exists('SMTTOOL_Role_Pricing_Engine'))foreach(SMTTOOL_Role_Pricing_Engine::get_roles_config() as $key=>$config)
            if(!empty($config['enabled'])&&($config['price_type']??'')==='fixed')$result[]=['key'=>'role_price:'.$key,'title'=>'Ціна: '.($config['label']??$key)];
        return $result;
    }
    public static function discount_memberships(WP_REST_Request $request) {
        if (!class_exists('SMTTOOL_Discounts_Module')) return new WP_Error('crm_discounts_unavailable',__('Discounts module is disabled.', 'smt-toolkit'),['status'=>503]);
        global $wpdb;
        $after=(int)$request->get_param('after');
        // Cursor by stable product/variation ID. EXISTS avoids duplicate metadata rows multiplying the page.
        // Prepared, bounded keyset query; read current membership IDs so CRM does not reuse stale export pages.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No core query supports this ID cursor plus EXISTS; post metadata is primed below.
        $ids=$wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID > %d AND p.post_type IN ('product','product_variation')
             AND p.post_status = 'publish' AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m
             WHERE m.post_id=p.ID AND m.meta_key=%s AND m.meta_value <> '') ORDER BY p.ID ASC LIMIT 101",
            $after, SMTTOOL_Discounts_Module::META_ACTIVE_PROFILE));
        if($wpdb->last_error!=='') return new WP_Error('crm_read_failed',__('Could not read discount memberships.', 'smt-toolkit'),['status'=>503]);
        $hasMore=count($ids)>100;$ids=array_slice($ids,0,100);$items=[];$profiles=[];
        if($ids) update_meta_cache('post',$ids);
        foreach($ids as $id){
            $id=(int)$id;$profileId=(int)get_post_meta($id,SMTTOOL_Discounts_Module::META_ACTIVE_PROFILE,true);
            if(!array_key_exists($profileId,$profiles))$profiles[$profileId]=SMTTOOL_Discounts_Module::get_profile($profileId);
            $profile=$profiles[$profileId];
            $items[]=['productId'=>$id,'sku'=>(string)get_post_meta($id,'_sku',true),'profileId'=>$profileId,
                'title'=>(string)($profile['title']??''),'dateStart'=>(string)($profile['date_start']??''),
                'dateEnd'=>(string)($profile['date_end']??''),'timeStart'=>(string)($profile['time_start']??''),
                'timeEnd'=>(string)($profile['time_end']??''),'enabled'=>(bool)($profile['enabled']??false),
                'profileMissing'=>!is_array($profile)];
        }
        return self::response(['items'=>$items,'nextAfter'=>$ids?(int)end($ids):$after,'hasMore'=>$hasMore,
            'timezone'=>wp_timezone_string(),'source'=>'_smttool_discount_active_profile']);
    }
    private static function response(array $data): WP_REST_Response {
        $response=new WP_REST_Response($data);
        $response->header('Cache-Control','no-store, private');
        return $response;
    }

    public static function products(WP_REST_Request $request) {
        global $wpdb;
        if(!function_exists('wc_get_product'))return new WP_Error('crm_products_unavailable','WooCommerce is unavailable.',['status'=>503]);
        $after=(int)$request->get_param('after');
        // Include draft/private objects: unpublished is not the same as missing.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared, bounded ID cursor reads current catalog identity; metadata is cached below, not the export page.
        $rows=$wpdb->get_results($wpdb->prepare("SELECT ID, post_title FROM {$wpdb->posts}
            WHERE ID > %d AND post_type IN ('product','product_variation')
            AND post_status IN ('publish','private','draft','pending','future') ORDER BY ID ASC LIMIT 101",$after),ARRAY_A);
        if($wpdb->last_error!=='')return new WP_Error('crm_read_failed',__('Could not read products.', 'smt-toolkit'),['status'=>503]);
        $more=count($rows)>100;$rows=array_slice($rows,0,100);$items=[];
        if($rows)update_meta_cache('post',array_column($rows,'ID'));
        if($wpdb->last_error!=='')return new WP_Error('crm_read_failed',__('Could not read products.', 'smt-toolkit'),['status'=>503]);
        foreach($rows as $row){
            $product=wc_get_product((int)$row['ID']);
            if($wpdb->last_error!=='')return new WP_Error('crm_read_failed',__('Could not read products.', 'smt-toolkit'),['status'=>503]);
            $items[]=['id'=>(int)$row['ID'],'sku'=>(string)get_post_meta((int)$row['ID'],'_sku',true),'name'=>(string)$row['post_title'],'type'=>$product?$product->get_type():''];
        }
        return self::response(['items'=>$items,'nextAfter'=>$items?$items[count($items)-1]['id']:$after,'hasMore'=>$more]);
    }
    public static function customers(WP_REST_Request $request) {
        require_once __DIR__.'/class-crm-delivery.php';
        global $wpdb;
        $after=(int)$request->get_param('after');
        $requested=$request->get_param('addressFields');
        $address_fields=is_string($requested)&&$requested!==''?explode(',',$requested):[];
        if(($requested!==null&&!is_string($requested))||count($address_fields)>8||
            count(array_unique($address_fields))!==count($address_fields)||
            array_filter($address_fields,static fn($field)=>!preg_match('/^(?:billing|shipping)_(?:country|city|address_[12]|postcode|state)$/D',$field)))
            return new WP_Error('crm_customer_address_fields','Неправильні поля адреси клієнта.',['status'=>400]);
        $since=$request->get_param('changesSince');
        $through=$request->get_param('through');
        if($since!==null && (!ctype_digit((string)$since)||!ctype_digit((string)$through)||(int)$through<(int)$since))
            return new WP_Error('crm_customer_cursor','Invalid change cursor.',['status'=>400]);
        if ($since === null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scan current user IDs by cursor so even a page filtered by role can advance.
            $ids=$wpdb->get_col($wpdb->prepare('SELECT ID FROM %i WHERE ID > %d ORDER BY ID ASC LIMIT 101',$wpdb->users,$after));
        } else {
            $ids=SMTTOOL_CRM_Feed_Revisions::changed_ids($after,(int)$since,(int)$through);
        }
        if($wpdb->last_error!=='')return new WP_Error('crm_read_failed',__('Could not read customers.', 'smt-toolkit'),['status'=>503]);
        $more=count($ids)>100;$ids=array_slice($ids,0,100);$items=[];
        if($ids)update_meta_cache('user',$ids);
        if($wpdb->last_error!=='')return new WP_Error('crm_read_failed',__('Could not read customers.', 'smt-toolkit'),['status'=>503]);
        foreach($ids as $id){
            $id=(int)$id;$user=get_userdata($id);
            if($wpdb->last_error!=='')return new WP_Error('crm_read_failed',__('Could not read customers.', 'smt-toolkit'),['status'=>503]);
            // Mixed privileged/customer roles must never leak into the CRM customer feed.
            if(!$user||array_values((array)$user->roles)!==['customer'])continue;
            $name=trim((string)get_user_meta($id,'billing_first_name',true).' '.(string)get_user_meta($id,'billing_last_name',true));
            $discount=null;$balance=null;$member=null;
            if(class_exists('SMTTOOL_Discounts_User_Levels')){
                $level=SMTTOOL_Discounts_User_Levels::get_user_level($id);
                $discount=max(0,min(100,(float)($level['discount_percent']??0)));
            }
            if(class_exists('SMTTOOL_Rewards_Points')){
                $member=SMTTOOL_Rewards_Points::is_eligible($id);
                $balance=SMTTOOL_Rewards_Points::get_balance($id);
            }
            try{$delivery=SMTTOOL_CRM_Delivery::customer($id,$address_fields);}
            catch(InvalidArgumentException){return new WP_Error('crm_customer_address',__('Could not read customers.', 'smt-toolkit'),['status'=>422]);}
            $items[]=['id'=>$id,'role'=>'customer','name'=>$name!==''?$name:(string)$user->display_name,
                'email'=>(string)$user->user_email,'phone'=>(string)get_user_meta($id,'billing_phone',true),
                'discountPercent'=>$discount,'bonusBalance'=>$balance,'hasDiscount'=>$discount===null?null:$discount>0,'isBonusMember'=>$member,
                'delivery'=>$delivery,'birthday'=>(string)get_user_meta($id,'_smttool_rewards_birthday',true)];
        }
        $result=['items'=>$items,'nextAfter'=>$ids?(int)end($ids):$after,'hasMore'=>$more];
        if($since!==null)$result['changedIds']=array_map('intval',$ids);
        return self::response($result);
    }
}
