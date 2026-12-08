<?php
/**
 * Real WooCommerce integration regressions, isolated local database only.
 * php commerce-integration.php /absolute/local/wordpress [hpos|legacy]
 * Creates then removes its own products, coupons, orders and customer.
 */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || ! is_file( rtrim( $argv[1], '/' ) . '/wp-load.php' ) ) { exit( "CLI test: provide a local WordPress root.\n" ); }
define( 'REST_REQUEST', true );
define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST'] = '127.0.0.1:8088';
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/cart';
$_SERVER['REQUEST_METHOD'] = 'GET';
if ( isset( $argv[2] ) ) {
	$hpos = 'hpos' === $argv[2] ? 'yes' : 'no';
	$GLOBALS['wp_filter']['pre_option_woocommerce_custom_orders_table_enabled'][10][] = array( 'function' => static fn() => $hpos, 'accepted_args' => 3 );
}
require rtrim( $argv[1], '/' ) . '/wp-load.php';
if ( ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1','localhost' ), true ) || ! function_exists( 'mm_academy_quote' ) ) { exit( "Only an isolated localhost with the plugin active is allowed.\n" ); }

$checks=0; $products=array(); $coupons=array(); $orders=array(); $customers=array(); $customer_id=0;
function mm_test_check( $value, string $label ): void { global $checks; ++$checks; if ( ! $value ) { throw new RuntimeException( $label ); } }
function mm_test_api( string $method, string $route, array $body=array() ) {
	$request = new WP_REST_Request( $method, '/wc/store/v1' . $route );
	$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request );
}

try {
	// These filters are confined to this PHP process. No production keys or payments.
	add_filter( 'mm_academy_purchase_ready', '__return_true', PHP_INT_MAX );
	add_filter( 'pre_option_mm_academy_settings', static fn() => array( 'gateways_irr'=>array('bacs'), 'gateways_usd'=>array('bacs') ) );
	remove_all_actions( 'mm_academy_paid_order' );
	add_filter( 'pre_wp_mail', '__return_true' );
	$customer_id = wp_insert_user( array( 'user_login'=>'mm-commerce-' . wp_generate_password( 8, false ), 'user_pass'=>wp_generate_password( 32 ), 'user_email'=>'mm-commerce-' . wp_generate_password( 8, false ) . '@example.invalid', 'role'=>'customer' ) );
	if ( is_wp_error( $customer_id ) ) { throw new RuntimeException( 'Test customer creation failed.' ); }
	$customers[]=$customer_id;
	wp_set_current_user( $customer_id );
	WC()->session = new WC_Session_Handler(); WC()->session->init();
	WC()->customer = new WC_Customer( $customer_id, true );
	WC()->cart = new WC_Cart(); WC()->cart->empty_cart();
	WC()->session->set( 'mm_academy_currency', 'IRR' );
	$product = new WC_Product_Simple();
	$product->set_name( 'MM-TEST-Commerce-' . time() ); $product->set_status( 'publish' ); $product->set_regular_price( '7000000' ); $product->set_virtual( true ); $product->set_tax_status( 'none' );
	$product->update_meta_data( '_mm_academy_enabled', 'yes' );
	$product->update_meta_data( '_mm_spot_course_id', 'aaaaaaaaaaaaaaaaaaaaaaaa' );
	$product->update_meta_data( '_mm_academy_full_irr', '7000000' ); $product->update_meta_data( '_mm_academy_full_usd', '39.95' );
	$product->update_meta_data( '_mm_academy_sections', array(
		array('id'=>'test_one','title'=>'بخش یک','enabled'=>true,'price_irr'=>'3000000','price_usd'=>'12.10','spot_indices'=>'0'),
		array('id'=>'test_two','title'=>'بخش دو','enabled'=>true,'price_irr'=>'4500000','price_usd'=>'25.25','spot_indices'=>'1-4'),
		array('id'=>'test_three','title'=>'بخش سه','enabled'=>true,'price_irr'=>'2000000','price_usd'=>'18.80','spot_indices'=>'8,10-11'),
	) );
	$id = $product->save(); $products[]=$id;
	mm_test_check( wc_get_product( $id )->is_purchasable(), 'Course purchasability' );
	$quote = mm_academy_quote( $id, array('test_one','test_three'), 'selected', 'IRR', $customer_id );
	mm_test_check( mm_academy_purchase_ready( $quote ) === true, 'Content index zero is fulfillable' );
	$quote['total']='1'; // A forged amount must never reach Woo totals.
	$key = WC()->cart->add_to_cart( $id, 1, 0, array(), array('_mm_purchase'=>$quote) );
	WC()->cart->calculate_totals();
	mm_test_check( (bool) $key, 'Direct integration add to cart' );
	mm_test_check( (float) WC()->cart->get_total('edit')===5000000.0, 'Forged total rejected and exact Rial total' );
	mm_test_check( count(WC()->cart->get_cart())===1, 'One course is one cart line' );
	mm_test_check( WC()->cart->get_cart()[$key]['quantity']===1, 'Course quantity fixed to one' );
	mm_test_check( !WC()->cart->needs_shipping(), 'Virtual course needs no shipping' );
	WC()->session->set('mm_academy_currency','USD'); WC()->cart->calculate_totals();
	mm_test_check( get_woocommerce_currency()==='USD', 'Actual checkout currency USD' );
	mm_test_check( (float) WC()->cart->get_total('edit')===30.9, 'Same selection recomputed from independent USD prices' );
	mm_test_check( mm_academy_cart_errors()===array(), 'Valid USD cart has no errors' );
	$another = mm_academy_quote($id,array('test_two'),'selected','USD',$customer_id);
	$duplicate = WC()->cart->add_to_cart($id,1,0,array(),array('_mm_purchase'=>$another));
	mm_test_check( !$duplicate, 'Different overlapping selection cannot create a second course line' ); wc_clear_notices();
	$fixed = new WC_Coupon(); $fixed->set_code('mm-fixed-'.wp_generate_password(8,false)); $fixed->set_discount_type('fixed_cart'); $fixed->set_amount('999'); $fixed->update_meta_data('_mm_coupon_usd','5.50'); $fixed->update_meta_data('_mm_coupon_irr','1000000'); $coupons[]=$fixed->save();
	mm_test_check( WC()->cart->apply_coupon($fixed->get_code()), 'Explicit USD coupon accepted' ); WC()->cart->calculate_totals();
	mm_test_check( (float) WC()->cart->get_total('edit')===25.4, 'Coupon uses 5.50 USD rather than numeric base amount' );
	WC()->cart->remove_coupons(); WC()->cart->calculate_totals();
	$ambiguous = new WC_Coupon(); $ambiguous->set_code('mm-ambiguous-'.wp_generate_password(8,false)); $ambiguous->set_discount_type('fixed_cart'); $ambiguous->set_amount('5'); $coupons[]=$ambiguous->save();
	mm_test_check( !WC()->cart->apply_coupon($ambiguous->get_code()), 'Unconfigured fixed coupon rejected' ); wc_clear_notices();
	$percent = new WC_Coupon(); $percent->set_code('mm-percent-'.wp_generate_password(8,false)); $percent->set_discount_type('percent'); $percent->set_amount('10'); $coupons[]=$percent->save();
	mm_test_check( WC()->cart->apply_coupon($percent->get_code()), 'Percent coupon accepted' ); WC()->cart->calculate_totals();
	mm_test_check( (float) WC()->cart->get_total('edit')===27.81, 'Percentage coupon exact USD rounding' );
	WC()->cart->remove_coupons(); WC()->cart->calculate_totals();
	$classic_id=WC()->checkout()->create_order(array('billing_email'=>'classic-checkout@example.invalid','billing_first_name'=>'Classic','billing_last_name'=>'Test','payment_method'=>'bacs'));
	if(is_wp_error($classic_id)){throw new RuntimeException('Classic order construction: '.$classic_id->get_error_message());}
	$order=wc_get_order($classic_id);$orders[]=$order->get_id();
	mm_test_check($order->get_currency()==='USD','Classic checkout sets independent USD currency');
	$classic_errors=new WP_Error();mm_academy_validate_course_order($order,$classic_errors);
	mm_test_check(!$classic_errors->has_errors(),'Classic checkout validates account and snapshot before payment');
	$item = array_values($order->get_items())[0]; $snapshot = $item->get_meta('_mm_purchase',true);
	mm_test_check( count($snapshot['sections'])===2 && $snapshot['currency']==='USD', 'Checkout snapshot includes selection and currency' );
	mm_test_check( $snapshot['sections'][0]['spot_indices']==='0', 'Order retains exact delivery mapping' );
	mm_test_check( (float)$order->get_total()===30.9, 'Order total matches selection' );
	mm_test_check( $item->get_meta('سرفصل‌های انتخابی')==='بخش یک، بخش سه', 'Readable selected-section order metadata' );
	$rows = mm_academy_sections($id); $rows[0]['price_usd']='99.99'; update_post_meta($id,'_mm_academy_sections',$rows);
	$reloaded = wc_get_order($order->get_id()); $saved = array_values($reloaded->get_items())[0]->get_meta('_mm_purchase',true);
	mm_test_check( $saved['total']==='30.90' && (float)$reloaded->get_total()===30.9, 'Price edits never rewrite historical orders' );
	$rows[0]['price_usd']='12.10'; update_post_meta($id,'_mm_academy_sections',$rows);
	WC()->cart->empty_cart();
	$response = mm_test_api('POST','/cart/add-item',array('id'=>$id,'quantity'=>1,'mm_academy'=>array('mode'=>'selected','sections'=>array('forged'),'total'=>'0.01')));
	mm_test_check( $response->get_status()===400, 'Store API rejects unknown sections' );
	$response = mm_test_api('POST','/cart/add-item',array('id'=>$id,'quantity'=>1,'mm_academy'=>array('mode'=>'selected','sections'=>array('test_one','test_three'),'total'=>'0.01')));
	if (!in_array($response->get_status(),array(200,201),true)) { throw new RuntimeException('Store API add failed: HTTP '.$response->get_status().' '.($response->get_data()['message']??'')); }
	mm_test_check( count(WC()->cart->get_cart())===1, 'Store API adds a single course item' );
	$data=json_decode(wp_json_encode($response->get_data()),true);
	mm_test_check( ($data['totals']['currency_code']??'')==='USD', 'Store API totals are truly USD' );
	mm_test_check( (string)($data['totals']['total_price']??'')==='3090', 'Store API minor-unit amount is exact' );
	mm_test_check( (string)($data['items'][0]['prices']['regular_price']??'')==='3090', 'Blocks never display a base-currency amount as a USD comparison price' );
	mm_test_check( !empty($data['items'][0]['item_data']), 'Blocks receive selected section display metadata' );
	$gateways=WC()->payment_gateways()->payment_gateways(); $gateways['bacs']->enabled='yes';
	$response=mm_test_api('POST','/checkout',array(
		'billing_address'=>array('first_name'=>'Integration','last_name'=>'Test','email'=>'commerce-checkout@example.invalid','phone'=>'09120000000','country'=>'IR','state'=>'THR','city'=>'Tehran','address_1'=>'Local test','postcode'=>'1234567890'),
		'shipping_address'=>array('first_name'=>'Integration','last_name'=>'Test','country'=>'IR','state'=>'THR','city'=>'Tehran','address_1'=>'Local test','postcode'=>'1234567890'),
		'payment_method'=>'bacs','payment_data'=>array(), 'customer_note'=>'Isolated local integration test',
	));
	$data=json_decode(wp_json_encode($response->get_data()),true);
	if(!empty($data['order_id'])){$orders[]=(int)$data['order_id'];}
	if($response->get_status()!==200){throw new RuntimeException('Checkout Blocks route failed: '.wp_json_encode($data));}
	$block_order=wc_get_order((int)$data['order_id']);
	mm_test_check($block_order->get_currency()==='USD','Checkout Blocks persists USD order');
	mm_test_check($block_order->get_status()==='on-hold','Bank-transfer checkout stays unfulfilled until payment confirmation');
	$block_snapshot=array_values($block_order->get_items())[0]->get_meta('_mm_purchase',true);
	mm_test_check(count($block_snapshot['sections'])===2,'Checkout Blocks persists exact section snapshot');
	mm_test_check((float)$block_order->get_total()===30.9,'Checkout Blocks charge matches independent prices');
	// A first-time buyer must be able to create an account during Blocks checkout.
	WC()->cart->empty_cart();wp_set_current_user(0);
	WC()->session=new WC_Session_Handler();WC()->session->init();WC()->session->set('mm_academy_currency','USD');
	WC()->customer=new WC_Customer(0,true);WC()->cart=new WC_Cart();WC()->cart->empty_cart();
	$guest_quote=mm_academy_quote($id,array('test_one'),'selected','USD',0);
	WC()->cart->add_to_cart($id,1,0,array(),array('_mm_purchase'=>$guest_quote));WC()->cart->calculate_totals();
	$guest_email='mm-new-buyer-'.wp_generate_password(8,false).'@example.invalid';
	$response=mm_test_api('POST','/checkout',array(
		'create_account'=>true,'customer_password'=>wp_generate_password(24),
		'billing_address'=>array('first_name'=>'New','last_name'=>'Buyer','email'=>$guest_email,'phone'=>'09120000000','country'=>'IR','state'=>'THR','city'=>'Tehran','address_1'=>'Local test','postcode'=>'1234567890'),
		'payment_method'=>'bacs','payment_data'=>array(),
	));
	$guest_data=json_decode(wp_json_encode($response->get_data()),true);
	if(!empty($guest_data['order_id'])){$orders[]=(int)$guest_data['order_id'];}
	$new_user=get_user_by('email',$guest_email);if($new_user){$customers[]=$new_user->ID;}
	if($response->get_status()!==200){throw new RuntimeException('Guest account checkout failed: '.wp_json_encode($guest_data));}
	$guest_order=wc_get_order((int)$guest_data['order_id']);
	mm_test_check($guest_order->get_customer_id()>0,'New buyer receives a persistent customer account');
	mm_test_check((float)$guest_order->get_total()===12.1,'New buyer is charged the chosen section only (actual '.$guest_order->get_total().' '.$guest_order->get_currency().', session '.mm_academy_currency().')');
	mm_test_check($guest_order->get_status()==='on-hold','Guest bank transfer is not auto-fulfilled');
	$storage=\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()?'HPOS':'legacy';
	echo 'PASS: '.$checks.' real WooCommerce assertions ('.$storage.")\n";
} catch (Throwable $error) {
	fwrite(STDERR,'FAIL: '.$error->getMessage().' at '.$error->getFile().':'.$error->getLine()."\n".$error->getTraceAsString()."\n");
	$failed=true;
} finally {
	if(WC()->cart){WC()->cart->empty_cart();}
	foreach(array_unique($orders) as $id){$order=wc_get_order($id);if($order){$order->delete(true);}}
	foreach($coupons as $id){$coupon=new WC_Coupon($id);$coupon->delete(true);}
	foreach($products as $id){$product=wc_get_product($id);if($product){$product->delete(true);}}
	require_once ABSPATH.'wp-admin/includes/user.php';foreach(array_unique($customers) as $customer){wp_delete_user($customer);}
}
exit(empty($failed)?0:1);
