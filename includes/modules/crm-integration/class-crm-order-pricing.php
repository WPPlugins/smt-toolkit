<?php
if(!defined('ABSPATH'))exit;

/** A calculation-only cart: no session hooks, cookies or customer cart persistence. */
final class SMTTOOL_CRM_Order_Pricing {
    private static function rows($order,$product,int $quantity):array {
        $original=0;$rewards=[];
        foreach($order->get_items() as $item){
            $p=$item->get_product();if(!$p||$p->get_sku()!==$product->get_sku())continue;
            $original+=(int)$item->get_quantity();$profile=(int)$item->get_meta('_smttool_promo_reward');
            if(!$profile&&(float)$item->get_total()===0.0&&(float)$product->get_price()>0&&class_exists('SMTTOOL_Discounts_Promo')){
                $matches=[];foreach(SMTTOOL_Discounts_Promo::get_all_profiles() as $candidate)foreach(SMTTOOL_Discounts_Promo::get_profile_rewards((int)$candidate['id']) as $reward){
                    if(($reward['reward_type']??'product')!=='product')continue;
                    foreach(json_decode($reward['values_json']??'[]',true)?:[] as $value)if((int)($value['id']??0)===$product->get_id())$matches[(int)$candidate['id']]=true;
                }
                // Plain-text REST error, JSON-encoded by WordPress; HTML escaping would corrupt the SKU.
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                if(count($matches)!==1)throw new InvalidArgumentException('Подарунок '.$product->get_sku().' потребує вибору акції на сайті перед зміною замовлення.');
                $profile=(int)array_key_first($matches);
            }
            if($profile)$rewards[$profile]=($rewards[$profile]??0)+(int)$item->get_quantity();
        }
        // One SKU can contain paid units and a gift. Keep them distinct in the calculation cart.
        $gift=min(array_sum($rewards),max(0,$quantity-max(0,$original-array_sum($rewards))));$rows=[];
        if($quantity>$gift)$rows[]=['quantity'=>$quantity-$gift];
        foreach($rewards as $profile=>$count){$q=min($gift,$count);if($q>0)$rows[]=['quantity'=>$q,'smttool_promo_reward'=>$profile,'smttool_promo_reward_explicit'=>true];$gift-=$q;}
        return $rows;
    }
    public static function capture_promo($item,$key,$values,$order):void {
        foreach(['smttool_promo_reward','smttool_promo_reward_explicit'] as $field)if(isset($values[$field]))$item->add_meta_data('_'.$field,$values[$field],true);
        $product=$values['data']??null;
        if(!$product || (empty($values['smttool_discount']) && empty($values['smttool_promo_reward'])))return;
        $regular=(float)($values['smttool_discount']['regular_price']??$product->get_regular_price());
        if($regular>0){
            $unit=wc_get_price_including_tax($product,['qty'=>1,'price'=>$regular]);
            $item->add_meta_data('_smt_crm_regular_unit_incl_tax',wc_format_decimal($unit,wc_get_rounding_precision()),true);
        }
    }
    public static function replace($order,array $lines,string $request):void {
        $wc=WC();$previous=[$wc->cart,$wc->session,$wc->customer,get_current_user_id()];
        $funded=class_exists('SMTTOOL_Rewards_Points')?(int)$order->get_meta(SMTTOOL_Rewards_Points::ORDER_REDEEMED):0;
        $pointsHook=class_exists('SMTTOOL_Rewards_Frontend')?[SMTTOOL_Rewards_Frontend::class,'apply_redemption_fee']:null;
        $priority=$pointsHook?has_action('woocommerce_cart_calculate_fees',$pointsHook):false;
        foreach($order->get_fees() as $fee)if(!(int)$fee->get_meta('_smttool_points')&&abs((float)$fee->get_total()+(float)$order->get_meta('_smttool_ul_discount_total'))>0.001)
            throw new InvalidArgumentException('Замовлення має додатковий збір або ручну знижку. Звірте їх на сайті перед зміною товарів.');
        try{
            wp_set_current_user($order->get_customer_id());
            $wc->session=new class($order->get_customer_id()) extends WC_Session {public function __construct($customer){$this->_customer_id=(string)$customer;}};
            $wc->customer=new WC_Customer($order->get_customer_id());
            $wc->customer->set_billing_country($order->get_billing_country());$wc->customer->set_billing_postcode($order->get_billing_postcode());
            $wc->customer->set_shipping_country($order->get_shipping_country());$wc->customer->set_shipping_postcode($order->get_shipping_postcode());
            $wc->customer->set_billing_state($order->get_billing_state());$wc->customer->set_billing_city($order->get_billing_city());
            $wc->customer->set_shipping_state($order->get_shipping_state());$wc->customer->set_shipping_city($order->get_shipping_city());
            $cart=new class extends WC_Cart {
                public function __construct(){$this->fees_api=new WC_Cart_Fees();$this->session=new WC_Cart_Session($this);}
                public function get_cart():array{return $this->cart_contents;}
                public function needs_shipping():bool{return false;}
            };
            $wc->cart=$cart;
            foreach($lines as $line){
                $p=wc_get_product(wc_get_product_id_by_sku($line['sku']));
                // Plain-text REST error, JSON-encoded by WordPress; not HTML output.
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                if(!$p||$p->is_type('variable'))throw new InvalidArgumentException('Немає товару сайту: '.$line['sku']);
                $variation=$p->is_type('variation');
                foreach(self::rows($order,$p,(int)$line['quantity']) as $index=>$selection){$key=md5($line['sku'].':'.$index);
                $cart->cart_contents[$key]=$selection+['key'=>$key,'product_id'=>$variation?$p->get_parent_id():$p->get_id(),
                    'variation_id'=>$variation?$p->get_id():0,'variation'=>$variation?$p->get_variation_attributes():[],
                    'data'=>clone $p,'data_hash'=>wc_get_cart_item_data_hash($p)];
                }
            }
            $cart->set_applied_coupons($order->get_coupon_codes());
            // Previously funded points stay funded; never debit them a second time via cart hooks.
            if($priority!==false)remove_action('woocommerce_cart_calculate_fees',$pointsHook,$priority);
            $cart->calculate_totals();
            $settings=class_exists('SMTTOOL_Rewards_Points')?SMTTOOL_Rewards_Points::get_settings():[];
            $base=max(0,$cart->get_cart_contents_total()+$cart->get_cart_contents_tax()+$cart->get_fee_total()+$cart->get_fee_tax());
            $redeemed=min($funded,max(0,(int)floor($base*(float)($settings['max_pay_percentage']??30)/100)));
            if(function_exists('wc_maybe_increase_stock_levels'))wc_maybe_increase_stock_levels($order->get_id());
            foreach(['line_item','fee','coupon'] as $type)foreach($order->get_items($type) as $id=>$old)$order->remove_item($id);
            foreach($cart->get_cart() as $row){
                $item=new WC_Order_Item_Product();$item->set_product($row['data']);$item->set_quantity($row['quantity']);
                $item->set_subtotal($row['line_subtotal']);$item->set_total($row['line_total']);$item->set_taxes($row['line_tax_data']);$order->add_item($item);
                self::capture_promo($item,$row['key'],$row,$order);
            }
            foreach($cart->get_fees() as $fee){$item=new WC_Order_Item_Fee();$item->set_name($fee->name);$item->set_amount($fee->amount);$item->set_total($fee->total);$item->set_taxes(['total'=>$fee->tax_data]);$order->add_item($item);}
            foreach($cart->get_coupons() as $code=>$coupon){$item=new WC_Order_Item_Coupon();$item->set_code($code);$item->set_discount($cart->get_coupon_discount_amount($code));$item->set_discount_tax($cart->get_coupon_discount_tax_amount($code));$order->add_item($item);}
            if($redeemed>0){$fee=new WC_Order_Item_Fee();$fee->set_name('Points payment');$fee->set_amount(-$redeemed);$fee->set_total(-$redeemed);$fee->add_meta_data('_smttool_points',$redeemed,true);$order->add_item($fee);}
            if($funded>$redeemed&&!SMTTOOL_Rewards_Points::add($order->get_customer_id(),$funded-$redeemed,'return','CRM order recalculation',$order->get_id(),'crm-edit:'.$order->get_id().':'.$request))throw new RuntimeException('Не підтверджено відновлення бонусів.');
            if($funded>0)$order->update_meta_data(SMTTOOL_Rewards_Points::ORDER_REDEEMED,$redeemed);
            $order->update_meta_data('_smttool_ul_discount_total',(float)$wc->session->get('smttool_ul_fee',0));
            $order->calculate_totals(false);$order->save();
            if(in_array($order->get_status(),['processing','on-hold'],true)&&function_exists('wc_maybe_reduce_stock_levels'))wc_maybe_reduce_stock_levels($order->get_id());
        }finally{
            if($priority!==false)add_action('woocommerce_cart_calculate_fees',$pointsHook,$priority);
            [$wc->cart,$wc->session,$wc->customer,$user]=$previous;wp_set_current_user($user);
        }
    }
}
