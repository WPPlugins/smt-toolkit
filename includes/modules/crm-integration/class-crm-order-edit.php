<?php
if(!defined('ABSPATH'))exit;

/** Runs inside the payment-order lock and transaction held by Order_Sync. */
final class SMTTOOL_CRM_Order_Edit {
    public static function apply($order,array $body):void {
        if($order->get_status()==='completed'||$order->get_date_paid()||$order->is_paid()||$order->get_total_refunded()>0)
            throw new InvalidArgumentException('Замовлення сплачене або завершене. Редагування заборонене.');
        if(!in_array($order->get_status(),['pending','on-hold','processing'],true))throw new InvalidArgumentException('Стан замовлення не дозволяє редагування.');
        $request=$body['requestId']??'';$revision=$body['expectedRevision']??'';
        if(!is_string($request)||!preg_match('/^[a-fA-F0-9]{64}$/D',$request)||!is_string($revision)||!preg_match('/^[a-fA-F0-9]{64}$/D',$revision))
            throw new InvalidArgumentException('Оновіть CRM: потрібна версія замовлення.');
        $hash=hash('sha256',wp_json_encode([$body['lines'],$body['paymentMethod']??'', $body['notes']??'']));
        $last=$order->get_meta('_smt_crm_edit');
        if(is_array($last)&&($last['request']??'')===$request&&($last['base']??'')===$revision){
            if(($last['hash']??'')!==$hash)throw new InvalidArgumentException('Ідентифікатор зміни вже використано з іншим вмістом.');
            return; // Lost response; never apply an old request over newer website edits.
        }
        if(!hash_equals(SMTTOOL_CRM_Import_Export::snapshot($order)['revision'],$revision))
            throw new InvalidArgumentException('Замовлення змінилося на сайті. Оновіть дані перед передаванням змін.');
        SMTTOOL_CRM_Order_Sync::assert_no_open_payment($order);
        require_once __DIR__.'/class-crm-order-pricing.php';
        SMTTOOL_CRM_Order_Pricing::replace($order,$body['lines'],$request);
        if(isset($body['notes']))$order->set_customer_note(sanitize_textarea_field($body['notes']));
        if(isset($body['paymentMethod'])){
            $gateways=WC()->payment_gateways()->payment_gateways();$gateway=$gateways[$body['paymentMethod']]??null;
            if(!$gateway||$gateway->enabled!=='yes')throw new InvalidArgumentException('Метод оплати сайту недоступний.');
            $order->set_payment_method($gateway);
        }
        $order->update_meta_data('_smt_crm_edit',['request'=>$request,'base'=>$revision,'hash'=>$hash]);$order->save();
    }
}
