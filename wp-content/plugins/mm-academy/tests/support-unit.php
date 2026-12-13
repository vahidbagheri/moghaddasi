<?php
// CLI-only, isolated from WordPress and live services.
if ( PHP_SAPI !== 'cli' || defined('ABSPATH') ) { exit; }
define('ABSPATH', __DIR__.'/'); define('ARRAY_A','ARRAY_A');
function add_action(...$a) {} function add_filter(...$a) {}
function get_option($key) { return ['mm_academy_support_schema'=>'1','mm_academy_access_schema'=>'4','admin_email'=>'admin@example.test'][$key]??null; }
function mm_academy_owned_sections($u,$c,$s) { return $u===7 && $c===10 && in_array($s,['a','b'],true); }
function current_time(...$a) { return '2026-12-13 08:00:00'; }
function wp_html_excerpt($s,$n,$more) {return substr($s,0,$n);}
function sanitize_textarea_field($s) {return trim(strip_tags($s));}
function mm_academy_event(...$a) {$GLOBALS['events'][]=$a;}
function sanitize_email($s){return $s;} function wp_mail(...$a){$GLOBALS['mail'][]=$a;}
function admin_url($s){return '/admin/'.$s;} function wc_get_account_endpoint_url($s){return '/account/'.$s;}
function get_userdata($id){return (object)['user_email'=>'user@example.test'];} function is_email($s){return true;}
function current_user_can($s){return $GLOBALS['admin'];} function get_current_user_id(){return 99;}
class WP_Error {public $code; function __construct($c,$m){$this->code=$c;}}
class FakeDB {public $prefix='wp_',$insert_id=0,$rows=[],$license=['id'=>1,'state'=>'active','remote_id'=>'remote','license_key'=>'key'];
 function prepare($sql,...$a){return [$sql,$a];}
 function query($p){[$u,$c,$s,$key,$reason,$created,$updated]=$p[1];foreach($this->rows as $id=>$r){if($r['open_key']===$key){$this->insert_id=$id;return 0;}} $id=count($this->rows)+1;$this->insert_id=$id;$this->rows[$id]=['id'=>$id,'user_id'=>$u,'course_id'=>$c,'license_scope'=>$s,'open_key'=>$key,'reason'=>$reason,'state'=>'new','reply'=>''];return 1;}
 function get_row($p,$fmt){return strpos($p[0],'mm_licenses')!==false?$this->license:($this->rows[$p[1][0]]??null);}
 function update($table,$values,$where){$id=$where['id'];if($this->rows[$id]['state']!==$where['state'])return 0;$this->rows[$id]=array_merge($this->rows[$id],$values);return 1;}
}
$wpdb=new FakeDB; $admin=false;$events=[];$mail=[];
require __DIR__.'/../includes/spot-support.php';
$n=0; function check($b,$s){global $n;if(!$b){fwrite(STDERR,"FAIL $s\n");exit(1);} echo 'PASS '.(++$n)." $s\n";}
check(mm_academy_support_submit(8,10,'a','') instanceof WP_Error,'ownership');
$id=mm_academy_support_submit(7,10,'a','help'); check($id===1,'create');
check(mm_academy_support_submit(7,10,'a','again')===$id && count($mail)===1,'deduplicate and one notification');
check(mm_academy_support_submit(7,10,'b','')===2,'separate scope');
check(mm_academy_support_transition($id,'review','') instanceof WP_Error,'admin permission');
$admin=true;check(mm_academy_support_transition($id,'resolve','ok') instanceof WP_Error,'cannot skip review');
check(mm_academy_support_transition($id,'review','')===true,'review');
$wpdb->license['state']='error';check(mm_academy_support_transition($id,'resolve','ok') instanceof WP_Error,'inactive license');
$wpdb->license['state']='active';check(mm_academy_support_transition($id,'resolve','') instanceof WP_Error,'reply required');
check(mm_academy_support_transition($id,'resolve','ok')===true,'resolve');
check(mm_academy_support_transition($id,'review','') instanceof WP_Error,'terminal state');
check(mm_academy_support_submit(7,10,'a','new')===3,'new request after terminal');
check(mm_academy_support_transition(3,'review','')===true && mm_academy_support_transition(3,'close','reason')===true,'close with reason');
check(count($events)===7 && count($mail)===5,'audit events and notifications');
