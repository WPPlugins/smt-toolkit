<?php
require_once __DIR__.'/class-crm-line-sku.php';
if(!defined('ABSPATH'))exit;

/** Explicit financial command; never dispatched by the ordinary order outbox. */
final class SMTTOOL_CRM_Refund_Payment {
    public static function init():void {
        add_action('rest_api_init',static function(){register_rest_route('smt-crm/v1','/orders/refund/payment',[
            'methods'=>'POST','permission_callback'=>[self::class,'allowed'],'callback'=>[self::class,'run']]);});
    }
    public static function allowed():bool {return SMTTOOL_Data_Provider::is_module_enabled('crm_integration')&&current_user_can('smttool_crm_refund');}
    public static function run(WP_REST_Request $request){
        try{
            $b=$request->get_json_params();$key=$b['clientId']??'';$id=$b['id']??0;
            if(!is_string($key)||!preg_match('/^[a-f0-9-]{36}$/D',$key)||!is_int($id)||$id<=0||!is_bool($b['checkOnly']??null))throw new InvalidArgumentException('Invalid refund identity.');
            $amount=$b['total']??null;$lines=$b['lines']??null;
            if((!is_int($amount)&&!is_float($amount))||!is_finite((float)$amount)||$amount<=0||$amount>1000000000||abs(round($amount,2)-$amount)>0.000001||!is_array($lines)||!array_is_list($lines)||!$lines||count($lines)>1000)throw new InvalidArgumentException('Invalid refund amount.');
            $sum=0;$seen=[];
            foreach($lines as $line){
                if(!is_string($line['sku']??null)||trim($line['sku'])===''||isset($seen[$line['sku']])||!is_numeric($line['quantity']??null)||$line['quantity']<=0||floor($line['quantity'])!=$line['quantity']||!is_numeric($line['total']??null)||$line['total']<0)throw new InvalidArgumentException('Invalid refund line.');
                $seen[$line['sku']]=true;$sum+=(int)round($line['total']*100);
            }
            $minor=(int)round($amount*100);if($minor!==$sum)throw new InvalidArgumentException('Refund lines differ from amount.');
            $order=wc_get_order($id);if(!$order||$order->get_currency()!=='UAH')throw new InvalidArgumentException('Original order unavailable.');
            $method=$order->get_payment_method();$gateways=WC()->payment_gateways()->payment_gateways();$gateway=$gateways[$method]??null;
            if(($b['expectedMethod']??null)!==$method)throw new InvalidArgumentException('Метод оплати змінився. Повторіть перевірку замовлення.');
            $hash=hash('sha256',wp_json_encode([$id,$minor,$lines]));
            if(!empty($b['manualReference']))return self::confirm_manual($order,$key,$hash,$b['manualReference'],$minor,$lines);
            if(!in_array($method,['smttool_monopay','smttool_liqpay'],true)||!$gateway||!method_exists($gateway,'manager_operation'))return self::response('manual_required',$amount,'Повернення коштів потрібно виконати з адмінпанелі сайту. Автоматичну виплату не виконано.');
            $previous=$order->get_meta('_smttool_refunds');$entry=is_array($previous)?($previous[$key]??null):null;
            if($entry&&(($entry['crm_hash']??'')!==$hash||($entry['amount']??0)!==$minor))throw new InvalidArgumentException('This return already has another bank request.');
            if($entry&&($entry['status']??'')==='recorded')return self::response('confirmed',$amount,'Банк підтвердив повернення.',(string)$entry['refund_id']);
            if($entry&&($entry['status']??'')==='failed')return self::response('failed',$amount,'Банк відхилив повернення. Повторну виплату не виконано.');
            if($b['checkOnly']&&!$entry)return self::response('not_requested',$amount,'Запит на виплату ще не створений.');
            $gateway->manager_operation($id,$entry?'check_refunds':'refund',[
                'amount'=>number_format($minor/100,2,'.',''),'reason'=>'CRM '.$key,'request_id'=>$key,
                'crm_hash'=>$hash,'crm_lines'=>$lines],true);
            $fresh=wc_get_order($id);$entries=$fresh->get_meta('_smttool_refunds');$entry=is_array($entries)?($entries[$key]??[]):[];
            if(($entry['crm_hash']??'')!==$hash||($entry['amount']??0)!==$minor)throw new InvalidArgumentException('Неузгоджене підтвердження повернення.');
            return self::response(($entry['status']??'')==='recorded'?'confirmed':(($entry['status']??'')==='failed'?'failed':'pending'),$amount,
                ($entry['status']??'')==='recorded'?'Банк підтвердив повернення.':'Запит збережений. Очікуємо підтвердження банку; повторний переказ не виконується.',(string)($entry['refund_id']??''));
        }catch(InvalidArgumentException $e){return new WP_Error('crm_refund_payment_invalid',$e->getMessage(),['status'=>409]);}
        catch(Throwable $e){return new WP_Error('crm_refund_payment_unknown','Не отримано підтвердження виплати. Перевірте цей самий запит; не створюйте повторне повернення.',['status'=>503]);}
    }
    private static function confirm_manual($source,string $key,string $hash,$reference,int $minor,array $lines):WP_REST_Response {
        if(!is_string($reference)||!ctype_digit($reference))throw new InvalidArgumentException('Вкажіть ID повернення WooCommerce.');
        $lock=SMTTOOL_Concurrency::acquire('payment-order-'.$source->get_id());if(!$lock)throw new RuntimeException('Order busy');
        try{return SMTTOOL_Concurrency::transaction(static function()use($source,$key,$hash,$reference,$minor,$lines){
            $order=new SMTTOOL_Transactional_Order($source->get_id());$refund=wc_get_order((int)$reference);
            if(!$refund||!$refund->is_type('shop_order_refund')||$refund->get_parent_id()!==$order->get_id()||
                (int)round((float)$refund->get_amount()*100)!==$minor||!$refund->get_refunded_payment())throw new InvalidArgumentException('Не знайдено підтверджену виплату на зазначену суму в цьому замовленні.');
            $owner=$refund->get_meta('_smt_crm_return_id');if($owner&&$owner!==$key)throw new InvalidArgumentException('Це повернення вже пов’язане з іншим документом CRM.');
            $actual=[];foreach($refund->get_items() as $item){$originalId=(int)$item->get_meta('_refunded_item_id');
                $original=$originalId?$order->get_item($originalId):$item;
                $sku=$original?SMTTOOL_CRM_Line_Sku::read($original):'';
                if($sku==='')throw new InvalidArgumentException('Немає артикулу рядка повернення.');$actual[$sku]['quantity']=($actual[$sku]['quantity']??0)-$item->get_quantity();$actual[$sku]['total']=($actual[$sku]['total']??0)-(int)round(((float)$item->get_total()+(float)$item->get_total_tax())*100);}
            if(count($actual)!==count($lines))throw new InvalidArgumentException('Товари повернення сайту відрізняються від CRM.');
            foreach($lines as $line)if(($actual[$line['sku']]['quantity']??0)!=$line['quantity']||($actual[$line['sku']]['total']??-1)!==(int)round($line['total']*100))throw new InvalidArgumentException('Кількість або сума повернення сайту відрізняється від CRM.');
            $saved=$order->get_meta('_smt_crm_refund_'.$key);if($saved&&(($saved['hash']??'')!==$hash||(int)($saved['id']??0)!==$refund->get_id()))throw new InvalidArgumentException('Інший вміст документа повернення.');
            $refund->update_meta_data('_smt_crm_return_id',$key);$refund->save();$order->update_meta_data('_smt_crm_refund_'.$key,['id'=>$refund->get_id(),'hash'=>$hash]);$order->save();
            return self::response('confirmed',$minor/100,'Повернення на сайті звірене. Повторна виплата не виконувалась.',(string)$refund->get_id());
        });}finally{SMTTOOL_Concurrency::release($lock);}
    }
    private static function response(string $status,$amount,string $message,string $reference=''):WP_REST_Response {
        $r=new WP_REST_Response(['status'=>$status,'amount'=>$amount,'message'=>$message,'reference'=>$reference]);$r->header('Cache-Control','no-store, private');return $r;
    }
}
