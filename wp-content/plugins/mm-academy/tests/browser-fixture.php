<?php
/** WP-CLI eval-file helper; localhost only. First argument is create or delete. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array('127.0.0.1','localhost'),true ) ) { exit; }
$fixture_id=(int)get_option('_mm_course_ui_fixture');
if (($args[0]??'create')==='delete') {
	if($fixture_id && get_post_meta($fixture_id,'_mm_test_fixture',true)==='course-ui'){$product=wc_get_product($fixture_id);if($product){$product->delete(true);}}
	delete_option('_mm_course_ui_fixture');echo "Fixture removed\n";return;
}
if($fixture_id && get_post_status($fixture_id)){echo wp_json_encode(array('id'=>$fixture_id,'url'=>get_permalink($fixture_id)));return;}
$product=new WC_Product_Simple();$product->set_name('آزمون خصوصی رابط انتخاب سرفصل');$product->set_slug('mm-test-course-ui');$product->set_status('publish');$product->set_catalog_visibility('hidden');$product->set_virtual(true);$product->set_tax_status('none');$product->set_regular_price('7000000');
$product->set_short_description('داده آزمون خودکار؛ در کاتالوگ نمایش داده نمی‌شود و پس از آزمون حذف می‌شود.');
$product->update_meta_data('_mm_test_fixture','course-ui');$product->update_meta_data('_mm_academy_enabled','yes');$product->update_meta_data('_mm_academy_full_irr','7000000');$product->update_meta_data('_mm_academy_full_usd','39.95');$product->update_meta_data('_mm_spot_course_id','aaaaaaaaaaaaaaaaaaaaaaaa');
$product->update_meta_data('_mm_academy_sections',array(
	array('id'=>'test_one','title'=>'سرفصل اول','description'=>'معرفی و پرسش‌های آغازین','enabled'=>true,'minutes'=>35,'price_irr'=>'3000000','price_usd'=>'12.10','spot_indices'=>'0'),
	array('id'=>'test_two','title'=>'سرفصل دوم','description'=>'تمرین و یادگیری عمیق‌تر','enabled'=>true,'minutes'=>45,'price_irr'=>'4500000','price_usd'=>'25.25','spot_indices'=>'1-4'),
	array('id'=>'test_three','title'=>'سرفصل سوم','description'=>'مرور و جمع‌بندی موضوع','enabled'=>true,'minutes'=>25,'price_irr'=>'2000000','price_usd'=>'18.80','spot_indices'=>'8,10-11')
));
$id=$product->save();update_option('_mm_course_ui_fixture',$id,false);echo wp_json_encode(array('id'=>$id,'url'=>get_permalink($id)));
