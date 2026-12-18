<?php
if (!defined('ABSPATH')) exit;
// Discount exports use the same rule composition as the storefront recalculation.
final class SMTTOOL_CRM_Discount_Scope extends SMTTOOL_Discounts_Cron {
    public static function product_ids(array $ids,array $profile,array $rules): array {
        return parent::crm_profile_product_ids($ids, $profile, $rules);
    }
}
final class SMTTOOL_CRM_Promo_Scope extends SMTTOOL_Discounts_Promo {
    public static function qualifies(int $id,array $conditions): bool {
        $parent=(int)wp_get_post_parent_id($id);
        return parent::cart_item_qualifies(['product_id'=>$parent?:$id,'variation_id'=>$parent?$id:0],$conditions);
    }
    public static function reward_matches(int $id,array $reward): bool {
        $parent=(int)wp_get_post_parent_id($id);$pid=$parent?:$id;
        $values=json_decode($reward['values_json']??'[]',true);if(!is_array($values))return false;
        $type=$reward['reward_type']??'product';
        if($type==='product'){$ids=array_map(static fn($v)=>(int)($v['id']??0),$values);return in_array($id,$ids,true)||in_array($pid,$ids,true);}
        if($type==='category_discount')return parent::product_in_categories($pid,array_map(static fn($v)=>(int)($v['id']??0),$values));
        if($type==='attribute_discount')return parent::product_has_attribute_values($pid,array_column($values,'id'));
        return false;
    }
}
