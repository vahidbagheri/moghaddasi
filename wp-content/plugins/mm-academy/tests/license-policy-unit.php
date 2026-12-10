<?php
/** Offline contract tests for device policy and order-paid idempotency; no real API/payment. */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' ) { exit; }
define('ABSPATH', __DIR__ . '/');
define('ARRAY_A','ARRAY_A');
$GLOBALS['mm_test_policy'] = array('included'=>2, 'platforms'=>array('p1'=>2,'p2'=>2,'p3'=>2,'p4'=>2,'p5'=>0,'p6'=>0),'price_irr'=>'500000','price_usd'=>'5.00');
$GLOBALS['mm_test_orders'] = array();
$GLOBALS['mm_test_queued'] = 0;
function get_option($key,$default=false){return $key==='mm_academy_activation_schema'?'3':($key==='mm_academy_access_schema'?'4':$default);}
function add_action(...$a){}
function add_filter(...$a){}
function absint($value){return abs((int)$value);}
function get_post_meta($id,$key,$single=true){return $key === '_mm_license_policy' && (int)$id === 39 ? $GLOBALS['mm_test_policy'] : '';}
function mm_academy_minor_units($str,$currency) {
    if (!is_scalar($str) || !preg_match('/^\d+(?:\.\d{1,2})?$/', (string)$str)) {return null;}
    return (int)round((float)$str * ($currency==='USD' ? 100 : 1));
}
function mm_academy_decimal($minor,$currency){return number_format($minor/($currency==='USD'?100:1),$currency==='USD'?2:0,'.','');}
function wp_json_encode($v){return json_encode($v);}
function mm_academy_is_course($id){return $id === 39;}
function mm_academy_valid_currency($s){return in_array($s,array('IRR','USD'),true);}
function mm_academy_owned_sections($uid,$cid,$scope=null){return ($uid===7&&$cid===39&&($scope===null||$scope===''||in_array($scope,$GLOBALS['test_scopes']??[],true)))?array('chapter1'):array();}
function get_the_title($id){return 'آموزش آزمایشی';}
function current_time($name,$utc=false){return '2026-12-08 10:00:00';}
function wc_get_order($id){return $GLOBALS['mm_test_orders'][$id] ?? null;}
function mm_academy_order_payment_confirmed( $order ): bool { return $order && $order->is_paid(); }
function mm_academy_access_queue(...$a){$GLOBALS['mm_test_queued']++;}
class WP_Error {private $code;private $message;public function __construct($code,$message){$this->code=$code;$this->message=$message;}public function get_error_code(){return $this->code;}public function get_error_message(){return $this->message;}}
function is_wp_error($v){return $v instanceof WP_Error;}
class WC_Order {
    private int $id; private bool $paid; private array $meta; public array $notes=[];
    public function __construct(int $id, bool $paid, array $meta){$this->id=$id;$this->paid=$paid;$this->meta=$meta;}
    public function is_paid(){return $this->paid;}
    public function get_meta($key,$single=true){return $this->meta[$key] ?? null;}
    public function get_customer_id(){return 7;}
    public function add_order_note($note){$this->notes[]=$note;}
}
class MM_Test_DB {
    public string $prefix='wp_'; public array $requests=[]; public array $license=[];
    public function prepare($sql,...$vals) {
        foreach ($vals as $value) {
            $where = strpos($sql,'%d');
            $symbol = '%d';
            if ($where === false || (($pos=strpos($sql,'%s'))!==false && $pos<$where)) {$symbol='%s';$where=strpos($sql,'%s');}
            if($where===false)continue;
            $out=$symbol==='%d'?(string)(int)$value:"'".addslashes((string)$value)."'";
            $sql=substr_replace($sql,$out,$where,2);
        }
        return $sql;
    }
    public function get_results($sql,$mode=null) {
        if (str_contains($sql,'mm_activation_requests')) {
            preg_match('/user_id=(\d+)/',$sql,$uid); preg_match('/course_id=(\d+)/',$sql,$course); preg_match("/license_scope='([^']*)'/",$sql,$scope);
            $counts=[];
            foreach($this->requests as $row){
                if($row['user_id']!==(int)($uid[1]??0)||$row['course_id']!==(int)($course[1]??0)||!in_array($row['state'],['paid','refund_review'],true)||($row['license_scope']??'')!==($scope[1]??''))continue;
                $p=$row['platform'];$counts[$p]=($counts[$p]??0)+1;
            }
            return array_map(static fn($k,$v)=>array('platform'=>$k,'quantity'=>$v),array_keys($counts),array_values($counts));
        }
        return [];
    }
    public function get_var($sql){return 'Part title';}
    public function get_row($sql,$mode=null){
        if(str_contains($sql,'mm_licenses')){preg_match("/license_scope='([^']*)'/",$sql,$scope); return array_merge($this->license,['license_scope'=>$scope[1]??'']);}
        return null;
    }
    public function query($sql){
        if(str_contains($sql,"SET state='paid'")){
            preg_match('/WHERE id=(\d+) AND order_id=(\d+)/',$sql,$m);
            $id=(int)($m[1]??0); $order=(int)($m[2]??0); preg_match("/license_scope='([^']*)'/",$sql,$scope);
            if(isset($this->requests[$id]) && $this->requests[$id]['order_id']===$order && $this->requests[$id]['state']==='pending'&&($this->requests[$id]['license_scope']??'')===($scope[1]??'')){$this->requests[$id]['state']='paid';return 1;}
            return 0;
        }
        return 0;
    }
}
function eq($actual,$expected,$label){if($actual!==$expected){throw new RuntimeException("$label expected ".var_export($expected,true)." got ".var_export($actual,true));}echo "PASS $label\n";}
$GLOBALS['wpdb']=$wpdb=new MM_Test_DB();
$wpdb->license=array('id'=>1,'user_id'=>7,'course_id'=>39,'policy_snapshot'=>'','state'=>'active','remote_id'=>'remote','license_key'=>'sample','spot_course_id'=>'demo');
require dirname(__DIR__).'/includes/license-policy.php';
eq(count(mm_academy_platforms()),6,'six platforms');
$quota=mm_academy_device_quota(7,39,$wpdb->license);
eq($quota['p0'],2,'base total two');
eq($quota['p1'],2,'base Windows two');
eq($quota['p3'],2,'base Linux two');
eq($quota['p5'],0,'iOS not enabled by default');
eq(mm_academy_activation_quote(7,39,'p1','IRR')['minor'],500000,'server verified IRR quote');
eq(mm_academy_activation_quote(7,39,'p1','USD')['minor'],500,'server verified USD quote');
eq(mm_academy_activation_quote(6,39,'p1','IRR')->get_error_code(),'no_ownership','no cross-account upgrade');
eq(mm_academy_activation_quote(7,39,'p5','IRR')->get_error_code(),'capacity','blocked OS cannot be purchased');
$hash=mm_academy_license_applied_hash('spot','1-3',$quota);
$wpdb->requests[1]=array('id'=>1,'user_id'=>7,'course_id'=>39,'order_id'=>555,'platform'=>'p1','state'=>'pending');
eq(mm_academy_device_quota(7,39,$wpdb->license)['p0'],2,'unpaid invoice grants nothing');
$meta=array('_mm_activation_upgrade'=>array('request_id'=>1,'course_id'=>39,'platform'=>'p1'));
$GLOBALS['mm_test_orders'][555]=new WC_Order(555,true,$meta);
mm_academy_activation_order_paid(555);
eq(mm_academy_device_quota(7,39,$wpdb->license)['p0'],3,'paid invoice raises total to three');
eq(mm_academy_device_quota(7,39,$wpdb->license)['p1'],3,'paid Windows raises OS to three');
eq(mm_academy_device_quota(7,39,$wpdb->license)['p3'],2,'paid Windows leaves Linux unchanged');
eq($GLOBALS['mm_test_queued'],1,'exactly one sync queued after first payment');
mm_academy_activation_order_paid(555);
eq(mm_academy_device_quota(7,39,$wpdb->license)['p0'],3,'webhook replay has no extra slot');
eq($GLOBALS['mm_test_queued'],1,'webhook replay no duplicate sync');
eq($hash===mm_academy_license_applied_hash('spot','1-3',mm_academy_device_quota(7,39,$wpdb->license)),false,'device change invalidates sync hash');
$wpdb->requests[2]=array('id'=>2,'user_id'=>7,'course_id'=>39,'order_id'=>556,'platform'=>'p3','state'=>'pending');
$GLOBALS['mm_test_orders'][556]=new WC_Order(556,false,array('_mm_activation_upgrade'=>array('request_id'=>2,'course_id'=>39,'platform'=>'p3')));
mm_academy_activation_order_paid(556);
eq(mm_academy_device_quota(7,39,$wpdb->license)['p0'],3,'unpaid Linux request grants nothing');
$scopeA=str_repeat('a',24); $scopeB=str_repeat('b',24); $GLOBALS['test_scopes']=[$scopeA,$scopeB];
$licA=array_merge($wpdb->license,['license_scope'=>$scopeA]); $licB=array_merge($wpdb->license,['license_scope'=>$scopeB]);
eq(mm_academy_device_quota(7,39,$licA)['p0'],2,'legacy upgrade not inherited by a new independent part');
eq(mm_academy_activation_quote(7,39,'p1','USD',$scopeA)['license_scope'],$scopeA,'device quote is bound to the selected part');
eq(mm_academy_activation_quote(7,39,'p1','USD',str_repeat('c',24))->get_error_code(),'no_ownership','no upgrade for unowned part');
$wpdb->requests[3]=['id'=>3,'user_id'=>7,'course_id'=>39,'order_id'=>557,'platform'=>'p1','license_scope'=>$scopeA,'state'=>'pending'];
$GLOBALS['mm_test_orders'][557]=new WC_Order(557,true,['_mm_activation_upgrade'=>['request_id'=>3,'course_id'=>39,'platform'=>'p1','license_scope'=>$scopeB]]);
mm_academy_activation_order_paid(557);eq($wpdb->requests[3]['state'],'pending','wrong part in payment snapshot does not grant upgrade');
$GLOBALS['mm_test_orders'][557]=new WC_Order(557,true,['_mm_activation_upgrade'=>['request_id'=>3,'course_id'=>39,'platform'=>'p1','license_scope'=>$scopeA]]);
mm_academy_activation_order_paid(557);eq(mm_academy_device_quota(7,39,$licA)['p0'],3,'paid device expansion only for part A');
eq(mm_academy_device_quota(7,39,$licB)['p0'],2,'part B unaffected');
eq(mm_academy_device_quota(7,39,$wpdb->license)['p0'],3,'legacy license unaffected by part A expansion');
mm_academy_activation_order_paid(557);eq(mm_academy_device_quota(7,39,$licA)['p0'],3,'scoped payment callback idempotent');
echo "ALL DEVICE POLICY TESTS PASSED\n";
