<?php
if (PHP_SAPI!=='cli' || defined('ABSPATH')) exit;
define('ABSPATH',__DIR__.'/');
$hooks=[]; $enabled=true; $checkout=true; $uid=0;
function add_action(...$a){} function add_filter($name,$fn,...$a){$GLOBALS['hooks'][$name]=$fn;}
function apply_filters($name,$v,...$args){return $name==='mm_academy_disable_checkout_addresses'?$GLOBALS['enabled']:$v;}
function did_action($s){return 1;} function wp_doing_ajax(){return false;} function is_checkout(){return $GLOBALS['checkout'];} function is_wc_endpoint_url($s){return false;} function is_order_received_page(){return false;}
function mm_academy_is_course($id){return $id===1;} function get_current_user_id(){return $GLOBALS['uid'];}
class WC_Customer{function __construct($id){} function __call($m,$a){return str_ends_with($m,'country')?'DE':(str_ends_with($m,'city')?'Berlin':'');}}
class Item{function __construct(public $virtual){} function is_virtual(){return $this->virtual;}}
class Cart{public $items=[]; function is_empty(){return !$this->items;} function get_cart(){return $this->items;}}
class Countries{function get_base_country(){return 'IR';}}
$wc=(object)['cart'=>new Cart,'countries'=>new Countries];function WC(){return $GLOBALS['wc'];}
require __DIR__.'/../includes/digital-checkout.php';
$n=0;function check($b,$s){global $n;if(!$b){fwrite(STDERR,"FAIL $s\n");exit(1);}echo 'PASS '.(++$n)." $s\n";}
check(!mm_academy_digital_checkout(),'empty cart');
$wc->cart->items=[['product_id'=>1,'data'=>new Item(true)]];check(mm_academy_digital_checkout(),'virtual academy course');
$wc->cart->items[]=['product_id'=>2,'data'=>new Item(false)];check(!mm_academy_digital_checkout(),'mixed cart');array_pop($wc->cart->items);
$enabled=false;check(!mm_academy_digital_checkout(),'reversible filter');$enabled=true;
$address=['type'=>'text','required'=>true,'label'=>'Address','placeholder'=>'Street address','description'=>'Enter an address'];
$fields=['billing'=>['billing_city'=>$address,'billing_email'=>['required'=>true],'billing_country'=>$address],'shipping'=>['shipping_address_2'=>$address]];
$out=$hooks['woocommerce_checkout_fields']($fields);check(count($out['billing'])===3 && $out['billing']['billing_city']['type']==='hidden' && !$out['billing']['billing_city']['required'],'retain hidden field');check($out['billing']['billing_email']===$fields['billing']['billing_email'],'contact unchanged');
foreach ([$out['billing']['billing_city'],$out['billing']['billing_country'],$out['shipping']['shipping_address_2']] as $field) {
    check($field['label']==='' && $field['placeholder']==='' && $field['description']==='' && $field['mm_academy_hidden_location']===true,'suppress hidden address copy and mark its wrapper');
}
$hidden_html='<p><input type="hidden" name="unrelated"></p>';
check($hooks['woocommerce_form_field_hidden']($hidden_html,'unrelated',[])===$hidden_html,'unrelated hidden field unchanged');
$wc->cart->items[]=['product_id'=>2,'data'=>new Item(false)];check($hooks['woocommerce_checkout_fields']($fields)===$fields,'mixed cart retains address labels');array_pop($wc->cart->items);
$checkout=false;check($hooks['woocommerce_checkout_fields']($fields)===$fields,'non checkout unchanged');$checkout=true;
check(mm_academy_existing_location('billing')['country']==='IR','guest base country');$uid=7;
$out=$hooks['woocommerce_checkout_posted_data'](['billing_city'=>'tampered','billing_email'=>'test@example.test']);check($out['billing_city']==='Berlin' && $out['billing_country']==='DE' && $out['billing_email']==='test@example.test','saved native location preserved');
$locale=mm_academy_hide_address_fields(['country'=>['required'=>true],'city'=>['required'=>true]]);check($locale['country']['required'] && $locale['city']['hidden'] && !$locale['city']['required'],'locale preserves internal country');
