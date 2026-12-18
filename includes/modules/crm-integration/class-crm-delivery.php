<?php
if(!defined('ABSPATH'))exit;
final class SMTTOOL_CRM_Delivery {
    public static function apply_crm($order,$delivery):void {
        $methods=['local_pickup','crm_courier','nova_poshta','nova_poshta_warehouse','ukrposhta','crm_autolux','crm_delivery','other_carrier'];
        if(!is_array($delivery)||!in_array($delivery['method']??null,$methods,true))
            throw new InvalidArgumentException('Неправильний спосіб доставки CRM.');
        foreach(['title','country','city','address1','address2'] as $key)
            if(!is_string($delivery[$key]??null)||strlen($delivery[$key])>2048)
                throw new InvalidArgumentException('Неправильна адреса доставки CRM.');
        $country=$delivery['country'];
        $cost=$delivery['cost']??null;
        if(($country!==''&&!preg_match('/^[A-Z]{2}$/D',$country))||
            (!is_int($cost)&&!is_float($cost))||!is_finite((float)$cost)||$cost<0||$cost>1000000000)
            throw new InvalidArgumentException('Неправильна країна або вартість доставки CRM.');
        if($delivery['method']!=='local_pickup'){
            $order->set_address([
                'first_name'=>$order->get_billing_first_name(),'last_name'=>$order->get_billing_last_name(),
                'country'=>$country,'city'=>sanitize_text_field($delivery['city']),
                'address_1'=>sanitize_text_field($delivery['address1']),'address_2'=>sanitize_text_field($delivery['address2']),
            ],'shipping');
        }
        $item=new WC_Order_Item_Shipping();
        $item->set_method_id($delivery['method']);
        $item->set_method_title(sanitize_text_field($delivery['title']));
        $item->set_total($cost);
        $order->add_item($item);
    }

    private static function fields(callable $read): array {
        // This checkout stores Nova Poshta city/warehouse in standard billing fields.
        $prefix=trim($read('shipping_city').$read('shipping_address_1').$read('shipping_address_2'))!==''?'shipping_':'billing_';
        return ['country'=>$read($prefix.'country'),'city'=>$read($prefix.'city'),'address1'=>$read($prefix.'address_1'),'address2'=>$read($prefix.'address_2')];
    }
    public static function order($order): array {
        $data=self::fields(static function($field)use($order){$method='get_'.$field;return method_exists($order,$method)?(string)$order->$method():'';});
        $data['method']=implode(' ',array_map(static fn($item)=>(string)$item->get_method_id(),$order->get_items('shipping')));
        $data['title']=(string)$order->get_shipping_method();
        $data['novaPoshtaWarehouse']=(string)$order->get_meta('_smttool_np_warehouse_ref')!=='';
        return $data;
    }
    public static function customer(int $id,array $fields=[]): array {
        if($fields){
            $values=[];
            foreach($fields as $field){
                $value=get_user_meta($id,$field,true);
                if(!is_string($value)||strlen($value)>700)throw new InvalidArgumentException('Неправильне поле адреси клієнта.');
                $values[$field]=$value;
            }
            return ['checkoutFields'=>$values];
        }
        return self::fields(static fn($field)=>(string)get_user_meta($id,$field,true));
    }
}
