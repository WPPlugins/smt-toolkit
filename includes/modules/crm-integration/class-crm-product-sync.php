<?php
if (!defined('ABSPATH')) exit;

/** Bounded product exchange; only explicitly requested custom metadata is exposed. */
final class SMTTOOL_CRM_Product_Sync {
    public static function init(): void {
        add_action('rest_api_init',static function(): void {
            register_rest_route('smt-crm/v1','/products/read',[
                'methods'=>'POST','permission_callback'=>[SMTTOOL_CRM_Export::class,'allowed'],'callback'=>[self::class,'read_batch'],
            ]);
            register_rest_route('smt-crm/v1','/product/(?P<id>[1-9][0-9]*)',[
                ['methods'=>'GET','permission_callback'=>[SMTTOOL_CRM_Export::class,'allowed'],'callback'=>[self::class,'read']],
                ['methods'=>'POST','permission_callback'=>[self::class,'can_write'],'callback'=>[self::class,'write']],
            ]);
        });
    }
    public static function can_write(): bool {
        return SMTTOOL_CRM_Export::allowed() && current_user_can('smttool_crm_write');
    }
    private static function product(int $id) {
        $product=wc_get_product($id);
        if(!$product||!in_array($product->get_status('edit'),['publish','private','draft','pending','future'],true))
            throw new RuntimeException('Product is unavailable.');
        return $product;
    }
    private static function meta_keys($keys): array {
        if(!is_array($keys)||!array_is_list($keys)||count($keys)>100)throw new InvalidArgumentException('Invalid mapped meta keys.');
        foreach($keys as $key)if(!is_string($key)||!preg_match('/^[A-Za-z_][A-Za-z0-9_\-]{0,99}$/D',$key)||
            preg_match('/(?:password|secret|token|credential|^_wp|^_edit)/i',$key)||in_array($key,['_global_unique_id','_sku','_price','_regular_price','_sale_price','_stock','_stock_status','_manage_stock','_thumbnail_id','_product_image_gallery','_product_attributes','_default_attributes','_downloadable_files'],true))
            throw new InvalidArgumentException('Use a custom product meta key, not an internal or credential field.');
        $keys=array_values(array_unique($keys));sort($keys,SORT_STRING);return $keys;
    }
    public static function snapshot($product,array $metaKeys=[]): array {
        $metaKeys=self::meta_keys($metaKeys);
        $source=$product->is_type('variation')?self::product((int)$product->get_parent_id()):$product;
        $rawAttributes=$source->get_attributes('edit');
        if($product->is_type('variation'))$rawAttributes=array_replace($rawAttributes,$product->get_attributes('edit'));
        $attributes=[];
        foreach($rawAttributes as $key=>$attribute) {
            if($attribute instanceof WC_Product_Attribute) {
                $options=$attribute->is_taxonomy()?array_map(static fn($term)=>(string)$term->name,$attribute->get_terms()?:[]):array_map('strval',$attribute->get_options());
                $attributes[]=['id'=>0,'name'=>wc_attribute_label($attribute->get_name(),$source),'options'=>array_values($options),
                    'visible'=>$attribute->get_visible(),'variation'=>$attribute->get_variation(),'position'=>$attribute->get_position()];
            } else {
                $term=taxonomy_exists($key)?get_term_by('slug',(string)$attribute,$key):false;
                $attributes[]=['id'=>0,'name'=>wc_attribute_label((string)$key,$source),'options'=>[$term?(string)$term->name:(string)$attribute],'visible'=>true,'variation'=>true,'position'=>count($attributes)];
            }
        }
        usort($attributes,static fn($a,$b)=>$a['position']<=>$b['position']);
        $fields=['permalink'=>$product->get_permalink(),'sku'=>$product->get_sku('edit'),'global_unique_id'=>$product->get_global_unique_id('edit'),'name'=>$product->get_name('edit'),'description'=>$source->get_description('edit'),
            'short_description'=>$source->get_short_description('edit'),'attributes'=>$attributes,
            'regular_price'=>$product->get_regular_price('edit')===''?null:(float)$product->get_regular_price('edit'),
            'sale_price'=>$product->get_sale_price('edit')===''?null:(float)$product->get_sale_price('edit'),
            'stock_status'=>$product->get_stock_status('edit'),'manage_stock'=>(bool)$product->get_manage_stock('edit'),
            'stock_quantity'=>$product->get_stock_quantity('edit')];
        if(taxonomy_exists('product_brand')) {
            $brands=wp_get_object_terms($source->get_id(),'product_brand',['fields'=>'names','orderby'=>'name','order'=>'ASC']);
            if(is_wp_error($brands))throw new RuntimeException('Could not read product brands.');
            $fields['brands']=array_values($brands);
        }
        $images=[];
        $own=(int)$product->get_image_id('edit');$parentMain=(int)$source->get_image_id('edit');
        $sourceSku=trim((string)$source->get_sku('edit'));if($sourceSku==='')$sourceSku='WEB-'.$source->get_id();
        $ownSku=trim((string)$product->get_sku('edit'));if($ownSku==='')$ownSku='WEB-'.$product->get_id();
        $inherited=$source->get_id()!==$product->get_id() && (!$own || $own===$parentMain);
        $main=$own?:$parentMain;$owner=$inherited?$sourceSku:$ownSku;
        if($main&&($url=wp_get_attachment_url($main)))$images[]=['src'=>$url,'role'=>'main','fileName'=>$owner.'.jpg','shared'=>$inherited];
        $ownGallery=$source->get_id()!==$product->get_id()?$product->get_gallery_image_ids('edit'):[];
        $gallerySku=$ownGallery?$ownSku:$sourceSku;
        $gallery=array_values(array_filter(array_unique($ownGallery?:$source->get_gallery_image_ids()),static fn($id)=>(int)$id!==($ownGallery?$main:$parentMain)));
        foreach($gallery as $index=>$imageId){
            if((int)$imageId===$main)continue;
            $url=wp_get_attachment_url($imageId);
            if($url)$images[]=['src'=>$url,'role'=>'gallery','fileName'=>$gallerySku.'-'.($index+1).'.jpg','shared'=>!$ownGallery&&$source->get_id()!==$product->get_id()];
        }
        $fields['images']=$images;
        if(class_exists('SMTTOOL_Role_Pricing_Engine'))foreach(SMTTOOL_Role_Pricing_Engine::get_roles_config() as $key=>$config)
            if(!empty($config['enabled'])&&($config['price_type']??'')==='fixed'){
                $price=SMTTOOL_Role_Pricing_Engine::get_product_price($product->get_id(),$key);
                $fields['role_price:'.$key]=$price===''?null:(float)$price;
            }
        foreach($metaKeys as $key){
            $price=$product->get_meta($key,true,'edit');
            $fields['meta_price:'.$key]=is_numeric($price)?(float)$price:null;
            $value=$source->get_meta($key,true,'edit');
            if(!is_scalar($value)&&$value!==null)throw new InvalidArgumentException('Mapped meta must be a scalar: '.esc_html($key));
            $fields['meta_data:'.$key]=$value===null?'':(is_bool($value)?($value?'1':'0'):(string)$value);
        }
        $modified=max($product->get_date_modified('edit')?->getTimestamp()??0,$source->get_date_modified('edit')?->getTimestamp()??0);
        if($modified)$fields['content_modified_gmt']=gmdate('Y-m-d\TH:i:s\Z',$modified);
        $fields['product_type']=$product->get_type();
        $fields['parent_id']=$product->is_type('variation')?(int)$product->get_parent_id():0;
        $revision=hash('sha256',wp_json_encode([$product->get_id(),$product->get_type(),$product->get_status('edit'),$fields]));
        return ['id'=>$product->get_id(),'sku'=>$fields['sku'],'revision'=>$revision,'fields'=>$fields];
    }
    private static function response(array $data): WP_REST_Response {
        $response=new WP_REST_Response($data);$response->header('Cache-Control','no-store, private');return $response;
    }
    public static function read(WP_REST_Request $request) {
        try{return self::response(self::snapshot(self::product((int)$request->get_param('id')),self::meta_keys($request->get_param('metaKeys')??[])));}
        catch(InvalidArgumentException $e){return new WP_Error('crm_mapping_invalid',$e->getMessage(),['status'=>400]);}
        catch(Throwable $e){return new WP_Error('crm_product_unavailable',$e->getMessage(),['status'=>409]);}
    }
    public static function read_batch(WP_REST_Request $request) {
        $body=$request->get_json_params();$ids=is_array($body)?($body['ids']??null):null;
        if(!is_array($ids)||!array_is_list($ids)||count($ids)<1||count($ids)>100)
            return new WP_Error('crm_batch_invalid','Provide 1 to 100 product IDs.',['status'=>400]);
        foreach($ids as $id)if(!is_int($id)||$id<1)return new WP_Error('crm_batch_invalid','Invalid product ID.',['status'=>400]);
        if(count(array_unique($ids))!==count($ids))return new WP_Error('crm_batch_invalid','Duplicate product IDs.',['status'=>400]);
        try {
            $metaKeys=self::meta_keys($body['metaKeys']??[]);
            update_meta_cache('post',$ids);
            $items=[];$bytes=32;
            foreach($ids as $id){
                $item=self::snapshot(self::product($id),$metaKeys);$json=wp_json_encode($item);
                if($json===false)throw new RuntimeException('Could not encode product.');
                $size=strlen($json)+1;
                // Return an ordered prefix so large descriptions cannot exceed the gateway's 1 MiB cap.
                if($bytes+$size>900000){
                    if(!$items)return new WP_Error('crm_product_too_large','Product '.$id.' exceeds the exchange size limit.',['status'=>400]);
                    break;
                }
                $items[]=$item;$bytes+=$size;
            }
            return self::response(['items'=>$items]);
        }catch(InvalidArgumentException $e){return new WP_Error('crm_mapping_invalid',$e->getMessage(),['status'=>400]);}
        catch(Throwable $e){return new WP_Error('crm_batch_unavailable','Product batch is unavailable. Read the catalog again.',['status'=>409]);}
    }
    public static function validate(array $fields): void {
        $allowed=['sku','global_unique_id','name','description','short_description','attributes','brands','regular_price','sale_price','stock_status','manage_stock','stock_quantity'];
        if(!$fields)throw new InvalidArgumentException('Unsupported product fields.');
        foreach($fields as $key=>$value) {
            if(str_starts_with($key,'meta_price:')){
                self::meta_keys([substr($key,11)]);
                if((!is_int($value)&&!is_float($value))||!is_finite((float)$value)||$value<0||$value>1000000000)throw new InvalidArgumentException('Invalid numeric meta price.');
                continue;
            }
            if(str_starts_with($key,'role_price:')){
                $config=class_exists('SMTTOOL_Role_Pricing_Engine')?SMTTOOL_Role_Pricing_Engine::get_role_config(substr($key,11)):null;
                if(!$config||empty($config['enabled'])||($config['price_type']??'')!=='fixed'||(!is_int($value)&&!is_float($value))||!is_finite((float)$value)||$value<0||$value>1000000000)throw new InvalidArgumentException('Invalid or unconfigured role price.');
                continue;
            }
            if(str_starts_with($key,'meta_data:')){
                self::meta_keys([substr($key,10)]);
                if(!is_string($value)||strlen($value)>200000)throw new InvalidArgumentException('Invalid custom meta text.');
                continue;
            }
            if(!in_array($key,$allowed,true))throw new InvalidArgumentException('Unsupported product fields.');
            if(in_array($key,['sku','global_unique_id','name','description','short_description','stock_status'],true)) {
                if(!is_string($value)||strlen($value)>(in_array($key,['description','short_description'],true)?200000:2000))throw new InvalidArgumentException('Invalid text field.');
                if(in_array($key,['sku','name'],true)&&trim($value)==='')throw new InvalidArgumentException('SKU and name are required.');
                if($key==='stock_status'&&!in_array($value,['instock','outofstock'],true))throw new InvalidArgumentException('Invalid availability.');
            } elseif($key==='manage_stock') {
                if(!is_bool($value))throw new InvalidArgumentException('Invalid stock management flag.');
            } elseif($key==='brands') {
                if(!taxonomy_exists('product_brand'))throw new InvalidArgumentException('WooCommerce product_brand taxonomy is unavailable.');
                if(!is_array($value)||!array_is_list($value)||count($value)>1)throw new InvalidArgumentException('CRM supports one product brand.');
                foreach($value as $brand)if(!is_string($brand)||trim($brand)===''||strlen($brand)>200)throw new InvalidArgumentException('Invalid brand name.');
            } elseif($key==='attributes') {
                if(!is_array($value)||!array_is_list($value)||count($value)>100)throw new InvalidArgumentException('Invalid attributes.');
                $seen=[];
                foreach($value as $a) {
                    if(!is_array($a)||!is_int($a['id']??null)||$a['id']<0||!is_string($a['name']??null)||trim($a['name'])===''||strlen($a['name'])>200||
                        !is_array($a['options']??null)||!array_is_list($a['options'])||count($a['options'])>500||!is_bool($a['visible']??null)||!is_bool($a['variation']??null)||!is_int($a['position']??null)||$a['position']<0)
                        throw new InvalidArgumentException('Invalid attribute.');
                    $name=sanitize_title($a['name']);if(isset($seen[$name]))throw new InvalidArgumentException('Duplicate attribute.');$seen[$name]=true;
                    foreach($a['options'] as $option)if(!is_string($option)||strlen($option)>1000||str_contains($option,'|'))throw new InvalidArgumentException('Invalid attribute option.');
                    if($a['id']>0&&wc_attribute_taxonomy_name_by_id($a['id'])!==$a['name'])throw new InvalidArgumentException('Attribute taxonomy does not match its ID.');
                }
            } elseif($value!==null&&((!is_int($value)&&!is_float($value))||!is_finite((float)$value)||$value<0||$value>1000000000))throw new InvalidArgumentException('Invalid price or quantity.');
        }
        $stock=array_intersect(array_keys($fields),['stock_status','manage_stock','stock_quantity']);
        if($stock&&count($stock)!==3)throw new InvalidArgumentException('Stock fields must be supplied together.');
    }
    private static function apply($product,array $fields): void {
        foreach($fields as $key=>$value) {
            if($key==='brands')continue; // Set relationships after WooCommerce saves its cached taxonomy properties.
            if(str_starts_with($key,'meta_price:')){$product->update_meta_data(substr($key,11),wc_format_decimal($value));continue;}
            if(str_starts_with($key,'role_price:')){$product->update_meta_data(SMTTOOL_Role_Pricing_Engine::meta_key(substr($key,11)),wc_format_decimal($value));continue;}
            if(str_starts_with($key,'meta_data:')){$product->update_meta_data(substr($key,10),$value);continue;}
            if($key==='attributes') {
                $attributes=[];
                foreach($value as $a) {
                    $source=$product->is_type('variation')?self::product((int)$product->get_parent_id()):$product;
                    $names=[];
                    foreach($source->get_attributes('edit') as $existing)if($existing instanceof WC_Product_Attribute&&wc_attribute_label($existing->get_name(),$source)===$a['name'])$names[]=$existing->get_name();
                    if(!$names)foreach(wc_get_attribute_taxonomies() as $taxonomy)if($taxonomy->attribute_label===$a['name'])$names[]='pa_'.$taxonomy->attribute_name;
                    if(count($names)>1)throw new InvalidArgumentException('Ambiguous attribute label.');
                    $name=$names[0]??$a['name'];
                    if($product->is_type('variation')) {
                        if(!array_key_exists($name,$product->get_attributes('edit'))){
                            $shared=array_values(array_filter(self::snapshot($product)['fields']['attributes'],static fn($v)=>$v['name']===$a['name']));
                            if(count($shared)!==1||!self::equal($shared[0],$a))throw new InvalidArgumentException('Change shared attributes on the parent product.');
                            continue;
                        }
                        if(count($a['options'])!==1)throw new InvalidArgumentException('A variation needs exactly one value per attribute.');
                        $term=taxonomy_exists($name)?get_term_by('name',$a['options'][0],$name):false;
                        if(taxonomy_exists($name)&&!$term&&$a['options'][0]!=='')throw new InvalidArgumentException('Unknown variation attribute value.');
                        $attributes[$name]=$term?$term->slug:$a['options'][0];
                    } else {
                        $taxonomyId=taxonomy_exists($name)?(int)wc_attribute_taxonomy_id_by_name($name):0;
                        $attribute=new WC_Product_Attribute();$attribute->set_id($taxonomyId);$attribute->set_name($name);
                        $attribute->set_options($a['options']);$attribute->set_visible($a['visible']);$attribute->set_variation($a['variation']);$attribute->set_position($a['position']);
                        $attributes[]=$attribute;
                    }
                }
                $product->set_attributes($attributes);
            } else {
                if(in_array($key,['description','short_description'],true))$value=wp_kses_post($value);
                if(in_array($key,['sku','name'],true))$value=wc_clean($value);
                if(in_array($key,['regular_price','sale_price'],true))$value=$value===null?'':wc_format_decimal($value);
                $product->{'set_'.$key}($value);
            }
        }
    }
    public static function write(WP_REST_Request $request) {
        global $wpdb;
        $id=(int)$request->get_param('id');$body=$request->get_json_params();$transaction=false;
        try {
            if(!is_array($body)||!is_array($body['fields']??null)||!is_string($body['sku']??null)||!is_string($body['expectedRevision']??null)||!preg_match('/^[a-f0-9]{64}$/D',$body['expectedRevision']))throw new InvalidArgumentException('Expected product revision and SKU are required.');
            self::validate($body['fields']);
            $metaKeys=self::meta_keys($body['metaKeys']??[]);
            foreach(array_keys($body['fields']) as $key)if(str_starts_with($key,'meta_data:')&&!in_array(substr($key,10),$metaKeys,true))throw new InvalidArgumentException('Meta field is not mapped.');
            foreach(array_keys($body['fields']) as $key)if(str_starts_with($key,'meta_price:')&&!in_array(substr($key,11),$metaKeys,true))throw new InvalidArgumentException('Meta price is not mapped.');
            // Serialize exchange writes and reread after locking. Use WooCommerce CRUD for the actual update.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Transaction control cannot use a cached CRUD read.
            if($wpdb->query('START TRANSACTION')===false)throw new RuntimeException('Could not start product update.');
            $transaction=true;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Row lock must read the database, never the object cache.
            if(!$wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE",$id)))throw new RuntimeException('Product no longer exists.');
            clean_post_cache($id);$product=self::product($id);$before=self::snapshot($product,$metaKeys);
            if($product->is_type('variation'))foreach($body['fields'] as $key=>$value)
                if(in_array($key,['brands','description','short_description'],true)||str_starts_with($key,'meta_data:')){
                    if(!self::equal($before['fields'][$key],$value))throw new InvalidArgumentException('Change shared descriptions, brand and meta on the parent product.');
                    unset($body['fields'][$key]);
                }
            if($before['sku']!==$body['sku'])return new WP_Error('crm_product_conflict','Product SKU changed.',['status'=>409]);
            $same=true;foreach($body['fields'] as $key=>$value)if(!self::equal($before['fields'][$key],$value)){$same=false;break;}
            if($same)return self::response($before); // Safe retry after a lost successful response.
            if(!hash_equals($before['revision'],$body['expectedRevision']))return new WP_Error('crm_product_conflict','Product changed.',['status'=>409]);
            self::apply($product,$body['fields']);
            if(!$product->save())throw new RuntimeException('Product was not saved.');
            if(array_key_exists('brands',$body['fields'])) {
                $assigned=wp_set_object_terms($id,array_map('wc_clean',$body['fields']['brands']),'product_brand',false);
                if(is_wp_error($assigned))throw new RuntimeException('Product brand was not saved.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Commit the protected product update.
            if($wpdb->query('COMMIT')===false)throw new RuntimeException('Product commit failed.');
            $transaction=false;
            clean_post_cache($id);
            return self::response(self::snapshot(self::product($id),$metaKeys));
        } catch(InvalidArgumentException $e){return new WP_Error('crm_product_invalid',$e->getMessage(),['status'=>400]);}
        catch(Throwable $e){return new WP_Error('crm_product_failed','Product update was not confirmed. Read it again before retrying.',['status'=>503]);}
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Roll back the failed protected update.
        finally {if($transaction){$wpdb->query('ROLLBACK');clean_post_cache($id);}}
    }
    public static function equal($a,$b): bool {
        if(is_array($a)&&is_array($b)) {
            if(count($a)!==count($b)||array_diff(array_keys($a),array_keys($b)))return false;
            foreach($a as $key=>$value)if(!array_key_exists($key,$b)||!self::equal($value,$b[$key]))return false;
            return true;
        }
        if((is_int($a)||is_float($a))&&(is_int($b)||is_float($b)))return (float)$a===(float)$b;
        return $a===$b;
    }
}
