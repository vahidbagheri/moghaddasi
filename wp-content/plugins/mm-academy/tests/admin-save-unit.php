<?php
/** Regression for actual editor hook and policy filter; isolated PHP mocks, not live WP. */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' ) { exit; }
define('ABSPATH', __DIR__ . '/');
class WP_Error {
    function __construct(private string $code, private string $message) {}
    function get_error_code(){ return $this->code; }
    function get_error_message(){ return $this->message; }
}
class WC_Admin_Meta_Boxes {
    public static array $meta_box_errors = [];
    static function add_error($text){ self::$meta_box_errors[]=$text; }
}
function is_wp_error($v){ return $v instanceof WP_Error; }
function add_action($tag,$cb,$priority=10,$accepted=1){ $GLOBALS['hooks'][$tag][$priority][]=[$cb,$accepted]; }
function add_filter($tag,$cb,$priority=10,$accepted=1){ add_action($tag,$cb,$priority,$accepted); }
function do_action($tag,...$args){ $groups=$GLOBALS['hooks'][$tag]??[]; ksort($groups); foreach($groups as $group) foreach($group as [$cb,$n]) $cb(...array_slice($args,0,$n)); }
function apply_filters($tag,$value,...$args){ $groups=$GLOBALS['hooks'][$tag]??[]; ksort($groups); foreach($groups as $group) foreach($group as [$cb,$n]) $value=$cb(...array_slice([$value,...$args],0,$n)); return $value; }
function wp_unslash($v){ return $v; }
function sanitize_text_field($v){ return is_scalar($v)?trim(strip_tags((string)$v)):''; }
function sanitize_textarea_field($v){ return sanitize_text_field($v); }
function sanitize_key($v){ return preg_replace('/[^a-z0-9_-]/','',strtolower($v)); }
function wp_verify_nonce($v,$a){ return $v==='unit'&&$a==='mm_academy_product'; }
function current_user_can(...$args){ return $GLOBALS['can_edit']??true; }
function absint($v){ return abs((int)$v); }
function wp_generate_uuid4(){ static $n=0; return sprintf('a0000000-0000-4000-8000-%012d',++$n); }
function get_post_meta($id,$key,$single){ return $GLOBALS['meta'][$id][$key]??''; }
function update_post_meta($id,$key,$v){ $GLOBALS['meta'][$id][$key]=$v; return true; }
function get_post_field(...$args){ return ''; }
function wp_json_encode($v){ return json_encode($v); }
function wc_get_product($id){ return new MockProduct($id); }
class MockProduct {
    function __construct(private int $id){}
    function get_id(){return $this->id;}
    function is_type($t){return $t==='simple';}
    function get_status(){return 'publish';}
    function get_name(){return 'Fixture';}
    function set_virtual($v){}
    function set_sold_individually($v){}
    function set_manage_stock($v){}
    function set_stock_status($v){}
    function save(){return $this->id;}
}
class MockDB {
    public string $prefix='wp_';
    public bool $has_orders=false,$has_rights=false;
    function prepare($sql,...$args){return $sql;}
    function get_var($sql){if(str_contains($sql,'woocommerce_order_itemmeta'))return $this->has_orders?1:null; if(str_contains($sql,'mm_entitlements'))return $this->has_rights?1:null; throw new RuntimeException('Unexpected SQL: '.$sql);}
}
$GLOBALS['wpdb']=$wpdb=new MockDB();
foreach (['catalog','commerce','admin','access','license-policy'] as $name) require dirname(__DIR__).'/includes/'.$name.'.php';
$checks=0;
function check($ok,$label){global $checks; if(!$ok)throw new RuntimeException('FAIL: '.$label);++$checks;}
function save_editor($id,$mode,$rows,$irr='',$usd='',$extra=[]){
    WC_Admin_Meta_Boxes::$meta_box_errors=[];
    $_POST=array_merge(['mm_academy_product_nonce'=>'unit','mm_sections_complete'=>'1','_mm_academy_enabled'=>'yes','_mm_academy_delivery_mode'=>$mode,'_mm_academy_full_irr'=>$irr,'_mm_academy_full_usd'=>$usd,'_mm_spot_course_id'=>str_repeat('f',24),'_mm_academy_summary'=>'Description','mm_sections'=>$rows,'mm_license_policy_complete'=>'1','mm_license_policy'=>['included'=>2,'platforms'=>array_fill_keys(array_keys(mm_academy_platforms()),2),'price_irr'=>'400000','price_usd'=>'4.25']],$extra);
    do_action('woocommerce_process_product_meta',$id);
    return WC_Admin_Meta_Boxes::$meta_box_errors;
}
function editor_rows($id){
    // Match the native panel's two separate mapping fields, including hidden ones.
    return array_map(static function($row)use($id){$row['spot_indices']=$row['single_indices']??(mm_academy_is_bundle($id)?'':$row['spot_indices']); return $row;},mm_academy_sections($id));
}
function can_buy($id){return apply_filters('woocommerce_is_purchasable',true,wc_get_product($id));}
function rejected_quote($id){return is_wp_error(mm_academy_quote($id,[],'full','IRR'));}
$a=str_repeat('a',24);$b=str_repeat('b',24);
check(!save_editor(42,'bundle',[]),'empty bundle editor saves');
check(mm_academy_is_bundle(42),'mode is persisted even without rows');
check(mm_academy_bundle_setup_pending(42),'empty configuration flagged');
check(!can_buy(42)&&rejected_quote(42),'empty configuration cannot be bought');
check(mm_academy_catalog_price(42,'IRR')==='','empty configuration has no public sale price');
$row1=array_merge(mm_academy_admin_default_row(),['title'=>'First','spot_course_id'=>$a,'price_irr'=>'1000','price_usd'=>'4.50','spot_indices'=>'0-2']);
check(!save_editor(42,'bundle',[$row1],'1700','7.25'),'single component plus prices save');
$saved=mm_academy_sections(42);$id1=$saved[0]['id'];
check($saved[0]['spot_course_id']===$a&&$saved[0]['price_usd']==='4.50','partial component retained');
check($saved[0]['single_indices']==='0-2'&&$saved[0]['spot_indices']==='','single mode range retained separately');
check(!can_buy(42)&&mm_academy_catalog_price(42,'IRR')===''&&rejected_quote(42),'even priced incomplete bundle cannot sell');
$rows=editor_rows(42);$rows[]=array_merge(mm_academy_admin_default_row(),['title'=>'Second','price_irr'=>'1500','price_usd'=>'5.25','spot_indices'=>'3-5']);
check(!save_editor(42,'bundle',$rows,'1700','7.25'),'missing second ID saves for later');
check(count(mm_academy_sections(42))===2&&mm_academy_is_bundle(42),'both rows and mode retained');
check(mm_academy_bundle_setup_pending(42)&&!can_buy(42),'missing ID blocks sale');
$rows=editor_rows(42);$rows[1]['spot_course_id']=$a;
check(!save_editor(42,'bundle',$rows,'1700','7.25'),'duplicate ID remains editable');
check(mm_academy_bundle_setup_pending(42)&&rejected_quote(42),'duplicate ID blocks quote');
$rows=editor_rows(42);$rows[1]['spot_course_id']=$b;$rows[1]['bundle_indices']='5-2';
check(!save_editor(42,'bundle',$rows,'1700','7.25'),'invalid range retained as incomplete setup');
check(mm_academy_bundle_setup_pending(42)&&!can_buy(42),'invalid range blocks purchase');
$rows=editor_rows(42);$rows[1]['bundle_indices']='1-3';
check(!save_editor(42,'bundle',$rows,'1700','7.25'),'complete configuration saves');
check(!mm_academy_bundle_setup_pending(42)&&can_buy(42),'valid bundle becomes purchasable');
check(mm_academy_catalog_price(42,'USD')==='7.25','independent complete dollar price');
$q=mm_academy_quote(42,[],'full','IRR');check(is_array($q)&&$q['total']==='1700'&&count($q['sections'])===2,'full quote includes both parts');
$q=mm_academy_quote(42,[$id1],'selected','USD');check(is_array($q)&&$q['total']==='4.50'&&$q['sections'][0]['spot_indices']==='0-','individual price and full range remain correct');
check(mm_academy_device_policy(42)['price_usd']==='4.25','real policy hook saves independent device price');
$rows=editor_rows(42);$rows[0]['price_irr']='invalid';$before=$GLOBALS['meta'][42];
check((bool)save_editor(42,'bundle',$rows,'1700','7.25')&&$GLOBALS['meta'][42]===$before,'invalid price still rejected atomically');
check((bool)save_editor(42,'single',editor_rows(42),'1700','7.25',['mm_sections_complete'=>'0'])&&$GLOBALS['meta'][42]===$before,'truncated form cannot change mode');
check((bool)save_editor(42,'single',editor_rows(42),'1700','7.25',['mm_license_policy_complete'=>'0'])&&$GLOBALS['meta'][42]===$before,'truncated policy cannot change mode');
check(!save_editor(42,'single',editor_rows(42),'1700','7.25'),'unsold bundle can switch back to single');
check(!mm_academy_is_bundle(42)&&mm_academy_sections(42)[0]['spot_indices']==='0-2','original single mapping restored');
check(mm_academy_sections(42)[1]['spot_course_id']===$b&&mm_academy_sections(42)[1]['bundle_indices']==='1-3','bundle mapping preserved on switching back');
check(!save_editor(42,'bundle',editor_rows(42),'1700','7.25'),'unsold single can return to valid bundle');
check(!mm_academy_bundle_setup_pending(42)&&mm_academy_sections(42)[0]['id']===$id1,'mappings and stable IDs survive repeated switch');
$before=$GLOBALS['meta'][42];$wpdb->has_orders=true;
check((bool)save_editor(42,'single',editor_rows(42),'1700','7.25')&&$GLOBALS['meta'][42]===$before,'existing order prevents mode switch');
$rows=editor_rows(42);$rows[0]['spot_course_id']='';
check((bool)save_editor(42,'bundle',$rows,'1700','7.25')&&$GLOBALS['meta'][42]===$before,'existing order prevents invalid mapping change');
$rows=editor_rows(42);$rows[0]['price_irr']='1200';
check(!save_editor(42,'bundle',$rows,'1700','7.25')&&mm_academy_sections(42)[0]['price_irr']==='1200','existing order permits price edit');
$wpdb->has_orders=false;$wpdb->has_rights=true;$before=$GLOBALS['meta'][42];
check((bool)save_editor(42,'single',editor_rows(42),'1700','7.25')&&$GLOBALS['meta'][42]===$before,'existing rights alone prevent mode change');
$wpdb->has_rights=false;
$rows=editor_rows(42);foreach($rows as &$r){$r['price_irr']='';$r['price_usd']='';}unset($r);
check(!save_editor(42,'bundle',$rows),'complete mappings without prices can be saved');
check(mm_academy_bundle_setup_pending(42)&&!can_buy(42)&&rejected_quote(42),'all prices missing blocks sales');
check(!save_editor(42,'bundle',editor_rows(42),'0',''),'zero is a configured price');
check(!mm_academy_bundle_setup_pending(42)&&can_buy(42),'free full bundle allowed');
$before=$GLOBALS['meta'][42];
check(!save_editor(42,'single',editor_rows(42),'0','',['mm_academy_product_nonce'=>'bad'])&&$GLOBALS['meta'][42]===$before,'invalid nonce does not write');
$GLOBALS['can_edit']=false;check(!save_editor(42,'single',editor_rows(42),'0','')&&$GLOBALS['meta'][42]===$before,'unauthorized editor does not write');
echo "PASS: $checks native editor, draft, purchase and history assertions (mock only)\n";
