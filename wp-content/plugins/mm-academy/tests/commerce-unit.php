<?php
/** Isolated regression tests: php tests/commerce-unit.php. No WordPress/database required. */
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ );
class WP_Error {
	public function __construct( private string $code, private string $message ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
class TestProduct {
	public function is_type( $type ): bool { return $type === 'simple'; }
	public function get_status(): string { return 'publish'; }
	public function get_name(): string { return 'آموزش آزمون'; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function wc_get_product( $id ) { return $id === 42 ? new TestProduct() : false; }
function get_post_field( $field, $id ) { return ''; }
function mm_academy_owned_sections( $user, $course ) { return $GLOBALS['owned'][ $user ] ?? array(); }
function wp_json_encode( $value ) { return json_encode( $value, JSON_UNESCAPED_UNICODE ); }
function wp_salt( $kind ) { return 'isolated-test-key'; }
require dirname( __DIR__ ) . '/includes/catalog.php';

$tests = 0;
function check( $condition, $message ): void { global $tests; ++$tests; if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $message ); } }
function expect_error( $value, $code ): void { check( is_wp_error( $value ) && $value->get_error_code() === $code, $code ); }
$GLOBALS['meta'] = array( 42 => array(
	'_mm_academy_enabled'=>'yes', '_mm_academy_full_irr'=>'7000000', '_mm_academy_full_usd'=>'39.95', '_mm_spot_course_id'=>'aaaaaaaaaaaaaaaaaaaaaaaa',
	'_mm_academy_sections'=>array(
		array('id'=>'s_one','title'=>'یک','enabled'=>true,'price_irr'=>'3000000','price_usd'=>'12.10','spot_indices'=>'0'),
		array('id'=>'s_two','title'=>'دو','enabled'=>true,'price_irr'=>'4500000','price_usd'=>'25.25','spot_indices'=>'1-4'),
		array('id'=>'s_three','title'=>'سه','enabled'=>true,'price_irr'=>'2000000','price_usd'=>'18.80','spot_indices'=>'8,10-11'),
		array('id'=>'s_archive','title'=>'بایگانی','enabled'=>false,'price_irr'=>'1000','price_usd'=>'1.00','spot_indices'=>'12'),
	),
) );
$GLOBALS['owned'] = array( 7=>array('s_one'), 9=>array('s_one','s_two','s_three') );

check( mm_academy_minor_units('12.10','USD')===1210, 'USD exact minor units' );
check( mm_academy_minor_units('0.1','USD')===10, 'One decimal normalized' );
check( mm_academy_minor_units('۱۲٫۵۰','USD')===1250, 'Persian decimal accepted' );
check( mm_academy_minor_units('۳۰۰۰۰۰۰','IRR')===3000000, 'Persian Rial integer' );
foreach ( array('', '-1', '1e3', '1.111', '12,000', '<script>', 'NaN') as $invalid ) { check( mm_academy_minor_units($invalid,'USD')===null, 'Reject invalid USD '.$invalid ); }
check( mm_academy_minor_units('12.50','IRR')===null, 'Rial fractional rejected' );
check( mm_academy_minor_units('0','IRR')===0, 'Zero is free, not missing' );
check( mm_academy_minor_units('1','BTC')===null, 'Unsupported currency rejected' );
check( mm_academy_decimal(1210,'USD')==='12.10', 'Decimal roundtrip' );
check( mm_academy_valid_indices('0'), 'Content index zero is valid' );
check( mm_academy_valid_indices('0-3,7,9-11'), 'Disjoint closed ranges' );
foreach ( array('0-','-1','3-1','1,','<img>','100001','0-5000','0-2999,5000-7999') as $invalid ) { check( !mm_academy_valid_indices($invalid), 'Reject unsafe/open range '.$invalid ); }
check(mm_academy_valid_indices('0-4999'),'5000-content maximum is accepted');
$quote = mm_academy_quote(42,array('s_one','s_three'),'selected','USD');
check( $quote['total']==='30.90', 'Independent dollars exact sum' );
check( count($quote['sections'])===2, 'Only selected sections' );
check( $quote['sections'][0]['spot_indices']==='0', 'Snapshot keeps first index' );
check( $quote['includes_future_sections']===false, 'No implicit future rights' );
check( mm_academy_quote(42,array('s_three','s_one','s_one'),'selected','USD')['total']==='30.90', 'Duplicate IDs cannot double charge' );
check( mm_academy_quote(42,array('s_one','s_three'),'selected','IRR')['total']==='5000000', 'Rial independent from USD' );
check( mm_academy_quote(42,array(),'full','USD')['total']==='39.95', 'Explicit full price' );
check( mm_academy_quote(42,array(),'full','IRR',7)['total']==='6500000', 'Upgrade capped at remaining total' );
check( mm_academy_quote(42,array(),'full','USD',7)['total']==='39.95', 'Upgrade capped at full total' );
expect_error(mm_academy_quote(42,array('s_one'),'selected','USD',7),'mm_section_owned');
expect_error(mm_academy_quote(42,array(),'full','USD',9),'mm_already_owned');
expect_error(mm_academy_quote(42,array('s_archive'),'selected','USD'),'mm_section_unknown');
expect_error(mm_academy_quote(42,array('forged'),'selected','USD'),'mm_section_unknown');
expect_error(mm_academy_quote(42,array(array('x')),'selected','USD'),'mm_selection_invalid');
expect_error(mm_academy_quote(42,array(str_repeat('a',65)),'selected','USD'),'mm_selection_invalid');
expect_error(mm_academy_quote(42,array(),'selected','USD'),'mm_selection_empty');
expect_error(mm_academy_quote(43,array('s_one'),'selected','USD'),'mm_course_unavailable');
expect_error(mm_academy_quote(42,array('s_one'),'free','USD'),'mm_selection_invalid');
expect_error(mm_academy_quote(42,array('s_one'),'selected','EUR'),'mm_selection_invalid');
$before = $quote;
$GLOBALS['meta'][42]['_mm_academy_sections'][0]['price_usd']='99.99';
check( $before['total']==='30.90', 'Saved snapshot independent from future catalogue edits' );
check( mm_academy_quote_fingerprint($before)!==mm_academy_quote_fingerprint(mm_academy_quote(42,array('s_one','s_three'),'selected','USD')), 'Repricing invalidates fingerprint' );
$GLOBALS['meta'][42]['_mm_academy_sections'][1]['price_usd']='';
expect_error(mm_academy_quote(42,array('s_two'),'selected','USD'),'mm_section_unpriced');
check( mm_academy_quote(42,array(),'full','USD')['total']==='39.95', 'Full product can sell with explicit full price and unavailable individual pricing' );
expect_error(mm_academy_quote(42,array(),'full','USD',7),'mm_upgrade_unpriced');
$GLOBALS['meta'][42]['_mm_academy_full_usd']='';
expect_error(mm_academy_quote(42,array(),'full','USD'),'mm_full_unpriced');
echo 'PASS: '.$tests." catalogue/money/ownership assertions\n";
