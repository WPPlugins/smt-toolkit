<?php
if(!defined('ABSPATH'))exit;
require_once dirname(__DIR__,2).'/class-smt-order.php';
require_once dirname(__DIR__,2).'/class-smt-concurrency.php';
final class SMTTOOL_CRM_Order_Sync {
    public static function init():void {add_action('rest_api_init',static function(){register_rest_route('smt-crm/v1','/orders/sync',['methods'=>'POST','permission_callback'=>[SMTTOOL_CRM_Product_Sync::class,'can_write'],'callback'=>[self::class,'sync']]);});}
    private static function cents($value):int {
        if((!is_int($value)&&!is_float($value))||!is_finite((float)$value)||$value<0||$value>1000000000)throw new InvalidArgumentException('Invalid order amount.');
        return (int)round($value*100);
    }
    private static function goods($order):int {return (int)round(((float)$order->get_total()-(float)$order->get_shipping_total()-(float)$order->get_shipping_tax())*100);}
    private static function response($order):WP_REST_Response {
        $data=['id'=>$order->get_id(),'number'=>(string)$order->get_order_number(),'completed'=>$order->get_status()==='completed','cancelled'=>$order->get_status()==='cancelled','skipped'=>false];
        if(class_exists('SMTTOOL_CRM_Import_Export'))$data['snapshot']=SMTTOOL_CRM_Import_Export::snapshot($order);
        $r=new WP_REST_Response($data);$r->header('Cache-Control','no-store, private');return $r;
    }
    public static function sync(WP_REST_Request $request) {
        global $wpdb; $lock=null; $order_lock=null; $order=null; $touched=[];
        try{
            $body=$request->get_json_params();
            if(!is_array($body)||!is_string($body['clientId']??null)||!preg_match('/^[a-f0-9-]{36}$/D',$body['clientId'])||!is_int($body['id']??null)||$body['id']<0||!is_bool($body['completed']??null))throw new InvalidArgumentException('Invalid order identity.');
            $cancel=$body['cancel']??false;
            if(!is_bool($cancel)||($cancel&&($body['id']<=0||$body['completed'])))throw new InvalidArgumentException('Invalid order cancellation.');
            if($cancel){
                $order_lock=SMTTOOL_Concurrency::acquire('payment-order-'.$body['id']);
                if(!$order_lock)throw new RuntimeException('Order is busy. Retry later.');
                $order=wc_get_order($body['id']);
                if(!$order||$order->get_type()!=='shop_order')throw new InvalidArgumentException('Order not found.');
                if($order->get_status()!=='cancelled'){
                    $order=new SMTTOOL_CRM_Transactional_Order($order->get_id());
                    if($order->get_date_paid()||$order->is_paid()||$order->get_total_refunded()>0||$order->has_status(['refunded','trash']))
                        throw new InvalidArgumentException('Сплачене або повернене замовлення не можна скасувати через CRM.');
                    self::assert_no_open_payment($order);
                    $order->update_status('cancelled');
                }
                $persisted=new WC_Order($order->get_id());
                if($persisted->get_status()!=='cancelled')throw new RuntimeException('Order cancellation was not persisted.');
                return self::response($persisted);
            }
            $total=self::cents($body['total']??null);$lines=$body['lines']??null;
            if(!is_array($lines)||!array_is_list($lines)||count($lines)<1||count($lines)>1000)throw new InvalidArgumentException('Invalid order lines.');
            $sum=0;$skus=[];
            foreach($lines as $line){
                if(!is_string($line['sku']??null)||trim($line['sku'])===''||isset($skus[$line['sku']])||!is_numeric($line['quantity']??null)||$line['quantity']<=0||floor($line['quantity'])!=$line['quantity'])throw new InvalidArgumentException('Invalid SKU or quantity.');
                $skus[$line['sku']]=true;$sum+=self::cents($line['total']??null);
            }
            if($sum!==$total)throw new InvalidArgumentException('Order total does not equal line totals.');
            $key=$body['clientId']; $lock=SMTTOOL_Concurrency::acquire('crm-document-'.$key);
            if(!$lock)throw new RuntimeException('Order is being synchronized. Retry later.');
            $order=$body['id']>0?wc_get_order($body['id']):null;
            if($body['id']>0&&!$order)throw new InvalidArgumentException('Order not found.');
            if(!$order){
                $query=['type'=>'shop_order','limit'=>2,'status'=>array_keys(wc_get_order_statuses())];
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded identity lookup through Woo CRUD supports HPOS and prevents duplicate CRM orders.
                if(class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil')&&\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled())$query['meta_query']=[['key'=>'_smt_crm_order_id','value'=>$key]];
                // phpcs:ignore WordPress.DB.SlowDBQuery -- Legacy order storage requires a bounded metadata identity lookup.
                else {$query['meta_key']='_smt_crm_order_id';$query['meta_value']=$key;}
                $found=wc_get_orders($query);if(count($found)>1)throw new RuntimeException('Duplicate CRM order identity.');$order=$found[0]??null;
                // A lost creation response must never create a second order or replay creation fields.
                if($order&&!$body['completed'])return self::response($order);
            }
            if ($order) {
                $order_lock = SMTTOOL_Concurrency::acquire('payment-order-'.$order->get_id());
                if (!$order_lock) throw new RuntimeException('Order is busy. Retry later.');
                $order = new SMTTOOL_CRM_Transactional_Order($order->get_id());
            }
            return SMTTOOL_Concurrency::transaction(static function () use ($body, $key, $total, $lines, &$order, &$touched) {
            if($order&&$order->get_currency()!=='UAH')throw new InvalidArgumentException('Only UAH orders are supported.');
            if($order&&in_array($order->get_status(),['cancelled','refunded','trash'],true))throw new InvalidArgumentException('Cancelled or refunded order requires manual review.');
            $new=!$order;$rewrite=$new||self::goods($order)!==$total;$prepared=[];
            if(!$new&&($body['edit']??false)){
                foreach($order->get_items() as $old_item)$touched[]=$old_item->get_variation_id()?:$old_item->get_product_id();
                foreach($lines as $line){$p=wc_get_product(wc_get_product_id_by_sku($line['sku']));if($p)$touched[]=$p->get_id();}
                require_once __DIR__.'/class-crm-order-edit.php';
                SMTTOOL_CRM_Order_Edit::apply($order,$body);
                return self::response(new WC_Order($order->get_id()));
            }
            if(!$new&&$rewrite&&($order->get_status()==='completed'||$order->get_date_paid()))
                throw new InvalidArgumentException('Замовлення вже сплачене або завершене. Зміни товарів заборонені; оформіть повернення.');
            if(!$new&&$rewrite)self::assert_no_open_payment($order);
            // Replacing fees would detach a real points debit from the order.
            if($rewrite&&$order&&(int)$order->get_meta('_smttool_rewards_redeemed')>0)throw new InvalidArgumentException('An order paid with points requires manual review before changing its total.');
            if($rewrite)foreach($lines as $line){$product=wc_get_product(wc_get_product_id_by_sku($line['sku']));if(!$product||$product->is_type('variable'))throw new InvalidArgumentException('SKU not found or variable parent: '.esc_html($line['sku']));$prepared[]=[$product,$line];$touched[]=$product->get_id();}
            $payment=null;
            if($new&&isset($body['paymentMethod'])){$gateways=WC()->payment_gateways()->payment_gateways();$payment=$gateways[$body['paymentMethod']]??null;if(!$payment||$payment->enabled!=='yes')throw new InvalidArgumentException('Відповідний метод оплати вимкнено або відсутній у WooCommerce.');}
            if($new){
                if(empty($body['customerId'])||!($customer=get_user_by('id',(int)$body['customerId']))||!in_array('customer',(array)$customer->roles,true))
                    throw new InvalidArgumentException('Клієнт не зареєстрований на сайті. Виберіть звичайне замовлення.');
                $order=new SMTTOOL_CRM_Transactional_Order();$order->set_currency('UAH');$order->set_created_via('crm-truffle');$order->set_status('pending');$order->update_meta_data('_smt_crm_order_id',$key);
                if(isset($body['number']))$order->update_meta_data('_smt_crm_order_number',sanitize_text_field($body['number']));
                if(!empty($body['customerId'])){if(!get_user_by('id',(int)$body['customerId']))throw new InvalidArgumentException('Customer no longer exists.');$order->set_customer_id((int)$body['customerId']);}
                if(isset($body['customerName']))$order->set_billing_first_name(sanitize_text_field($body['customerName']));
                if(isset($body['email']))$order->set_billing_email(sanitize_email($body['email']));
                if(isset($body['phone']))$order->set_billing_phone(sanitize_text_field($body['phone']));
                if(isset($body['notes']))$order->set_customer_note(sanitize_textarea_field($body['notes']));
                if($payment)$order->set_payment_method($payment);
                if(isset($body['delivery'])){
                    require_once __DIR__.'/class-crm-delivery.php';
                    SMTTOOL_CRM_Delivery::apply_crm($order,$body['delivery']);
                }
            }
            if($new&&!empty($body['requestId'])){
                require_once __DIR__.'/class-crm-order-pricing.php';
                SMTTOOL_CRM_Order_Pricing::replace($order,$lines,$body['requestId']);
                return self::response(new WC_Order($order->get_id()));
            }
            if($rewrite){
                if(!$new)foreach($order->get_items() as $old_item)$touched[]=$old_item->get_variation_id()?:$old_item->get_product_id();
                if(!$new&&function_exists('wc_maybe_increase_stock_levels'))wc_maybe_increase_stock_levels($order->get_id());
                foreach(['line_item','fee','coupon'] as $type)foreach($order->get_items($type) as $id=>$item)$order->remove_item($id);
                foreach($prepared as [$product,$line]){$item=new WC_Order_Item_Product();$item->set_product($product);$item->set_quantity($line['quantity']);$item->set_subtotal($line['total']);$item->set_total($line['total']);$item->set_taxes(['total'=>[],'subtotal'=>[]]);$order->add_item($item);}
                // Shipping remains on the website, unchanged and excluded from the CRM comparison.
                $order->calculate_totals(false);
                if(self::goods($order)!==$total)throw new RuntimeException('Website total differs after calculation. Completion was not sent.');
            }
            if($body['completed']&&$order->get_status()!=='completed'){
                // Woo may automatically assign date_paid when entering completed. Fulfillment is not bank confirmation.
                if(!$order->get_date_paid())$order->update_meta_data('_smt_crm_fulfilled_unpaid','yes');
                $order->set_status('completed');
            }
            if($new||$rewrite||$order->get_changes())$order->save();
            wp_cache_delete('order-items-'.$order->get_id(),'orders');
            $persisted=new WC_Order($order->get_id());
            if(self::goods($persisted)!==$total||($rewrite&&count($persisted->get_items())!==count($lines))||($body['completed']&&$persisted->get_status()!=='completed'))throw new RuntimeException('Order persistence was incomplete.');
            if($rewrite&&in_array($order->get_status(),['processing','completed','on-hold'],true)&&function_exists('wc_maybe_reduce_stock_levels'))wc_maybe_reduce_stock_levels($order->get_id());
            return self::response($order);
            });
        }catch(InvalidArgumentException $e){return new WP_Error('crm_order_invalid',$e->getMessage(),['status'=>400]);}
        catch(Throwable $e){return new WP_Error('crm_order_sync_failed','Order synchronization was not confirmed. Retry the same CRM document.',['status'=>503]);}
        finally{
            foreach(array_unique($touched) as $product_id){clean_post_cache($product_id);wc_delete_product_transients($product_id);}
            if($order&&$order->get_id()){
                clean_post_cache($order->get_id());wc_delete_shop_order_transients($order->get_id());
                wp_cache_delete('order-items-'.$order->get_id(),'orders');
                if(class_exists('Automattic\\WooCommerce\\Caches\\OrderCache'))wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($order->get_id());
            }
            SMTTOOL_Concurrency::release($order_lock);SMTTOOL_Concurrency::release($lock);
        }
    }
    public static function assert_no_open_payment($order):void {
        if(SMTTOOL_Order_Payment::has_unresolved_attempt($order))
            throw new InvalidArgumentException('Є незакритий банківський рахунок. Перевірте оплату або закрийте рахунок на сайті перед зміною замовлення.');
    }
}

/** WooCommerce normally logs and swallows save exceptions; synchronization must roll back. */
final class SMTTOOL_CRM_Transactional_Order extends SMTTOOL_Transactional_Order {}
