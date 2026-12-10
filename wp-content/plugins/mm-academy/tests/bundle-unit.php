<?php
/** Mocked order, DB and API contract regression; no live payment or network. */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' ) { exit; }
define('ABSPATH', __DIR__ . '/'); define('ARRAY_A', 'ARRAY_A');
class WP_Error { public function __construct(private string $code, private string $message) {} public function get_error_code(){return $this->code;} public function get_error_message(){return $this->message;} }
function is_wp_error($v){return $v instanceof WP_Error;}
function add_action(...$a){}
function add_filter($tag,$cb,...$rest){$GLOBALS['filters'][$tag][]=$cb;}
function apply_filters($tag,$value,...$args){foreach($GLOBALS['filters'][$tag]??[] as $cb){$value=$cb($value,...$args);}return $value;}
function get_post_meta($id,$key,$single){return $GLOBALS['meta'][$id][$key]??'';}
function get_post_field(...$args){return '';}
function wp_json_encode($v){return json_encode($v,JSON_UNESCAPED_UNICODE);}
function wp_salt($kind){return 'unit-test-only';}
function wp_generate_uuid4(){static $seq=0;return 'test-lock-'.(++$seq);}
function current_time(...$a){return '2026-12-09 10:00:00';}
function get_current_user_id(){return $GLOBALS['current_uid']??0;}
function get_userdata($id){return (object)['user_email'=>'mock@example.invalid'];}
function get_option($key,$default=false){return $GLOBALS['opts'][$key]??$default;}
function wc_get_product($id){return new MockProduct;}
function wc_get_order($id){return $GLOBALS['orders'][$id]??null;}
function as_enqueue_async_action(...$a){$GLOBALS['queues'][]=$a;}
function as_schedule_single_action(...$a){$GLOBALS['queues'][]=$a;}
function mm_academy_device_policy($id){return ['included'=>2];}
function mm_academy_device_quota($uid,$cid,$row){return ['p0'=>$GLOBALS['quota'],'p1'=>$GLOBALS['quota'],'p2'=>0,'p3'=>2,'p4'=>0,'p5'=>0,'p6'=>0];}
function mm_academy_license_applied_hash($spot,$indices,$device){return hash('sha256',wp_json_encode(['spot'=>$spot,'limit'=>$indices,'device'=>$device]));}
function wp_remote_post($url,$args){$GLOBALS['requests'][]=['url'=>$url,'body'=>json_decode($args['body'],true)];if(!empty($GLOBALS['timeout']))return new WP_Error('timeout','timeout');$part=json_decode($args['body'],true)['payload']??'';$remote=str_contains($part,'-part-')?substr(hash('sha256',$part),0,24):str_repeat('d',24);return ['status'=>200,'body'=>json_encode(['_id'=>$remote,'key'=>str_repeat('a',30).$remote])];}
function wp_remote_retrieve_response_code($r){return $r['status'];}
function wp_remote_retrieve_body($r){return $r['body'];}
class MockProduct{function is_type($t){return $t==='simple';}function get_status(){return 'publish';}function get_name(){return 'Mock';}}
class MockItem {function __construct(public array $snapshot){} function get_meta(...$a){return $this->snapshot;}function get_quantity(){return 1;}}
class MockOrder{public bool $paid=false;public float $refunded=0;public float $remaining=100;public int $line_refunded=0;public array $notes=[];function __construct(public int $id,public int $uid,public MockItem $item){}function get_id(){return $this->id;}function get_customer_id(){return $this->uid;}function get_payment_method(){return '';}function get_total_refunded(){return $this->refunded;}function get_remaining_refund_amount(){return $this->remaining;}function get_items(){return [$this->id+1000=>$this->item];}function get_qty_refunded_for_item($i){return $this->line_refunded;}function is_paid(){return $this->paid;}function add_order_note($note){$this->notes[]=$note;}}
/** Minimal query adapter for the exact SQL statements in access.php; not a MySQL simulator. */
class MockDB {
 public string $prefix='wp_';public array $rights=[],$licenses=[];public int $seq=0;
 function prepare($sql,...$args){return [$sql,$args];}
 function query($q){[$sql,$a]=$q;
  if(str_contains($sql,'INSERT IGNORE INTO wp_mm_entitlements')){
   [$u,$c,$o,$item,$id,$title,$spot,$indices]=$a;$key=$item.':'.$id;if(isset($this->rights[$key]))return 0;
   $this->rights[$key]=['id'=>++$this->seq,'user_id'=>$u,'course_id'=>$c,'order_id'=>$o,'order_item_id'=>$item,'section_id'=>$id,'section_title'=>$title,'spot_course_id'=>$spot,'spot_indices'=>$indices,'bundle_manifest'=>str_contains($sql,'bundle_manifest')?$a[8]:null,'license_scope'=>str_contains($sql,'license_scope')?$a[8]:'','state'=>'active'];return 1;
  }
  if(str_contains($sql,"SET state='refunded'")){[$item,$id]=$a;$key=$item.':'.$id;if(isset($this->rights[$key])&&$this->rights[$key]['state']==='active')$this->rights[$key]['state']='refunded';return 1;}
  if(str_contains($sql,'INSERT IGNORE INTO wp_mm_licenses')){[$u,$c,$scope]=$a;$key=$u.':'.$c.($scope!==''?':'.$scope:'');if(isset($this->licenses[$key]))return 0;$this->licenses[$key]=['id'=>++$this->seq,'user_id'=>$u,'course_id'=>$c,'spot_course_id'=>'','license_scope'=>$scope,'spot_courses'=>null,'remote_id'=>'','license_key'=>'','state'=>'pending','applied_hash'=>'','attempts'=>0,'policy_snapshot'=>'','lock_until'=>0,'lock_token'=>''];return 1;}
  if(str_contains($sql,'SET lock_until=')){[$until,$token,$u,$c,$scope,$now]=$a;$key=$u.':'.$c.($scope!==''?':'.$scope:'');if(!isset($this->licenses[$key])||$this->licenses[$key]['lock_until']>=$now)return 0;$this->licenses[$key]['lock_until']=$until;$this->licenses[$key]['lock_token']=$token;return 1;}
  throw new RuntimeException('Unexpected query: '.$sql);
 }
 function get_results($q,$mode=null){[$sql,$a]=$q;return array_values(array_filter($this->rights,fn($r)=>$r['user_id']===$a[0]&&$r['course_id']===$a[1]&&$r['state']==='active'&&(!str_contains($sql,'license_scope=%s')||$r['license_scope']===($a[2]??''))));}
 function get_col($q){return array_values(array_unique(array_column($this->get_results($q),'section_id')));}
 function get_row($q,$mode=null){[$sql,$a]=$q;return $this->licenses[$a[0].':'.$a[1].(!empty($a[2])?':'.$a[2]:'')]??null;}
 function get_var($q){[$sql,$a]=$q;
  if(str_contains($sql,'wp_mm_entitlements')){
   foreach($this->get_results($q) as $r){
    if(str_contains($sql,"license_scope = ''")&&$r['license_scope']!=='')continue;
    if(str_contains($sql,"license_scope <> ''")&&$r['license_scope']==='')continue;
    if(str_contains($sql,'order_item_id<>%d')&&$r['order_item_id']===$a[3])continue;
    return $r['id'];
   }return null;
  }
  $r=$this->licenses[$a[0].':'.$a[1].(!empty($a[2])?':'.$a[2]:'')]??[];return $r[str_contains($sql,'SELECT state')?'state':'id']??null;
 }
 function update($table,$data,$where){foreach($this->licenses as &$row){if($row['id']===$where['id']&&$row['lock_token']===$where['lock_token']){$row=array_merge($row,$data);return 1;}}return 0;}
}
$GLOBALS['wpdb']=$wpdb=new MockDB(); $GLOBALS['opts']=['mm_academy_access_schema'=>'4','mm_academy_activation_schema'=>'3','mm_academy_settings'=>['spot_api_key'=>'dummy-test','spot_test'=>true]]; $GLOBALS['quota']=2;$GLOBALS['requests']=[];$GLOBALS['queues']=[];
require dirname(__DIR__).'/includes/catalog.php';require dirname(__DIR__).'/includes/commerce.php';require dirname(__DIR__).'/includes/access.php';
$count=0;function check($condition,$label){global $count;if(!$condition)throw new RuntimeException('FAIL: '.$label);++$count;}
function err($value,$code){check(is_wp_error($value)&&$value->get_error_code()===$code,$code);}
$a=str_repeat('a',24);$b=str_repeat('b',24);$c=str_repeat('c',24);
$rows=[['id'=>'part_a','title'=>'A','enabled'=>true,'spot_course_id'=>$a,'spot_indices'=>''],['id'=>'part_b','title'=>'B','enabled'=>true,'spot_course_id'=>$b,'spot_indices'=>'1-3'],['id'=>'part_c','title'=>'C','enabled'=>true,'spot_course_id'=>$c,'spot_indices'=>'0-2'],['id'=>'old','title'=>'archived','enabled'=>false,'archived'=>true,'spot_course_id'=>str_repeat('f',24),'spot_indices'=>'']];
$GLOBALS['meta']=[42=>['_mm_academy_enabled'=>'yes','_mm_academy_delivery_mode'=>'bundle','_mm_academy_full_irr'=>'900000','_mm_academy_full_usd'=>'25.40','_mm_academy_sections'=>$rows]];
$q=mm_academy_quote(42,[],'full','USD');check(is_array($q),'bundle quote');check($q['total']==='25.40'&&$q['version']===3&&$q['delivery_mode']==='bundle','explicit bundle USD price/version');check(count($q['sections'])===3,'archived part excluded');check($q['sections'][0]['spot_indices']==='0-','whole course explicitly stored');check(mm_academy_quote(42,[],'full','IRR')['total']==='900000','independent IRR price');check(mm_academy_purchase_ready($q)===true,'valid bundle ready');
err(mm_academy_quote(42,['part_a'],'selected','USD'),'mm_section_unpriced');
// An existing v1.5 order must retain its shared-key behavior.
$q['version']=2;
$bad=$q;$bad['sections'][1]['spot_course_id']=$a;err(mm_academy_purchase_ready($bad),'mm_bundle_mapping');
$bad=$q;$bad['sections'][1]['spot_indices']='2-';err(mm_academy_purchase_ready($bad),'mm_bundle_mapping');
$bad=$q;$bad['sections']=array_slice($bad['sections'],0,1);err(mm_academy_purchase_ready($bad),'mm_bundle_mapping');
$bad=$q;$bad['sections'][1]['spot_indices']='0-6';check(mm_academy_bundle_cart_changed($q,$bad),'cart detects changed range');check(!mm_academy_bundle_cart_changed($q,$q),'same mapping');
$GLOBALS['opts']['mm_academy_access_schema']='2';err(mm_academy_purchase_ready($q),'bundle_schema');$GLOBALS['opts']['mm_academy_access_schema']='4';
$order=$GLOBALS['orders'][50]=new MockOrder(50,7,new MockItem($q));mm_academy_reconcile_order(50);check(count($wpdb->rights)===0,'unpaid rights not created');mm_academy_sync_license(7,42);check(count($GLOBALS['requests'])===0,'no API for unpaid order');
$order->paid=true;mm_academy_reconcile_order(50);mm_academy_reconcile_order(50);check(count($wpdb->rights)===3,'one right per paid component after replay');$rights=$wpdb->get_results(['query',[7,42]]);$delivery=mm_academy_delivery_from_rights($rights);check($delivery['limits']===[$a=>'0-',$b=>'1-3',$c=>'0-2'],'all independent course limits');err(mm_academy_delivery_from_rights(array_slice($rights,0,2)),'incomplete_bundle');
$bad=$q;$bad['sections'][0]['spot_indices']='';err(mm_academy_purchase_ready($bad),'mm_bundle_mapping');
$bad=$q;$bad['sections'][0]['id']=$bad['sections'][1]['id'];err(mm_academy_purchase_ready($bad),'mm_bundle_mapping');
$bad=$q;$bad['sections'][0]['spot_course_id']=$b;$bad['sections'][1]['spot_course_id']=$a;$bad['sections'][0]['spot_indices']='1-3';$bad['sections'][1]['spot_indices']='0-';check(mm_academy_bundle_cart_changed($q,$bad),'cart detects swapped component mappings');
// Product edited after purchase: worker must not load the new catalogue.
$GLOBALS['meta'][42]['_mm_academy_sections'][0]['spot_course_id']=str_repeat('e',24);
mm_academy_sync_license(7,42);check(count($GLOBALS['requests'])===1,'one remote create request');$payload=$GLOBALS['requests'][0]['body'];check($payload['course']===[$a,$b,$c]&&$payload['data']['limit']===$delivery['limits'],'exact paid snapshot, not edited product');check($payload['device']['p0']===2,'shared device cap');check($wpdb->licenses['7:42']['state']==='active'&&json_decode($wpdb->licenses['7:42']['spot_courses'],true)===[$a,$b,$c],'remote license persisted');mm_academy_sync_license(7,42);check(count($GLOBALS['requests'])===1,'sync replay no duplicate license');err(mm_academy_quote(42,[],'full','USD',7),'mm_already_owned');
$GLOBALS['quota']=3;mm_academy_sync_license(7,42);check(count($GLOBALS['requests'])===2,'device change edits existing license');check(!isset($GLOBALS['requests'][1]['body']['course'])&&$GLOBALS['requests'][1]['body']['device']['p0']===3&&str_ends_with($GLOBALS['requests'][1]['url'],str_repeat('d',24)),'same remote ID and no unsupported course edit');
$order->refunded=100;$order->remaining=0;mm_academy_reconcile_order(50);mm_academy_sync_license(7,42);check($wpdb->licenses['7:42']['state']==='revocation_required','refund requires panel revocation');check(count($GLOBALS['requests'])===2,'refund never creates a replacement key');
// Uncertain creation must not retry without staff reconciliation.
$order2=$GLOBALS['orders'][51]=new MockOrder(51,8,new MockItem($q));$order2->paid=true;mm_academy_reconcile_order(51);$GLOBALS['timeout']=true;mm_academy_sync_license(8,42);$n=count($GLOBALS['requests']);mm_academy_sync_license(8,42);check($wpdb->licenses['8:42']['state']==='needs_review'&&count($GLOBALS['requests'])===$n,'uncertain response does not recreate');$GLOBALS['timeout']=false;
// Legacy chapter delivery still combines ranges under a single course ID.
$legacy=mm_academy_delivery_from_rights([['spot_course_id'=>$a,'spot_indices'=>'0-2'],['spot_course_id'=>$a,'spot_indices'=>'3-5']]);check($legacy===['bundle'=>false,'limits'=>[$a=>'0-5'],'courses'=>[$a]],'legacy ranges combine unchanged');err(mm_academy_delivery_from_rights([['spot_course_id'=>$a,'spot_indices'=>'0-']]),'invalid_mapping');
$legacy_row=['remote_id'=>str_repeat('d',24),'spot_course_id'=>$a];check(mm_academy_delivery_matches_license($legacy_row,$legacy),'legacy remote row compatible');check(!mm_academy_delivery_matches_license($legacy_row,$delivery),'never repurpose a legacy key for a bundle');
// New 1.6 paid selections use a distinct durable license scope per component.
$GLOBALS['meta'][42]['_mm_academy_sections']=$rows;
foreach([['100000','10.00'],['200000','20.00'],['300000','30.00']] as $i=>$prices){
 $GLOBALS['meta'][42]['_mm_academy_sections'][$i]['price_irr']=$prices[0];
 $GLOBALS['meta'][42]['_mm_academy_sections'][$i]['price_usd']=$prices[1];
}
$GLOBALS['meta'][42]['_mm_academy_full_irr']='450000';
$GLOBALS['meta'][42]['_mm_academy_full_usd']='45.00';
$GLOBALS['current_uid']=9;
$one=mm_academy_quote(42,['part_a'],'selected','USD',9);
check($one['total']==='10.00'&&$one['version']===3&&count($one['sections'])===1,'one independent course price');
check(mm_academy_purchase_ready($one)===true,'one component ready');
check(mm_academy_quote(42,['part_a','part_c'],'selected','IRR',9)['total']==='400000','two selected IRR price');
check(mm_academy_quote(42,['part_a','part_b'],'selected','USD',9)['total']==='30.00','two selected USD price');
check(mm_academy_quote(42,[],'full','IRR',9)['total']==='450000','independent full IRR');
check(mm_academy_quote(42,[],'full','USD',9)['total']==='45.00','independent full USD discount');
err(mm_academy_quote(42,['old'],'selected','USD',9),'mm_section_unknown');
$bad=$one;$bad['sections'][0]['spot_course_id']='bad';err(mm_academy_purchase_ready($bad),'mm_bundle_mapping');
check(mm_academy_bundle_cart_changed($q,mm_academy_quote(42,[],'full','USD',9)),'old cart snapshot invalidated');
$o=$GLOBALS['orders'][60]=new MockOrder(60,9,new MockItem($one));$n=count($GLOBALS['requests']);
mm_academy_reconcile_order(60);mm_academy_sync_license(9,42,$a);check(count($GLOBALS['requests'])===$n,'unpaid independent order creates no remote key');
$o->paid=true;mm_academy_reconcile_order(60);mm_academy_reconcile_order(60);mm_academy_sync_license(9,42,$a);mm_academy_sync_license(9,42,$a);
check(count($GLOBALS['requests'])===$n+1,'first paid component issues exactly one key');
check($GLOBALS['requests'][$n]['body']['course']===[$a]&&$GLOBALS['requests'][$n]['body']['data']['limit']===[$a=>'0-'],'first license only selected independent content');
check($wpdb->licenses['9:42:'.$a]['state']==='active','independent scope active');
$first=$wpdb->licenses['9:42:'.$a]['remote_id'];
check(mm_academy_owned_sections(9,42)===['part_a'],'only purchased part owned');
err(mm_academy_quote(42,['part_a'],'selected','USD',9),'mm_section_owned');
$upgrade=mm_academy_quote(42,[],'full','USD',9);
check($upgrade['total']==='45.00'&&array_column($upgrade['sections'],'id')===['part_b','part_c'],'complete remaining only capped by full price');
check(mm_academy_quote(42,[],'full','IRR',9)['total']==='450000','remaining IRR uses cap');
check(mm_academy_purchase_ready($upgrade)===true,'partial owner can complete bundle');
$o2=$GLOBALS['orders'][61]=new MockOrder(61,9,new MockItem($upgrade));$o2->paid=true;mm_academy_reconcile_order(61);
mm_academy_sync_license(9,42,$b);mm_academy_sync_license(9,42,$c);
check(count($GLOBALS['requests'])===$n+3,'completion creates exactly two new keys');
check($GLOBALS['requests'][$n+1]['body']['course']===[$b]&&$GLOBALS['requests'][$n+2]['body']['course']===[$c],'no unpurchased mapping included');
check($wpdb->licenses['9:42:'.$a]['remote_id']===$first,'first key unchanged');
check($wpdb->licenses['9:42:'.$b]['remote_id']!==$first&&$wpdb->licenses['9:42:'.$c]['remote_id']!==$first,'new key per component');
check(mm_academy_owned_sections(9,42,$b)===['part_b'],'scoped ownership only B');
err(mm_academy_quote(42,[],'full','USD',9),'mm_already_owned');
$o2->refunded=45;$o2->remaining=0;mm_academy_reconcile_order(61);mm_academy_sync_license(9,42,$b);mm_academy_sync_license(9,42,$c);
check($wpdb->licenses['9:42:'.$a]['state']==='active'&&$wpdb->licenses['9:42:'.$b]['state']==='revocation_required'&&$wpdb->licenses['9:42:'.$c]['state']==='revocation_required','refund affects only paid components of refunded order');
check(mm_academy_owned_sections(9,42)===['part_a'],'prior purchase survives completion refund');
// A new buyer can buy the full package for a separate price in one line.
$GLOBALS['current_uid']=10;$full=mm_academy_quote(42,[],'full','USD',10);$o3=$GLOBALS['orders'][62]=new MockOrder(62,10,new MockItem($full));$o3->paid=true;mm_academy_reconcile_order(62);$n=count($GLOBALS['requests']);
foreach([$a,$b,$c] as $scope){mm_academy_sync_license(10,42,$scope);}
check(count($GLOBALS['requests'])===$n+3&&count(mm_academy_owned_sections(10,42))===3,'full package grants all three independently');
// One component fails with an uncertain response; another still issues normally.
$GLOBALS['current_uid']=11;$pair=mm_academy_quote(42,['part_a','part_b'],'selected','USD',11);$o4=$GLOBALS['orders'][63]=new MockOrder(63,11,new MockItem($pair));$o4->paid=true;mm_academy_reconcile_order(63);
$GLOBALS['timeout']=true;mm_academy_sync_license(11,42,$a);$n=count($GLOBALS['requests']);mm_academy_sync_license(11,42,$a);check(count($GLOBALS['requests'])===$n,'uncertain part does not duplicate');
$GLOBALS['timeout']=false;mm_academy_sync_license(11,42,$b);check($wpdb->licenses['11:42:'.$a]['state']==='needs_review'&&$wpdb->licenses['11:42:'.$b]['state']==='active','failure isolated to one part');
// Zero and missing amounts are distinct and currencies never convert.
$GLOBALS['meta'][42]['_mm_academy_sections'][0]['price_usd']='0.00';check(mm_academy_quote(42,['part_a'],'selected','USD',12)['total']==='0.00','free part valid');
$GLOBALS['meta'][42]['_mm_academy_sections'][0]['price_usd']='';err(mm_academy_quote(42,['part_a'],'selected','USD',12),'mm_section_unpriced');
check(mm_academy_quote(42,['part_a'],'selected','IRR',12)['total']==='100000','IRR unaffected by missing USD');
echo "PASS: $count legacy and independent bundle/order/API contract assertions (mock only)\n";
