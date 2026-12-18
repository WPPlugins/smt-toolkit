<?php
defined('ABSPATH') || exit;

/** Reconcile cumulative returned merchandise; full reversal still uses the existing handler. */
final class SMTTOOL_Rewards_Refunds {
    private const STATE='_smttool_rewards_partial_refund';
    public static function funded_redemption($order):int {
        return SMTTOOL_Order_Payment::funded_redemption($order);
    }
    public static function init():void {
        foreach(['woocommerce_order_refunded','woocommerce_order_status_completed','woocommerce_order_status_refunded','woocommerce_order_status_cancelled','smttool_rewards_refund_retry'] as $hook)
            add_action($hook,[self::class,'reconcile'],20,1);
    }
    public static function reconcile(int $id):void {
        $lock=SMTTOOL_Concurrency::acquire('rewards-order-'.$id);
        try {
            if(!$lock)throw new RuntimeException('Rewards refund is busy.');
            SMTTOOL_Concurrency::transaction(static function()use($id){
                $o=new SMTTOOL_Transactional_Order($id);$user=(int)$o->get_user_id();if($user<=0)return;
                $state=$o->get_meta(self::STATE);$state=is_array($state)?$state:[];
                if((string)$o->get_meta(SMTTOOL_Rewards_Points::ORDER_PROCESSED)==='0'){
                    // The native full/cancel handler used the remaining earned/redeemed values.
                    if($state&&!($state['full']??false)){
                        $o->update_meta_data(SMTTOOL_Rewards_Points::ORDER_REVERSE_SHORT,(int)$o->get_meta(SMTTOOL_Rewards_Points::ORDER_REVERSE_SHORT)+(int)($state['shortage']??0));
                        $state['full']=true;$o->update_meta_data(self::STATE,$state);$o->save();
                    }
                    return;
                }
                $weight=0;$returned=0;
                foreach($o->get_items() as $item_id=>$item){
                    $qty=(int)$item->get_quantity();if($qty<=0)continue;
                    $amount=max(0,(int)round(((float)$item->get_total()+(float)$item->get_total_tax())*100));
                    $weight+=$amount;$returned+=(int)round($amount*min($qty,abs((int)$o->get_qty_refunded_for_item($item_id)))/$qty);
                }
                if($weight<=0||$returned<=0)return;
                $earned=max(0,(int)$o->get_meta(SMTTOOL_Rewards_Points::ORDER_EARNED));$redeemed=max(0,(int)$o->get_meta(SMTTOOL_Rewards_Points::ORDER_REDEEMED));
                if(!$state)$state=['earned'=>$earned,'redeemed'=>$redeemed,'deducted'=>0,'restored'=>0,'shortage'=>0];
                if($state['full']??false){ // A later genuine completion is a new earning cycle, never a second restoration.
                    $state=['earned'=>$earned,'redeemed'=>0,'deducted'=>0,'restored'=>0,'shortage'=>0];$redeemed=0;
                }
                if($state['earned']===0&&$earned>0)$state['earned']=$earned; // Completion after a partial advance refund.
                $targetEarned=(int)round($state['earned']*min($weight,$returned)/$weight);
                $targetRedeemed=(int)round($state['redeemed']*min($weight,$returned)/$weight);
                $remove=max(0,$targetEarned-$state['deducted']);$restore=max(0,$targetRedeemed-$state['restored']);
                // Remove earned credit first so restored tender cannot hide a pre-existing shortage.
                $actual=$remove?SMTTOOL_Rewards_Points::deduct($user,$remove,'refund','Partial merchandise return',$id):0;
                if($restore&&!SMTTOOL_Rewards_Points::add($user,$restore,'refund','Redeemed points restored for returned merchandise',$id))throw new RuntimeException('Points restoration was not confirmed.');
                $state['shortage']+=max(0,$remove-$actual);$state['deducted']+=$remove;$state['restored']+=$restore;
                $o->update_meta_data(SMTTOOL_Rewards_Points::ORDER_EARNED,max(0,$earned-$remove));
                $o->update_meta_data(SMTTOOL_Rewards_Points::ORDER_REDEEMED,max(0,$redeemed-$restore));
                $o->update_meta_data(self::STATE,$state);$o->save();
            });
        }catch(Throwable $e){
            SMTTOOL_Concurrency::after_transaction(static function()use($id){if(!wp_next_scheduled('smttool_rewards_refund_retry',[$id]))wp_schedule_single_event(time()+300,'smttool_rewards_refund_retry',[$id]);});
            throw $e;
        }finally {
            SMTTOOL_Concurrency::after_transaction(static function()use($id){clean_post_cache($id);if(class_exists('Automattic\\WooCommerce\\Caches\\OrderCache'))wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($id);});
            SMTTOOL_Concurrency::release($lock);
        }
    }
}
