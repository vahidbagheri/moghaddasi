<?php
defined('ABSPATH') || exit;
while(have_posts()):the_post();
global $product;
$product=function_exists('wc_get_product')?wc_get_product(get_the_ID()):false;
if(!$product){continue;}
if(post_password_required()){echo get_the_password_form();continue;}
$mm_product_id=$product->get_id();
$mm_is_demo=get_post_meta($mm_product_id,'_mm_demo_course',true)==='yes';
$mm_sections=function_exists('mm_academy_sections')?array_values(array_filter(mm_academy_sections($mm_product_id),static function($section){return !empty($section['enabled'])&&empty($section['archived']);})):array();
?>
<nav class="mm-breadcrumb" aria-label="مسیر صفحه"><a href="<?php echo esc_url(home_url('/')); ?>">خانه</a><span>/</span><a href="<?php echo esc_url(mm_theme_url('courses')); ?>">دوره‌ها</a><span>/</span><?php echo esc_html($product->get_name()); ?></nav>
<?php do_action('woocommerce_before_single_product'); ?>
<article id="product-<?php echo esc_attr($mm_product_id); ?>" class="mm-single-course">
<header class="mm-single-course__heading"><div><p class="mm-eyebrow"><?php echo $mm_is_demo?'نمونهٔ ساختار آموزش':'آموزش با محمود مقدسی'; ?></p><h1><?php echo esc_html($product->get_name()); ?></h1><div class="mm-course-intro"><?php echo wp_kses_post(wpautop($product->get_short_description())); ?></div><div class="mm-credentials"><span><?php echo esc_html(mm_theme_number(count($mm_sections)).' سرفصل'); ?></span><span>انتخاب سرفصل‌های دلخواه</span><span><?php echo $mm_is_demo?'نسخهٔ متنی نمونه':'مشاهده در اسپات‌پلیر'; ?></span></div><a class="mm-text-link" href="#course-sections">انتخاب سرفصل‌ها <span aria-hidden="true">↓</span></a></div><div class="mm-single-course__art"><?php if(has_post_thumbnail($mm_product_id)){echo get_the_post_thumbnail($mm_product_id,'large',array('alt'=>$product->get_name(),'loading'=>'eager'));}else{ ?><span class="mm-course-art__shape" aria-hidden="true"></span><strong>مجالی برای<br>فهمیدن.</strong><?php } ?></div></header>
<section id="course-sections" aria-label="انتخاب سرفصل‌های دوره"><?php if(function_exists('mm_academy_render_selector')){mm_academy_render_selector($mm_product_id);}else{ ?><p class="mm-empty-state">ثبت‌نام این دوره به‌زودی آغاز می‌شود.</p><?php } ?></section>
<?php if($product->get_description()): ?><section class="mm-course-details" aria-labelledby="mm-course-about-title"><h2 id="mm-course-about-title">درباره این دوره</h2><?php echo wp_kses_post(wpautop($product->get_description())); ?></section><?php endif; ?>
<p class="mm-purchase-caption">دسترسی به محتوای خریداری‌شده از بخش «دوره‌های من» در حساب کاربری در دسترس خواهد بود.</p></article>
<?php do_action('woocommerce_after_single_product');endwhile; ?>
