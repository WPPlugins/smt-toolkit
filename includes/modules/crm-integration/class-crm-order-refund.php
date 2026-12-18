<?php
require_once __DIR__.'/class-crm-line-sku.php';
if (!defined('ABSPATH')) exit;
require_once dirname(__DIR__,2).'/class-smt-order.php';
require_once dirname(__DIR__,2).'/class-smt-concurrency.php';

/** Records a refund already settled by CRM; never calls a payment provider again. */
final class SMTTOOL_CRM_Order_Refund {
    public static function init():void {
        add_action('rest_api_init',static function(){register_rest_route('smt-crm/v1','/orders/refund',[
            'methods'=>'POST','permission_callback'=>[SMTTOOL_CRM_Product_Sync::class,'can_write'],'callback'=>[self::class,'sync']]);});
    }
    private static function cents($v):int {
        if((!is_int($v)&&!is_float($v))||!is_finite((float)$v)||$v<0||$v>1000000000)throw new InvalidArgumentException('Invalid refund amount.');
        return (int)round($v*100);
    }
    public static function sync(WP_REST_Request $request) {
        $lock=null;$id=0;$refund_id=0;
        try {
            $b=$request->get_json_params();
            if(!is_array($b)||!is_int($b['id']??null)||$b['id']<=0||!is_string($b['clientId']??null)||!preg_match('/^[a-f0-9-]{36}$/D',$b['clientId']))throw new InvalidArgumentException('Invalid refund identity.');
            $id=$b['id'];$key='_smt_crm_refund_'.$b['clientId'];$total=self::cents($b['total']??null);$lines=$b['lines']??null;
            if(!is_array($lines)||!array_is_list($lines)||!$lines||count($lines)>1000)throw new InvalidArgumentException('Invalid refund lines.');
            $sum=0;$skus=[];
            foreach($lines as $l){
                if(!is_string($l['sku']??null)||trim($l['sku'])===''||isset($skus[$l['sku']])||!is_numeric($l['quantity']??null)||$l['quantity']<=0||floor($l['quantity'])!=$l['quantity'])throw new InvalidArgumentException('Invalid refund SKU or quantity.');
                $skus[$l['sku']]=true;$sum+=self::cents($l['total']??null);
            }
            if($sum!==$total)throw new InvalidArgumentException('Refund totals differ.');
            $hash=hash('sha256',wp_json_encode([$id,$total,$lines]));
            $lock=SMTTOOL_Concurrency::acquire('payment-order-'.$id);
            if(!$lock)throw new RuntimeException('Order is busy.');
            if(!wc_get_order($id))throw new InvalidArgumentException('Original order not found.');
            return SMTTOOL_Concurrency::transaction(static function()use($id,$key,$total,$lines,$hash,&$refund_id){
                $order=new SMTTOOL_Transactional_Order($id);
                if($order->get_currency()!=='UAH')throw new InvalidArgumentException('Only UAH refunds are supported.');
                $saved=$order->get_meta($key);
                if($saved){
                    if(!is_array($saved)||($saved['hash']??'')!==$hash||!wc_get_order($saved['id']??0))throw new InvalidArgumentException('This CRM return was already synchronized with different data.');
                    return self::response($order);
                }
                if(in_array($order->get_status(),['cancelled','refunded','trash'],true))throw new InvalidArgumentException('The order has already been reversed. Review its refunds.');
                if($total>self::cents((float)$order->get_remaining_refund_amount()))throw new InvalidArgumentException('Refund exceeds the original order remainder.');
                $items=self::line_items($order,$lines);
                $refund=wc_create_refund(['order_id'=>$id,'amount'=>$total/100,'reason'=>'CRM '.$key,
                    'line_items'=>$items,'refund_payment'=>false,'restock_items'=>false]);
                if(is_wp_error($refund)||!$refund||!$refund->get_id())throw new RuntimeException('WooCommerce did not confirm the refund.');
                $refund_id=$refund->get_id();
                // Woo runs its native partial/full refund hooks, including website rewards handling.
                $order=new SMTTOOL_Transactional_Order($id);$order->update_meta_data($key,['id'=>$refund_id,'hash'=>$hash]);$order->save();
                $check=new SMTTOOL_Transactional_Order($id);
                if(($check->get_meta($key)['id']??null)!==$refund_id)throw new RuntimeException('Refund acknowledgement was not saved.');
                return self::response($check);
            });
        }catch(InvalidArgumentException $e){return new WP_Error('crm_refund_invalid',$e->getMessage(),['status'=>409]);}
        catch(Throwable $e){return new WP_Error('crm_refund_failed','Refund synchronization was not confirmed. Retry the same CRM return.',['status'=>503]);}
        finally {
            foreach(array_filter([$id,$refund_id]) as $order_id){clean_post_cache($order_id);wc_delete_shop_order_transients($order_id);wp_cache_delete('order-items-'.$order_id,'orders');
                if(class_exists('Automattic\\WooCommerce\\Caches\\OrderCache'))wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($order_id);}
            SMTTOOL_Concurrency::release($lock);
        }
    }
    public static function line_items($order,array $lines):array {
        $items=[]; $by_sku=[];
        foreach($order->get_items() as $item_id=>$item){
            $sku=SMTTOOL_CRM_Line_Sku::read($item);
            if($sku!=='')$by_sku[$sku][$item_id]=$item;
        }
        foreach($lines as $line){
            $left_qty=(int)$line['quantity'];
            $left_amount=self::cents((float)$line['total']);
            $candidates=[];
            foreach($by_sku[$line['sku']]??[] as $id=>$item){
                $qty=(int)$item->get_quantity();
                $used=abs((int)$order->get_qty_refunded_for_item($id));
                if($qty<=$used)continue;
                $net=self::cents(max(0,(float)$item->get_total()));
                $net_left=max(0,$net-self::cents(abs((float)$order->get_total_refunded_for_item($id))));
                $taxes=[]; $gross=$net;
                foreach(($item->get_taxes()['total']??[]) as $rate=>$tax){
                    $original=self::cents(max(0,(float)$tax));
                    $gross+=$original;
                    $taxes[$rate]=max(0,$original-self::cents(abs((float)$order->get_tax_refunded_for_item($id,(int)$rate))));
                }
                $candidates[$id]=compact('qty','used','gross','net_left','taxes');
            }
            // CRM groups by SKU. Use paid rows first for a monetary return, gifts first for zero.
            $monetary=$left_amount>0;
            uasort($candidates,static function($a,$b)use($monetary){
                $cmp=($a['gross']/$a['qty'])<=>($b['gross']/$b['qty']);
                return $monetary?-$cmp:$cmp;
            });
            foreach($candidates as $id=>$row){
                if($left_qty===0)break;
                $q=min($left_qty,$row['qty']-$row['used']);
                $remaining=$row['net_left']+array_sum($row['taxes']);
                $capacity=(int)round($row['gross']*($row['used']+$q)/$row['qty'])
                    -(int)round($row['gross']*$row['used']/$row['qty']);
                $part=min($left_amount,$capacity,$remaining);
                $taxes=[]; $net_part=$part;
                foreach($row['taxes'] as $rate=>$available){
                    $tax=$remaining?(int)round($part*$available/$remaining):0;
                    $tax=min($available,$net_part,$tax);
                    $taxes[$rate]=$tax; $net_part-=$tax;
                }
                // Rounding several tax rates can leave a cent above the remaining net.
                foreach($taxes as $rate=>$tax){
                    if($net_part<=$row['net_left'])break;
                    $extra=min($row['taxes'][$rate]-$tax,$net_part-$row['net_left']);
                    $taxes[$rate]+=$extra; $net_part-=$extra;
                }
                $items[$id]=['qty'=>$q,'refund_total'=>$net_part/100,'refund_tax'=>array_map(static fn($tax)=>$tax/100,$taxes)];
                $left_qty-=$q; $left_amount-=$part;
            }
            // Plain-text REST error; preserve the original SKU.
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            if($left_qty||$left_amount)throw new InvalidArgumentException('Refund exceeds remaining quantity or price: '.$line['sku']);
        }
        return $items;
    }
    private static function response($order):WP_REST_Response {
        $r=new WP_REST_Response(['id'=>$order->get_id(),'number'=>(string)$order->get_order_number(),'completed'=>false,'skipped'=>false,'refunded'=>true]);
        $r->header('Cache-Control','no-store, private');return $r;
    }
}
