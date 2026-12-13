<?php
/** Native Woo product editor: courses contain section records, never child products. */
defined( 'ABSPATH' ) || exit;

add_filter( 'woocommerce_product_data_tabs', static function ( $tabs ) {
	$tabs['mm_academy'] = array( 'label' => 'آموزش و سرفصل‌ها', 'target' => 'mm-academy-product-data', 'class' => array( 'show_if_simple' ), 'priority' => 8 );
	return $tabs;
} );

function mm_academy_admin_row( array $row, $index ): void {
	$prefix = 'mm_sections[' . $index . ']';
	?>
	<section class="mm-admin-section<?php echo ! empty( $row['archived'] ) ? ' is-archived' : ''; ?>">
		<div class="mm-admin-section-bar"><strong class="mm-admin-row-title"><?php echo esc_html( $row['title'] ?: 'سرفصل جدید' ); ?></strong><span><button type="button" class="button mm-row-up" aria-label="انتقال سرفصل به بالا">↑</button> <button type="button" class="button mm-row-down" aria-label="انتقال سرفصل به پایین">↓</button> <button type="button" class="button mm-row-archive"><?php echo ! empty( $row['archived'] ) ? 'بازگردانی' : 'بایگانی'; ?></button></span></div>
		<input type="hidden" name="<?php echo esc_attr( $prefix ); ?>[id]" value="<?php echo esc_attr( $row['id'] ); ?>">
		<input type="hidden" class="mm-archive-input" name="<?php echo esc_attr( $prefix ); ?>[archived]" value="<?php echo empty( $row['archived'] ) ? '0' : '1'; ?>">
		<div class="mm-admin-section-fields">
			<label class="mm-span-2">عنوان سرفصل<input class="mm-row-name" type="text" name="<?php echo esc_attr( $prefix ); ?>[title]" value="<?php echo esc_attr( $row['title'] ); ?>" maxlength="180"></label>
			<label>قیمت ریالی<input type="text" inputmode="numeric" dir="ltr" name="<?php echo esc_attr( $prefix ); ?>[price_irr]" value="<?php echo esc_attr( $row['price_irr'] ); ?>" placeholder="مثلاً 3000000"></label>
			<label>قیمت دلاری مستقل<input type="text" inputmode="decimal" dir="ltr" name="<?php echo esc_attr( $prefix ); ?>[price_usd]" value="<?php echo esc_attr( $row['price_usd'] ); ?>" placeholder="مثلاً 12.50"></label>
			<label>مدت آموزش (دقیقه)<input type="number" min="0" max="100000" name="<?php echo esc_attr( $prefix ); ?>[minutes]" value="<?php echo esc_attr( $row['minutes'] ); ?>"></label>
			<label>سطح<select name="<?php echo esc_attr( $prefix ); ?>[level]"><?php foreach ( array( 'all'=>'همه سطوح','beginner'=>'مقدماتی','intermediate'=>'میانی','advanced'=>'پیشرفته' ) as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $row['level'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
			<label class="mm-span-2">توضیح آموزشی<textarea rows="2" name="<?php echo esc_attr( $prefix ); ?>[description]"><?php echo esc_textarea( $row['description'] ); ?></textarea></label>
			<label class="mm-span-2">کلیدواژه‌های راهنمای دوره<input type="text" name="<?php echo esc_attr( $prefix ); ?>[keywords]" value="<?php echo esc_attr( $row['keywords'] ); ?>" placeholder="با ویرگول جدا کنید"></label>
			<label class="mm-span-2 mm-bundle-only">شناسه مستقل دوره در اسپات‌پلیر<input type="text" dir="ltr" maxlength="24" name="<?php echo esc_attr( $prefix ); ?>[spot_course_id]" value="<?php echo esc_attr( $row['spot_course_id'] ); ?>" placeholder="24-character course ID"><small>برای هر پارت، شناسه یک دوره جداگانه را وارد کنید.</small></label>
			<label class="mm-span-2 mm-bundle-only">محدوده محتوای همین دوره (اختیاری)<input type="text" dir="ltr" name="<?php echo esc_attr( $prefix ); ?>[bundle_indices]" value="<?php echo esc_attr( $row['bundle_indices'] ); ?>" placeholder="0-12"><small>خالی یعنی تمام دوره، از جمله محتوای آینده همین دوره؛ یا بازه بسته وارد کنید.</small></label>
			<label class="mm-span-2 mm-single-only">شماره محتواها در اسپات‌پلیر<input type="text" dir="ltr" name="<?php echo esc_attr( $prefix ); ?>[spot_indices]" value="<?php echo esc_attr( $row['single_indices'] ?? $row['spot_indices'] ); ?>" placeholder="0-3,7,9-11"><small>شماره دقیق محتوا، با بازه بسته؛ ترتیب فایل‌های اسپات‌پلیر را بدون بازبینی دسترسی‌ها تغییر ندهید.</small></label>
			<label class="mm-inline-check"><input type="checkbox" name="<?php echo esc_attr( $prefix ); ?>[enabled]" value="1" <?php checked( ! empty( $row['enabled'] ) ); ?>> نمایش سرفصل و اجازه ثبت‌نام</label>
		</div>
	</section>
	<?php
}

function mm_academy_admin_default_row(): array {
	return array( 'id'=>'','title'=>'','description'=>'','minutes'=>0,'price_irr'=>'','price_usd'=>'','spot_indices'=>'','spot_course_id'=>'','bundle_indices'=>'','enabled'=>true,'keywords'=>'','level'=>'all','archived'=>false );
}

add_action( 'woocommerce_product_data_panels', static function () {
	global $post;
	$id = $post ? (int) $post->ID : 0;
	$rows = mm_academy_sections( $id );
	?>
	<div id="mm-academy-product-data" class="panel woocommerce_options_panel hidden <?php echo mm_academy_is_bundle( $id ) ? 'mm-mode-bundle' : 'mm-mode-single'; ?>" dir="rtl">
		<?php wp_nonce_field( 'mm_academy_product', 'mm_academy_product_nonce', false ); ?>
		<div class="mm-admin-intro"><h3>یک آموزش، یک محصول</h3><p>همه سرفصل‌ها در همین محصول نگهداری می‌شوند. برای هر بخش محصول یا تنوع جدا ساخته نمی‌شود.</p></div>
		<?php woocommerce_wp_checkbox( array( 'id'=>'_mm_academy_enabled','label'=>'فعال‌سازی فروش آموزش','description'=>'این محصول یک آموزش مجازی یا مجموعه چند دوره مستقل است.','cbvalue'=>'yes' ) ); ?>
		<?php woocommerce_wp_select( array( 'id'=>'_mm_academy_delivery_mode', 'label'=>'مدل فروش آموزش', 'value'=>mm_academy_is_bundle( $id ) ? 'bundle' : 'single', 'options'=>array( 'single'=>'یک دوره اسپات‌پلیر / فروش سرفصل‌ها', 'bundle'=>'مجموعه چند دوره مستقل / خرید تکی و کامل' ), 'description'=>'هر پارت قیمت مستقل دارد و مجموعه نیز قیمت کامل جداگانه دارد.', 'desc_tip'=>true ) ); ?>
		<div class="mm-admin-help mm-bundle-only"><strong>مدل مجموعه:</strong> مدل فروش و اطلاعات اولیه را می‌توانید قبل از تکمیل دوره‌ها ذخیره کنید. برای باز شدن ثبت‌نام، دست‌کم دو دوره مستقل فعال با شناسه معتبر و حداقل یک قیمت لازم است. هر پارت خریداری‌شده یک کلید مستقل دارد. پس از ثبت اولین سفارش، تغییر ترکیب یا مدل فروش مجاز نیست؛ برای ترکیب جدید محصول جدید بسازید.</div>
		<?php if ( mm_academy_is_bundle( $id ) ) :
			$setup_errors = mm_academy_bundle_setup_errors( $rows, array( '_mm_academy_full_irr'=>get_post_meta( $id, '_mm_academy_full_irr', true ), '_mm_academy_full_usd'=>get_post_meta( $id, '_mm_academy_full_usd', true ) ) );
			if ( $setup_errors ) : ?>
			<div class="mm-admin-help mm-bundle-only mm-setup-pending" role="status"><strong>مدل مجموعه ذخیره شده است؛ ثبت‌نام تا تکمیل تنظیمات بسته است.</strong><ul><?php foreach ( $setup_errors as $message ) : ?><li><?php echo esc_html( $message ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>
		<?php endif; ?>
		<?php woocommerce_wp_text_input( array( 'id'=>'_mm_academy_full_irr','label'=>'قیمت کامل (ریال)','description'=>'مبلغ مستقل و بدون جداکننده. خالی: خرید کامل غیرفعال.','desc_tip'=>true ) ); ?>
		<?php woocommerce_wp_text_input( array( 'id'=>'_mm_academy_full_usd','label'=>'قیمت کامل (دلار)','description'=>'حداکثر دو رقم اعشار؛ مستقل از ریال.','desc_tip'=>true ) ); ?>
		<?php woocommerce_wp_text_input( array( 'wrapper_class'=>'mm-single-only', 'id'=>'_mm_spot_course_id','label'=>'شناسه دوره اسپات‌پلیر','description'=>'شناسه ۲۴ کاراکتری دوره؛ تمام سرفصل‌های این آموزش زیر همین دوره باشند.','desc_tip'=>true ) ); ?>
		<?php woocommerce_wp_textarea_input( array( 'id'=>'_mm_academy_summary','label'=>'خلاصه تأییدشده برای راهنما','description'=>'اهداف، مخاطب، پیش‌نیاز و محدوده واقعی آموزش را بنویسید.','desc_tip'=>true ) ); ?>
		<div class="mm-admin-help"><p><strong>قیمت خالی:</strong> ثبت‌نام تکی آن سرفصل در همان ارز فعال نیست. مقدار صفر یعنی رایگان.</p><p><strong>تکمیل دوره:</strong> برای خریدار قبلی، مبلغ کمترِ قیمت بسته کامل و مجموع قیمت فعلی بخش‌های باقی‌مانده در همان ارز محاسبه می‌شود. خرید کامل فقط شامل سرفصل‌های فعلی است.</p></div>
		<div id="mm-admin-sections">
			<?php foreach ( $rows as $index => $row ) { if ( mm_academy_is_bundle( $id ) && ! isset( $row['single_indices'] ) ) { $row['single_indices'] = ''; } mm_academy_admin_row( array_merge( mm_academy_admin_default_row(), $row ), $index ); } ?>
		</div>
		<input type="hidden" name="mm_sections_complete" value="1">
		<p class="mm-admin-add"><button type="button" class="button button-primary" id="mm-add-section">+ افزودن سرفصل</button></p>
		<template id="mm-section-template"><?php mm_academy_admin_row( mm_academy_admin_default_row(), '__INDEX__' ); ?></template>
		<?php do_action( 'mm_academy_product_policy_fields', $id ); ?>
		<div class="mm-admin-help">شناسه هر سرفصل پس از ذخیره ثابت می‌ماند. بایگانی، سرفصل را از فروش جدید خارج می‌کند و سابقه سفارش‌های قبلی را نگه می‌دارد.</div>
	</div>
	<?php
} );

add_action( 'woocommerce_process_product_meta', static function ( $product_id ) {
	if ( ! isset( $_POST['mm_academy_product_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mm_academy_product_nonce'] ) ), 'mm_academy_product' ) || ! current_user_can( 'edit_post', $product_id ) ) { return; }
	$input = wp_unslash( $_POST );
	// PHP may truncate a large repeater at max_input_vars. Never interpret a
	// partially received form as an instruction to archive its missing rows.
	if ( '1' !== (string) ( $input['mm_sections_complete'] ?? '' ) ) {
		WC_Admin_Meta_Boxes::add_error( 'اطلاعات سرفصل‌ها کامل دریافت نشد و تغییرات آموزشی ذخیره نشد. محدودیت max_input_vars هاست را به حداقل ۵۰۰۰ افزایش دهید و دوباره تلاش کنید.' );
		return;
	}
	$enabled = isset( $input['_mm_academy_enabled'] ) ? 'yes' : 'no';
	$old = mm_academy_sections( $product_id );
	$old_bundle = mm_academy_is_bundle( (int) $product_id );
	$requested_mode = $input['_mm_academy_delivery_mode'] ?? ( $old_bundle ? 'bundle' : 'single' );
	if ( ! in_array( $requested_mode, array( 'single', 'bundle' ), true ) ) { WC_Admin_Meta_Boxes::add_error( 'مدل فروش نامعتبر است؛ تغییرات آموزشی ذخیره نشد.' ); return; }
	$bundle = 'bundle' === $requested_mode;
	$old_ids = array_column( $old, 'id' );
	$seen = array(); $rows = array(); $errors = array();
	$raw_rows = is_array( $input['mm_sections'] ?? null ) ? $input['mm_sections'] : array();
	if ( count( $raw_rows ) > 200 ) { $errors[] = 'هر آموزش می‌تواند حداکثر ۲۰۰ سرفصل داشته باشد.'; }
	foreach ( array_slice( $raw_rows, 0, 200 ) as $raw ) {
		if ( ! is_array( $raw ) ) { continue; }
		$title = sanitize_text_field( $raw['title'] ?? '' );
		if ( '' === $title ) { continue; }
		$id = sanitize_key( $raw['id'] ?? '' );
		if ( ! in_array( $id, $old_ids, true ) || isset( $seen[ $id ] ) ) { $id = 's_' . str_replace( '-', '', wp_generate_uuid4() ); }
		$seen[ $id ] = true;
		$row = array( 'id'=>$id, 'title'=>$title, 'description'=>sanitize_textarea_field( $raw['description'] ?? '' ), 'minutes'=>min( 100000, absint( $raw['minutes'] ?? 0 ) ), 'keywords'=>sanitize_text_field( $raw['keywords'] ?? '' ), 'level'=>in_array( $raw['level'] ?? '', array( 'all','beginner','intermediate','advanced' ), true ) ? $raw['level'] : 'all', 'archived'=>! empty( $raw['archived'] ), 'enabled'=>! empty( $raw['enabled'] ) && empty( $raw['archived'] ) );
		foreach ( array( 'IRR', 'USD' ) as $currency ) {
			$key = 'price_' . strtolower( $currency );
			$value = trim( (string) ( $raw[ $key ] ?? '' ) );
			$minor = mm_academy_minor_units( $value, $currency );
			if ( '' !== $value && null === $minor ) { $errors[] = 'قیمت ' . $currency . ' در سرفصل «' . $title . '» معتبر نیست.'; }
			$row[ $key ] = null === $minor ? '' : mm_academy_decimal( $minor, $currency );
		}
		$row['spot_indices'] = preg_replace( '/\s+/', '', sanitize_text_field( $raw['spot_indices'] ?? '' ) );
		if ( ! $bundle && ! mm_academy_valid_indices( $row['spot_indices'] ) ) { $errors[] = 'شماره محتواهای سرفصل «' . $title . '» معتبر نیست؛ نمونه درست: 0-3,7,9-11'; }
		// Keep the two mode-specific mappings separate, so switching an unsold
		// product to a bundle draft does not destroy its original chapter ranges.
		$row['single_indices'] = $row['spot_indices'];
		$row['spot_course_id'] = strtolower( trim( sanitize_text_field( $raw['spot_course_id'] ?? '' ) ) );
		$row['bundle_indices'] = preg_replace( '/\s+/', '', sanitize_text_field( $raw['bundle_indices'] ?? '' ) );
		if ( '0-' === $row['bundle_indices'] ) { $row['bundle_indices'] = ''; }
		if ( $bundle ) { $row['spot_indices'] = $row['bundle_indices']; }
		$rows[] = $row;
	}
	// A deleted editor row is archived, never silently destroyed or reassigned.
	foreach ( $old as $row ) {
		if ( ! isset( $seen[ $row['id'] ] ) ) { $row['enabled'] = false; $row['archived'] = true; $rows[] = $row; }
	}
	$prices = array();
	foreach ( array( 'IRR','USD' ) as $currency ) {
		$key = '_mm_academy_full_' . strtolower( $currency );
		$value = trim( (string) ( $input[ $key ] ?? '' ) );
		$minor = mm_academy_minor_units( $value, $currency );
		if ( '' !== $value && null === $minor ) { $errors[] = 'قیمت کامل دوره در واحد ' . $currency . ' معتبر نیست.'; }
		$prices[ $key ] = null === $minor ? '' : mm_academy_decimal( $minor, $currency );
	}
	$spot_id = strtolower( trim( sanitize_text_field( $input['_mm_spot_course_id'] ?? '' ) ) );
	if ( ! $bundle && '' !== $spot_id && ! preg_match( '/^[a-f0-9]{24}$/D', $spot_id ) ) { $errors[] = 'شناسه دوره اسپات‌پلیر باید ۲۴ کاراکتر هگزادسیمال باشد.'; }
	$active = static fn( $items ) => array_values( array_filter( $items, static fn( $r ) => ! empty( $r['enabled'] ) && empty( $r['archived'] ) ) );
	// Setup requirements govern enrolment, not saving the editor. An unsold
	// product can persist an incomplete bundle and be completed in later edits.
	$setup_errors = $bundle ? mm_academy_bundle_setup_errors( $rows, $prices ) : array();
	if ( $old_bundle !== $bundle || $bundle ) {
		// Woo order item tables are shared between classic orders and HPOS.
		global $wpdb;
		$has_orders = $wpdb->get_var( $wpdb->prepare( "SELECT p.order_item_id FROM {$wpdb->prefix}woocommerce_order_itemmeta p INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id=p.order_item_id AND m.meta_key='_mm_purchase' WHERE p.meta_key='_product_id' AND p.meta_value=%s LIMIT 1", (string) $product_id ) );
		$has_rights = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mm_entitlements WHERE course_id=%d LIMIT 1", $product_id ) );
		$map = static function( $items ) use ( $active ) {
			$out = array(); foreach ( $active( $items ) as $r ) { $out[$r['id']] = array( strtolower( (string) ( $r['spot_course_id'] ?? '' ) ), (string) ( $r['spot_indices'] ?? '' ) ); } ksort( $out ); return $out;
		};
		if ( $has_orders || $has_rights ) {
			if ( $old_bundle !== $bundle || $map( $old ) !== $map( $rows ) ) { $errors[] = 'پس از ثبت سفارش، تغییر مدل فروش یا ترکیب مجموعه مجاز نیست. برای ترکیب جدید محصول جدید بسازید.'; }
			if ( $bundle && 'yes' === $enabled ) { $errors = array_merge( $errors, $setup_errors ); }
		}
	}
	$errors = apply_filters( 'mm_academy_policy_validation_errors', $errors, $input, $product_id );
	if ( $errors ) { foreach ( $errors as $error ) { WC_Admin_Meta_Boxes::add_error( $error ); } return; }
	update_post_meta( $product_id, '_mm_academy_enabled', $enabled );
	update_post_meta( $product_id, '_mm_academy_delivery_mode', $bundle ? 'bundle' : 'single' );
	update_post_meta( $product_id, '_mm_academy_sections', $rows );
	update_post_meta( $product_id, '_mm_spot_course_id', $spot_id );
	update_post_meta( $product_id, '_mm_academy_summary', sanitize_textarea_field( $input['_mm_academy_summary'] ?? '' ) );
	foreach ( $prices as $key => $value ) { update_post_meta( $product_id, $key, $value ); }
	do_action( 'mm_academy_product_policy_save', $product_id, $input );
	if ( 'yes' === $enabled ) {
		$product = wc_get_product( $product_id );
		if ( $product && $product->is_type( 'simple' ) ) { $product->set_virtual( true ); $product->set_sold_individually( true ); $product->set_manage_stock( false ); $product->set_stock_status( 'instock' ); $product->save(); }
	}
}, 40 );

add_action( 'admin_enqueue_scripts', static function ( $hook ) {
	$screen = get_current_screen();
	if ( ! $screen || ( 'product' !== $screen->post_type && false === strpos( $hook, 'mm-academy' ) ) ) { return; }
	wp_enqueue_style( 'mm-academy-admin', MM_ACADEMY_URL . 'assets/admin.css', array(), MM_ACADEMY_VERSION );
	wp_enqueue_script( 'mm-academy-admin', MM_ACADEMY_URL . 'assets/admin.js', array(), MM_ACADEMY_VERSION, true );
} );

add_action( 'admin_menu', static function () {
	add_menu_page( 'آکادمی محمود مقدسی', 'آکادمی مقدسی', 'manage_woocommerce', 'mm-academy', 'mm_academy_admin_page', 'dashicons-welcome-learn-more', 56 );
	add_submenu_page( 'mm-academy', 'آموزش‌ها', 'آموزش‌ها', 'edit_products', 'edit.php?post_type=product&mm_course=1' );
	add_submenu_page( 'mm-academy', 'تنظیمات آکادمی', 'تنظیمات', 'manage_woocommerce', 'mm-academy-settings', 'mm_academy_settings_page' );
} );

add_action( 'pre_get_posts', static function ( $query ) {
	if ( is_admin() && $query->is_main_query() && 'product' === $query->get( 'post_type' ) && isset( $_GET['mm_course'] ) && current_user_can( 'edit_products' ) ) {
		$query->set( 'meta_key', '_mm_academy_enabled' ); $query->set( 'meta_value', 'yes' );
	}
} );

function mm_academy_admin_page(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
	?>
	<div class="wrap mm-admin-wrap" dir="rtl"><h1>آکادمی محمود مقدسی</h1><p>هر آموزش یک محصول است؛ سرفصل‌ها، قیمت‌های مستقل و ارتباط با اسپات‌پلیر را در تب «آموزش و سرفصل‌ها» مدیریت کنید.</p><div class="mm-admin-dashboard"><a class="mm-admin-card" href="<?php echo esc_url( admin_url( 'edit.php?post_type=product&mm_course=1' ) ); ?>"><h2>آموزش‌ها</h2><p>مدیریت دوره، قیمت و سرفصل‌ها</p></a><a class="mm-admin-card" href="<?php echo esc_url( admin_url( 'admin.php?page=mm-academy-settings' ) ); ?>"><h2>تنظیمات اتصال</h2><p>درگاه‌های هر ارز و سرویس‌های آموزشی</p></a><a class="mm-admin-card" href="<?php echo esc_url( function_exists( 'wc_get_page_screen_id' ) && class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? admin_url( 'admin.php?page=wc-orders' ) : admin_url( 'edit.php?post_type=shop_order' ) ); ?>"><h2>سفارش‌ها</h2><p>خریدها و سرفصل‌های هر سفارش</p></a></div><?php do_action( 'mm_academy_admin_dashboard' ); ?></div>
	<?php
}

function mm_academy_settings_page(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
	$settings = mm_academy_settings();
	$gateways = WC()->payment_gateways()->payment_gateways();
	unset( $gateways['cod'] );
	?>
	<div class="wrap mm-admin-wrap mm-spot-workspace" dir="rtl"><?php mm_academy_spot_header( 'settings' ); ?><h1>تنظیمات آکادمی</h1>
	<?php if ( isset( $_GET['saved'] ) ) : ?><div class="notice notice-success"><p>تنظیمات ذخیره شد.</p></div><?php endif; ?>
	<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post"><input type="hidden" name="action" value="mm_academy_settings"><?php wp_nonce_field( 'mm_academy_settings' ); ?>
	<h2>درگاه مجاز برای هر واحد پرداخت</h2><p>درگاهی را انتخاب کنید که همان ارز را دریافت و تأیید می‌کند. پرداخت در محل برای سفارش آموزشی در دسترس نیست. انتخاب نکردن درگاه، پرداخت پولی آن ارز را غیرفعال می‌کند.</p>
	<table class="form-table"><tbody><?php foreach ( array( 'IRR'=>'پرداخت ریالی','USD'=>'پرداخت دلاری' ) as $currency => $label ) : ?><tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><?php foreach ( $gateways as $gateway ) : ?><label class="mm-admin-gateway"><input type="checkbox" name="mm_settings[gateways_<?php echo strtolower( $currency ); ?>][]" value="<?php echo esc_attr( $gateway->id ); ?>" <?php checked( in_array( $gateway->id, (array) ( $settings[ 'gateways_' . strtolower( $currency ) ] ?? array() ), true ) ); ?>> <?php echo esc_html( $gateway->get_method_title() ); ?> <code><?php echo esc_html( $gateway->id ); ?></code></label><?php endforeach; ?></td></tr><?php endforeach; ?></tbody></table>
	<?php do_action( 'mm_academy_settings_fields', $settings ); ?>
	<?php submit_button( 'ذخیره تنظیمات' ); ?></form></div>
	<?php
}

add_action( 'admin_post_mm_academy_settings', static function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'دسترسی کافی ندارید.', '', array( 'response'=>403 ) ); }
	check_admin_referer( 'mm_academy_settings' );
	$posted = isset( $_POST['mm_settings'] ) && is_array( $_POST['mm_settings'] ) ? wp_unslash( $_POST['mm_settings'] ) : array();
	$settings = mm_academy_settings();
	$known = array_diff( array_keys( WC()->payment_gateways()->payment_gateways() ), array( 'cod' ) );
	foreach ( array( 'irr','usd' ) as $currency ) {
		$key = 'gateways_' . $currency;
		$values = is_array( $posted[ $key ] ?? null ) ? array_map( 'sanitize_key', $posted[ $key ] ) : array();
		$settings[ $key ] = array_values( array_intersect( $known, $values ) );
	}
	$settings = apply_filters( 'mm_academy_sanitize_settings', $settings, $posted );
	update_option( 'mm_academy_settings', $settings, false );
	wp_safe_redirect( admin_url( 'admin.php?page=mm-academy-settings&saved=1' ) ); exit;
} );

add_action( 'woocommerce_coupon_options', static function ( $id, $coupon ) {
	foreach ( array( 'IRR'=>'مبلغ تخفیف ثابت به ریال','USD'=>'مبلغ تخفیف ثابت به دلار' ) as $currency => $label ) {
		woocommerce_wp_text_input( array( 'id'=>'_mm_coupon_' . strtolower( $currency ),'label'=>$label,'value'=>$coupon->get_meta( '_mm_coupon_' . strtolower( $currency ) ),'description'=>'برای کد درصدی کاربرد ندارد؛ خالی یعنی تخفیف ثابت در این ارز فعال نیست.','desc_tip'=>true ) );
	}
	foreach ( array( 'IRR'=>'ریال', 'USD'=>'دلار' ) as $currency => $label ) {
		foreach ( array( 'min'=>'حداقل خرید', 'max'=>'حداکثر خرید' ) as $short => $text ) {
			$key = '_mm_coupon_' . $short . '_' . strtolower( $currency );
			woocommerce_wp_text_input( array( 'id'=>$key,'label'=>$text . ' (' . $label . ')','value'=>$coupon->get_meta( $key ),'description'=>'محدوده مخصوص آموزش‌ها در همین ارز. خالی یعنی بدون محدودیت؛ اگر محدوده عمومی ووکامرس تنظیم شده باشد، مقدار مستقل این ارز هم لازم است.','desc_tip'=>true ) );
		}
	}
}, 20, 2 );
add_action( 'woocommerce_coupon_options_save', static function ( $id, $coupon ) {
	if ( ! current_user_can( 'edit_shop_coupon', $id ) ) { return; }
	foreach ( array( 'IRR','USD' ) as $currency ) {
		foreach ( array( '', 'min_', 'max_' ) as $part ) {
			$key = '_mm_coupon_' . $part . strtolower( $currency );
			if ( ! isset( $_POST[ $key ] ) ) { continue; }
			$value = trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
			$minor = mm_academy_minor_units( $value, $currency );
			if ( '' !== $value && null === $minor ) { WC_Admin_Meta_Boxes::add_error( 'مبلغ تخفیف ' . $currency . ' معتبر نیست.' ); continue; }
			$coupon->update_meta_data( $key, null === $minor ? '' : mm_academy_decimal( $minor, $currency ) );
		}
	}
	$coupon->save();
}, 20, 2 );
