<?php
if (!defined('ABSPATH')) exit;

final class SMTTOOL_CRM_Feed_Revisions {
    private static array $customers = [];

    public static function init(): void {
        add_action('shutdown', [self::class, 'flush'], PHP_INT_MAX);
        foreach (['user_register','profile_update','deleted_user','set_user_role','add_user_role','remove_user_role','smttool_crm_customer_changed'] as $hook)
            add_action($hook,[self::class,'customer_changed']);
        foreach (['added_user_meta','updated_user_meta','deleted_user_meta'] as $hook)
            add_action($hook,static function($ignored,$id,$key){
                if (str_starts_with($key,'billing_') || str_starts_with($key,'shipping_') ||
                    in_array($key,['_smttool_rewards_enrolled','_smttool_rewards_balance','_smttool_rewards_birthday',
                        '_smttool_ul_level_id','_smttool_ul_version','_smttool_ul_updated'],true)) self::customer_changed((int)$id);
            },10,3);
        add_action('smttool_discounts_promotions_changed',static function(){
            update_option('smttool_crm_offer_revision',wp_generate_uuid4(),false);
        });
        add_action('rest_api_init',static function(){
            register_rest_route('smt-crm/v1','/feed-revisions',['methods'=>'GET',
                'permission_callback'=>[SMTTOOL_CRM_Export::class,'allowed'],'callback'=>[self::class,'read']]);
        });
    }
    private const CUSTOMER_PREFIX = 'smttool_crm_changed_customer_';

    public static function customer_changed(int $id): void {
        if ($id <= 0) return;
        self::$customers[$id] = true;
        if (count(self::$customers) >= 100 || did_action('shutdown')) self::flush();
    }

    public static function flush(): void {
        $ids = array_keys(self::$customers);
        self::$customers = [];
        foreach ($ids as $id) self::write_cursor($id);
    }

    private static function write_cursor(int $id): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic REPLACE gives each change a new cursor while keeping one private row per user.
        $saved=$wpdb->replace($wpdb->options,['option_name'=>self::CUSTOMER_PREFIX.$id,
            'option_value'=>(string)$id,'autoload'=>'no'],['%s','%s','%s']);
        if ($saved===false) update_option('smttool_crm_customer_revision',wp_generate_uuid4(),false);
    }

    public static function changed_ids(int $after,int $since,int $through): array {
        self::flush();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A newer change can move a user out of this cursor window between page requests.
        return (array)$wpdb->get_col($wpdb->prepare(
            'SELECT CAST(option_value AS UNSIGNED) AS user_id FROM %i WHERE option_id > %d AND option_id <= %d
             AND option_name LIKE %s AND CAST(option_value AS UNSIGNED) > %d ORDER BY user_id LIMIT 101',
            $wpdb->options,$since,$through,$wpdb->esc_like(self::CUSTOMER_PREFIX).'%', $after));
    }
    public static function read() {
        self::flush();
        SMTTOOL_CRM_Product_Changes::flush();
        SMTTOOL_CRM_Promotion_Cache::flush();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Report the current outbox state immediately after enqueue or acknowledgement.
        $pending=$wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE option_name LIKE %s LIMIT 1",
            $wpdb->options,$wpdb->esc_like('smttool_crm_dirty_product_').'%'));
        if($wpdb->last_error!=='')return new WP_Error('crm_feed_read','Feed unavailable.',['status'=>503]);
        $day=wp_date('Y-m-d');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The sync client needs the latest committed customer cursor on every poll.
        $head=(int)$wpdb->get_var($wpdb->prepare('SELECT MAX(option_id) FROM %i WHERE option_name LIKE %s',
            $wpdb->options,$wpdb->esc_like(self::CUSTOMER_PREFIX).'%'));
        if($wpdb->last_error!=='')return new WP_Error('crm_feed_read','Feed unavailable.',['status'=>503]);
        $scope=hash('sha256',wp_json_encode([$day,get_option('smttool_crm_customer_revision','initial'),
            get_option('smttool_user_levels_version',''),get_option('smttool_modules',[]),
            get_option('smttool_rewards',[]),get_option('active_plugins',[])]));
        $promo=hash('sha256',wp_json_encode([$day,get_option('smttool_crm_offer_revision','initial'),
            get_option('smttool_crm_promotion_catalog_version','initial'),get_option('smttool_modules',[])]));
        $response=new WP_REST_Response(['protocol'=>1,'customers'=>hash('sha256',$scope.'|'.$head),
            'customerScope'=>$scope,'customerHead'=>$head,'promotions'=>$promo,'productsPending'=>(bool)$pending]);
        $response->header('Cache-Control','no-store, private');
        return $response;
    }
}
