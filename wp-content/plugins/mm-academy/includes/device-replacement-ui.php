<?php
/** Operator and student views for the same replacement request. */
defined( 'ABSPATH' ) || exit;

function mm_academy_replacement_states(): array {
	return array(
		'new' => 'ثبت‌شده', 'reviewing' => 'در حال بررسی', 'awaiting_payment' => 'در انتظار پرداخت',
		'payment_review' => 'پرداخت نیازمند بررسی', 'awaiting_revocation' => 'در انتظار لغو قطعی دستگاه‌ها',
		'applying' => 'در حال ثبت ظرفیت', 'sync_error' => 'خطای همگام‌سازی',
		'completed' => 'تکمیل‌شده', 'rejected' => 'رد یا بسته‌شده',
	);
}

function mm_academy_replacement_state( string $state ): string {
	return mm_academy_replacement_states()[ $state ] ?? 'نیازمند بررسی';
}

function mm_academy_replacement_input( string $field ): string {
	return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';
}

function mm_academy_replacement_money( int $amount, string $currency ): string {
	return $amount ? mm_academy_money( mm_academy_decimal( $amount, $currency ), $currency ) : 'رایگان';
}

add_filter( 'woocommerce_account_menu_items', static function ( $items ) {
	$result = array();
	foreach ( $items as $key => $title ) {
		$result[ $key ] = $title;
		if ( $key === 'my-courses' ) { $result['manage-devices'] = 'مدیریت دستگاه‌ها'; }
	}
	return $result;
}, 25 );

add_action( 'woocommerce_account_manage-devices_endpoint', 'mm_academy_replacement_account' );

function mm_academy_replacement_account(): void {
	$user_id = get_current_user_id();
	if ( ! $user_id ) { return; }
	if ( ! mm_academy_operations_ready() ) { echo '<p>مدیریت دستگاه‌ها موقتاً در دسترس نیست.</p>'; return; }
	global $wpdb;
	$table = $wpdb->prefix . 'mm_device_replacements';
	$policy = mm_academy_replacement_policy( $user_id );
	$usage = mm_academy_replacement_usage( $user_id, $policy );
	$open = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE open_user=%d", $user_id ) );
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT l.* FROM {$wpdb->prefix}mm_licenses l WHERE l.user_id=%d AND l.remote_id<>'' AND EXISTS (
			SELECT 1 FROM {$wpdb->prefix}mm_entitlements e WHERE e.user_id=l.user_id AND e.course_id=l.course_id AND e.license_scope=l.license_scope AND e.state='active'
		) ORDER BY l.id DESC", $user_id
	), ARRAY_A );
	$history_page = isset( $_GET['device_history'] ) && is_scalar( $_GET['device_history'] ) ? max( 1, absint( $_GET['device_history'] ) ) : 1;
	$history = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE user_id=%d ORDER BY id DESC LIMIT 20 OFFSET %d", $user_id, ( $history_page - 1 ) * 20 ), ARRAY_A );
	$messages = array(
		'saved' => 'درخواست ثبت شد. وضعیت و فاکتور احتمالی را در سوابق همین صفحه ببینید.',
		'open' => 'ابتدا نتیجهٔ درخواست باز را پیگیری کنید.',
		'identity' => 'شماره همراه حساب را با روش ورود یا تنظیمات امنیتی سایت تأیید کنید.',
		'cooldown' => 'زمان مجاز درخواست بعدی هنوز نرسیده است.',
		'invalid_request' => 'دلیل تعویض را وارد کنید و فرم را دوباره بفرستید.',
		'unavailable' => 'این لایسنس برای درخواست تعویض در دسترس نیست.',
		'invalid_quantity' => 'سفارش و تعداد مجاز دستگاه را بررسی کنید.',
		'unpriced' => 'هزینه تعویض در واحد پرداخت فعلی تنظیم نشده است.',
	);
	$message = isset( $_GET['mm_device_result'] ) && is_string( $_GET['mm_device_result'] ) ? sanitize_key( $_GET['mm_device_result'] ) : '';
	$identity_ready = ! $policy['phone'] || get_user_meta( $user_id, '_voiceweb_verified_phone', true );
	$currency = mm_academy_currency();
	?>
	<section class="mm-learning-library mm-replacement-account" dir="rtl">
		<header class="mm-library-header"><div>
			<h2>مدیریت دستگاه‌ها</h2>
			<p>برای فعال‌کردن لایسنس روی دستگاه جدید، درخواست تعویض ثبت کنید. بعد از تأیید لغو دستگاه قبلی، همان کلید قابل استفاده است.</p>
		</div></header>
		<?php if ( isset( $messages[ $message ] ) ) : ?><p role="status"><?php echo esc_html( $messages[ $message ] ); ?></p><?php endif; ?>
		<p class="mm-device-notice">فهرست دستگاه‌ها در پنل مدرس بررسی می‌شود. اگر دستگاه قبلی آفلاین باشد، لغو تا اتصال دوباره و به‌روزرسانی لایسنس ممکن است در انتظار بماند. تا دریافت نتیجه، کلید را روی دستگاه جدید وارد نکنید.</p>
		<?php if ( ! $policy['enabled'] ) : ?><p>ثبت درخواست جدید در حال حاضر غیرفعال است.</p><?php endif; ?>
		<?php if ( ! $identity_ready ) : ?><p>برای ثبت درخواست، شماره همراه حساب باید تأیید شده باشد.</p><?php endif; ?>
		<?php if ( $usage['next'] > time() ) : ?>
			<p>زمان ثبت درخواست بعدی <?php echo esc_html( wp_date( get_option( 'date_format' ), $usage['next'] ) ); ?></p>
		<?php endif; ?>
		<?php if ( $open ) : ?><p>یک درخواست باز دارید. نتیجه و اقدام بعدی در سوابق درج می‌شود.</p><?php endif; ?>
		<?php if ( ! $rows ) : ?><p>لایسنس دارای دسترسی فعال در این حساب موجود نیست.</p><?php endif; ?>
		<?php foreach ( $rows as $license ) :
			$course_id = (int) $license['course_id'];
			$scope = (string) $license['license_scope'];
			$quota = mm_academy_device_quota( $user_id, $course_id, $license );
			?>
			<article class="mm-replacement-card">
				<h3><?php echo esc_html( mm_academy_scoped_title( $user_id, $course_id, $scope ) ); ?></h3>
				<p>ظرفیت مجاز <?php echo esc_html( number_format_i18n( $quota['p0'] ) ); ?> دستگاه</p>
				<?php $titles = mm_academy_replacement_course_titles( $license ); ?>
				<?php if ( $titles ) : ?><details><summary>محتوای خریداری‌شده</summary><ul><?php foreach ( $titles as $title ) : ?><li><?php echo esc_html( $title ); ?></li><?php endforeach; ?></ul></details><?php endif; ?>
				<?php if ( ! in_array( $license['state'], array( 'revoked', 'revocation_required' ), true ) && $license['license_key'] ) : ?>
					<details><summary>کلید لایسنس</summary><code class="mm-replacement-key" dir="ltr"><?php echo esc_html( $license['license_key'] ); ?></code></details>
				<?php endif; ?>
				<?php if ( $policy['enabled'] && $identity_ready && ! $open && $usage['next'] <= time() && $license['state'] === 'active' ) :
					$count_max = min( $quota['p0'], $policy['max'] );
					?>
					<form class="mm-replacement-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'mm_device_replace_' . $license['id'] ); ?>
						<input type="hidden" name="action" value="mm_device_replacement_submit">
						<input type="hidden" name="license_id" value="<?php echo (int) $license['id']; ?>">
						<input type="hidden" name="submission_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
						<label>تعداد و هزینهٔ تعویض
							<select name="quantity" required>
							<?php for ( $quantity = 1; $quantity <= $count_max; ++$quantity ) :
								$price = mm_academy_replacement_price( $quantity, $usage['free'], $currency, $policy );
								?>
								<option value="<?php echo (int) $quantity; ?>" <?php disabled( null === $price ); ?>><?php echo esc_html( number_format_i18n( $quantity ) . ' دستگاه — ' . ( null === $price ? 'هزینه تنظیم نشده' : html_entity_decode( wp_strip_all_tags( mm_academy_replacement_money( $price, $currency ) ), ENT_QUOTES, 'UTF-8' ) ) ); ?></option>
							<?php endfor; ?>
							</select>
						</label>
						<label>دلیل تعویض <textarea name="reason" required rows="3" maxlength="400"></textarea></label>
						<p class="mm-device-notice">مدل یا سیستم‌عامل دستگاه قدیمی را شرح دهید. رمز یا اطلاعات خصوصی وارد نکنید.</p>
						<button class="button" type="submit">ثبت درخواست تعویض</button>
					</form>
				<?php elseif ( $license['state'] !== 'active' ) : ?>
					<p>پس از فعال شدن لایسنس، وضعیت تعویض را اینجا بررسی کنید.</p>
				<?php endif; ?>
			</article>
		<?php endforeach; ?>
		<h3>سوابق درخواست‌ها</h3>
		<?php if ( ! $history ) : ?><p>درخواستی ثبت نشده است.</p><?php endif; ?>
		<?php foreach ( $history as $request ) :
			$license = mm_academy_replacement_license( (int) $request['license_id'] );
			?>
			<article class="mm-replacement-card">
				<h4>درخواست <?php echo (int) $request['id']; ?> · <?php echo esc_html( mm_academy_replacement_state( $request['state'] ) ); ?></h4>
				<?php if ( $license ) : ?><p><?php echo esc_html( mm_academy_scoped_title( $user_id, (int) $license['course_id'], $license['license_scope'] ) ); ?></p><?php endif; ?>
				<p><?php echo esc_html( get_date_from_gmt( $request['created_at'] ) . ' · ' . number_format_i18n( $request['quantity'] ) . ' دستگاه' ); ?> · <?php echo wp_kses_post( mm_academy_replacement_money( (int) $request['amount_minor'], $request['currency'] ) ); ?></p>
				<?php
				if ( 'awaiting_payment' === $request['state'] && $request['payment_order_id'] ) {
					$order = wc_get_order( $request['payment_order_id'] );
					if ( mm_academy_replacement_order_matches( $request, $order ) && $order->needs_payment() ) {
						echo '<a class="button" href="' . esc_url( $order->get_checkout_payment_url() ) . '">پرداخت فاکتور تعویض</a>';
					}
				} elseif ( 'completed' === $request['state'] ) {
					echo '<p>می‌توانید همان کد را روی دستگاه جدید فعال کنید.</p>';
				} elseif ( 'sync_error' === $request['state'] ) {
					echo '<p>خطای همگام‌سازی برای بررسی به مدیر ارجاع شده است. نتیجه در این بخش ثبت می‌شود.</p>';
				}
				?>
			</article>
		<?php endforeach; ?>
		<?php if ( $history_page > 1 ) : ?><a href="<?php echo esc_url( add_query_arg( 'device_history', $history_page - 1, wc_get_account_endpoint_url( 'manage-devices' ) ) ); ?>">صفحهٔ قبل</a><?php endif; ?>
		<?php if ( count( $history ) === 20 ) : ?><a href="<?php echo esc_url( add_query_arg( 'device_history', $history_page + 1, wc_get_account_endpoint_url( 'manage-devices' ) ) ); ?>">صفحهٔ بعد</a><?php endif; ?>
	</section>
	<?php
}

add_action( 'admin_post_mm_device_replacement_submit', static function () {
	if ( ! is_user_logged_in() ) { auth_redirect(); exit; }
	$license_id = absint( mm_academy_replacement_input( 'license_id' ) );
	check_admin_referer( 'mm_device_replace_' . $license_id );
	$result = mm_academy_replacement_submit( get_current_user_id(), $license_id, absint( mm_academy_replacement_input( 'quantity' ) ), sanitize_textarea_field( mm_academy_replacement_input( 'reason' ) ), sanitize_key( mm_academy_replacement_input( 'submission_key' ) ) );
	wp_safe_redirect( add_query_arg( 'mm_device_result', is_wp_error( $result ) ? $result->get_error_code() : 'saved', wc_get_account_endpoint_url( 'manage-devices' ) ) );
	exit;
} );

add_action( 'admin_menu', static function () {
	add_submenu_page( 'mm-academy', 'درخواست‌های تعویض دستگاه', 'تعویض دستگاه‌ها', 'manage_woocommerce', 'mm-academy-replacements', 'mm_academy_replacement_admin_page' );
} );

add_action( 'admin_post_mm_device_replacement_manage', static function () {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'دسترسی مجاز نیست.', '', array( 'response' => 403 ) ); }
	$id = absint( mm_academy_replacement_input( 'request_id' ) );
	check_admin_referer( 'mm_device_manage_' . $id );
	$result = mm_academy_replacement_admin_operation( $id, sanitize_key( mm_academy_replacement_input( 'operation' ) ), wp_unslash( $_POST ) );
	if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), 'تعویض دستگاه', array( 'response' => 409, 'back_link' => true ) ); }
	if ( function_exists( 'mm_academy_desk_return' ) ) { mm_academy_desk_return( 'devices' ); }
	wp_safe_redirect( admin_url( 'admin.php?page=mm-academy-replacements&request_id=' . $id ) );
	exit;
} );

function mm_academy_replacement_admin_page(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
	if ( ! mm_academy_operations_ready() ) { echo '<p>ارتقای پایگاه‌داده کامل نشده است.</p>'; return; }
	global $wpdb;
	$table = $wpdb->prefix . 'mm_device_replacements';
	$states = mm_academy_replacement_states();
	$filter = mm_academy_spot_arg( 'state' );
	$page = mm_academy_spot_page_number();
	$requested = absint( mm_academy_spot_arg( 'request_id' ) );
	$license_id = absint( mm_academy_spot_arg( 'license_id' ) );
	$q = mm_academy_spot_arg( 'q' );
	$where = '1=1';
	if ( $filter === 'open' ) { $where .= " AND r.state NOT IN ('completed','rejected')"; }
	elseif ( isset( $states[ $filter ] ) ) { $where .= $wpdb->prepare( ' AND r.state=%s', $filter ); }
	if ( $license_id ) { $where .= $wpdb->prepare( ' AND r.license_id=%d', $license_id ); }
	if ( $q !== '' ) { $like = '%' . $wpdb->esc_like( $q ) . '%'; $where .= $wpdb->prepare( ' AND (r.id=%d OR r.user_id=%d OR r.purchase_order_id=%d OR r.payment_order_id=%d OR r.remote_id=%s OR u.display_name LIKE %s OR u.user_email LIKE %s)', absint($q), absint($q), absint($q), absint($q), $q, $like, $like ); }
	if ( $requested ) { $where = $wpdb->prepare( 'r.id=%d', $requested ); }
	$requests = $wpdb->get_results( $wpdb->prepare( "SELECT r.* FROM $table r LEFT JOIN {$wpdb->users} u ON u.ID=r.user_id WHERE $where ORDER BY r.id DESC LIMIT 20 OFFSET %d", $requested ? 0 : ($page-1)*20 ), ARRAY_A );
	$url = admin_url( 'admin.php?page=mm-academy-replacements' );
	?>
	<div class="wrap mm-admin-wrap mm-spot-workspace" dir="rtl">
        <?php mm_academy_spot_header( 'replacements' ); ?>
		<h1>درخواست‌های تعویض دستگاه</h1>
		<p><a href="<?php echo esc_url( $url ); ?>">همهٔ درخواست‌ها</a> · <a href="<?php echo esc_url( admin_url( 'admin.php?page=mm-academy-spot-guide#mm-guide-replacement' ) ); ?>">راهنمای تعویض</a> · <a href="https://panel.spotplayer.ir/" target="_blank" rel="noopener noreferrer">پنل اسپات‌پلیر</a></p>
		<form method="get" class="mm-spot-filter">
			<input type="hidden" name="page" value="mm-academy-replacements"><input type="hidden" name="license_id" value="<?php echo (int) $license_id; ?>"><label>جستجو <input name="q" value="<?php echo esc_attr($q); ?>" placeholder="دانشجو، سفارش، شناسه"></label>
			<label>وضعیت <select name="state"><option value="">همه</option><option value="open" <?php selected( $filter, 'open' ); ?>>در جریان</option><?php foreach ( $states as $state => $label ) : ?><option value="<?php echo esc_attr( $state ); ?>" <?php selected( $filter, $state ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
			<button class="button" type="submit">نمایش</button>
		</form>
		<?php if ( ! $requests ) : ?><p>درخواستی برای نمایش وجود ندارد.</p><?php endif; ?>
		<?php foreach ( $requests as $request ) { mm_academy_replacement_admin_card( $request ); } ?>
		<?php if ( ! $requested ) { mm_academy_spot_pager( 'replacements', $page, count((array)$requests), 20, array('state'=>$filter,'q'=>$q,'license_id'=>$license_id) ); } ?>
	</div>
	<?php
}

function mm_academy_replacement_admin_card( array $request, bool $desk = false ): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
	$reviewer = $request['reviewer_id'] ? get_userdata( $request['reviewer_id'] ) : null;
	$license = mm_academy_replacement_license( (int) $request['license_id'] );
	if ( $license && (int) $license['user_id'] !== (int) $request['user_id'] ) { $license = null; }
	$state = $request['state'];
	$can_edit_orders = current_user_can( 'edit_shop_orders' );
	$purchase = $can_edit_orders ? wc_get_order( $request['purchase_order_id'] ) : null;
	$payment = $can_edit_orders && $request['payment_order_id'] ? wc_get_order( $request['payment_order_id'] ) : null;
	?>
	<article class="<?php echo $desk ? 'mm-desk-record' : 'card'; ?>">
		<?php if ( ! $desk ) :
			$user = get_userdata( $request['user_id'] );
			$switch = mm_academy_switch_link( (int) $request['user_id'], 'device', (int) $request['id'] );
			?>
			<h2>درخواست <?php echo (int) $request['id']; ?> · <?php echo esc_html( mm_academy_replacement_state( $state ) ); ?></h2>
			<p>دانشجو <?php echo esc_html( $user ? $user->display_name : '#' . $request['user_id'] ); ?></p>
			<?php if ( $switch ) { echo '<p>' . $switch . '</p>'; } ?>
			<?php if ( $user && current_user_can( 'edit_user', $user->ID ) ) : ?><p><a href="<?php echo esc_url( get_edit_user_link( $user->ID ) ); ?>">پروفایل و استثنای سیاست تعویض</a></p><?php endif; ?>
			<?php if ( $license ) : ?>
				<p><a class="button" href="<?php echo esc_url( mm_academy_spot_url( 'access', array( 'license_id' => $license['id'] ) ) ); ?>">پرونده لایسنس</a></p>
				<p>دوره <?php echo esc_html( mm_academy_scoped_title( (int) $request['user_id'], (int) $license['course_id'], $license['license_scope'] ) ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
		<p class="mm-desk-facts">
			<span><strong>ثبت درخواست</strong> <?php echo esc_html( get_date_from_gmt( $request['created_at'] ) ); ?></span>
			<span><strong>بررسی‌کننده</strong> <?php echo esc_html( $reviewer ? $reviewer->display_name : '—' ); ?></span>
			<span><strong>شناسه لایسنس</strong> <code dir="ltr" data-mm-copy="شناسه اسپات‌پلیر"><?php echo esc_html( $request['remote_id'] ); ?></code></span>
			<?php if ( $desk && $license ) { echo mm_academy_desk_license_link( (int) $request['user_id'], (int) $license['id'] ); } ?>
		</p>
		<?php $titles = $license ? mm_academy_replacement_course_titles( $license ) : array(); ?>
		<?php if ( $titles ) : ?><p><strong>محتوای خریداری‌شده</strong> <?php echo esc_html( implode( '، ', $titles ) ); ?></p><?php endif; ?>
		<p class="mm-desk-facts">
			<span><strong>تعداد دستگاه</strong> <?php echo esc_html( number_format_i18n( $request['quantity'] ) ); ?></span>
			<span><strong>تعویض رایگان</strong> <?php echo esc_html( number_format_i18n( $request['free_units'] ) ); ?></span>
			<span><strong>هزینه</strong> <?php echo wp_kses_post( mm_academy_replacement_money( (int) $request['amount_minor'], $request['currency'] ) ); ?></span>
			<?php if ( $purchase ) : ?><a href="<?php echo esc_url( $purchase->get_edit_order_url() ); ?>">سفارش خرید #<?php echo (int) $request['purchase_order_id']; ?></a><?php endif; ?>
			<?php if ( $payment ) : ?><a href="<?php echo esc_url( $payment->get_edit_order_url() ); ?>">فاکتور تعویض #<?php echo (int) $request['payment_order_id']; ?></a><?php endif; ?>
		</p>
		<p><strong>دلیل درخواست</strong><br><?php echo nl2br( esc_html( $request['reason'] ) ); ?></p>
		<?php if ( $request['quota_before'] && $request['quota_target'] ) :
			$before = json_decode( $request['quota_before'], true );
			$target = json_decode( $request['quota_target'], true );
			?>
			<details>
				<summary>ظرفیت تجمعی کل <?php echo esc_html( number_format_i18n( $before['p0'] ) . ' ← ' . number_format_i18n( $target['p0'] ) ); ?></summary>
				<ul><?php foreach ( mm_academy_platforms() as $key => $name ) : ?><li><?php echo esc_html( $name . ' ' . number_format_i18n( $before[ $key ] ) . ' ← ' . number_format_i18n( $target[ $key ] ) ); ?></li><?php endforeach; ?></ul>
			</details>
		<?php endif; ?>
		<?php if ( ! in_array( $state, array( 'completed', 'rejected' ), true ) ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php mm_academy_spot_nonce_field( 'mm_device_manage_' . $request['id'] ); ?>
			<input type="hidden" name="action" value="mm_device_replacement_manage">
			<input type="hidden" name="request_id" value="<?php echo (int) $request['id']; ?>">
			<?php if ( 'new' === $state ) : ?>
				<button class="button button-primary" name="operation" value="review">شروع بررسی</button>
			<?php elseif ( 'reviewing' === $state ) : ?>
				<p>درخواست را بررسی کنید. اگر هزینه دارد، تأیید این مرحله فاکتور ووکامرس را آماده می‌کند.</p>
				<button class="button button-primary" name="operation" value="approve" data-mm-confirm="<?php echo $request['amount_minor'] ? 'درخواست تأیید و فاکتور ووکامرس آماده شود؟' : 'درخواست تعویض رایگان تأیید شود؟'; ?>">تأیید درخواست</button>
			<?php elseif ( 'awaiting_payment' === $state ) : ?>
				<p>بعد از تأیید پرداخت ووکامرس، اقدام بعدی ظاهر می‌شود. در صورت انصراف دانشجو، فاکتور پرداخت‌نشده را در ووکامرس لغو کنید و سپس درخواست را ببندید.</p>
			<?php elseif ( 'payment_review' === $state ) : ?>
				<p>وضعیت، مبلغ و بازپرداخت فاکتور را در ووکامرس بررسی کنید.</p>
				<button class="button" name="operation" value="payment_review">تطبیق مجدد پرداخت</button>
			<?php elseif ( 'awaiting_revocation' === $state ) : ?>
				<p>لایسنس بالا را در پنل مدرس باز کنید. دستگاه‌ها را شناسایی کنید، ظرفیت فعلی را تطبیق دهید و منتظر وضعیت قرمزِ لغو قطعی بمانید.</p>
				<?php for ( $index = 0; $index < (int) $request['quantity']; ++$index ) : ?>
					<p class="mm-desk-fields"><label>مرجع ثابت دستگاه <?php echo esc_html( number_format_i18n( $index + 1 ) ); ?> <input type="text" name="device_ref[]" dir="ltr" maxlength="100"></label>
						<label>سیستم‌عامل <select name="platform[]"><?php foreach ( mm_academy_platforms() as $key => $name ) : ?><option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $name ); ?></option><?php endforeach; ?></select></label>
					</p>
				<?php endfor; ?>
				<p class="description">برای هر دستگاه، از یک شناسه ثابت قابل تطبیق با همان ردیف استفاده کنید. اگر هویت دستگاه روشن نیست، درخواست را برای بررسی باز بگذارید.</p>
				<p><label><input type="checkbox" name="confirmed_revocation" value="1"> لغو قطعی هر دستگاه و ظرفیت فعلی همان لایسنس را در پنل بررسی کردم.</label></p>
				<button class="button button-primary" name="operation" value="proof" data-mm-confirm="لغو قطعی دستگاه‌ها ثبت و ظرفیت جدید برای همین لایسنس ارسال شود؟">ثبت لغو قطعی و ارسال ظرفیت</button>
			<?php elseif ( in_array( $state, array( 'applying', 'sync_error' ), true ) ) : ?>
				<p>لغو دستگاه‌ها ثبت شده است. در صورت خطا، تنظیمات و اعتبار پنل را بررسی و همان ظرفیت را دوباره ارسال کنید.</p>
				<button class="button" name="operation" value="retry">تلاش مجدد</button>
			<?php endif; ?>
			<?php if ( in_array( $state, array( 'new', 'reviewing', 'payment_review' ), true ) || ( 'awaiting_revocation' === $state && ! (int) $request['amount_minor'] ) ) : ?>
				<button class="button" name="operation" value="reject" data-mm-confirm="درخواست تعویض دستگاه رد و بسته شود؟">رد یا بستن درخواست</button>
			<?php endif; ?>
		</form>
		<?php endif; ?>
		<?php mm_academy_event_history( 'request', (int) $request['id'] ); ?>
	</article>
	<?php
}

add_action( 'mm_academy_settings_fields', static function () {
	$policy = mm_academy_replacement_policy();
	?>
	<h2 id="mm-replacement-settings">سیاست تعویض دستگاه</h2>
	<p>سقف آفلاین بخش اتصال اسپات‌پلیر برای صدورهای جدید اعمال می‌شود. لغو دستگاه موجود در پنل مدرس تأیید می‌شود.</p>
	<table class="form-table"><tbody>
		<tr><th scope="row">ثبت درخواست</th><td><label><input type="checkbox" name="mm_settings[replace_enabled]" value="1" <?php checked( $policy['enabled'] ); ?>> فعال</label></td></tr>
		<tr><th scope="row"><label for="mm_replace_free">تعداد دستگاه رایگان برای هر دانشجو</label></th><td><input id="mm_replace_free" name="mm_settings[replace_free]" type="number" min="0" max="99" value="<?php echo esc_attr( $policy['free'] ); ?>"></td></tr>
		<tr><th scope="row"><label for="mm_replace_days">فاصله پس از تکمیل (روز)</label></th><td><input id="mm_replace_days" name="mm_settings[replace_days]" type="number" min="0" max="3650" value="<?php echo esc_attr( $policy['days'] ); ?>"></td></tr>
		<tr><th scope="row"><label for="mm_replace_max">حداکثر دستگاه در یک درخواست</label></th><td><input id="mm_replace_max" name="mm_settings[replace_max]" type="number" min="1" max="20" value="<?php echo esc_attr( $policy['max'] ); ?>"></td></tr>
		<tr><th scope="row">پرداخت</th><td><label><input type="checkbox" name="mm_settings[replace_payment]" value="1" <?php checked( $policy['payment'] ); ?>> دریافت هزینهٔ مازاد سهمیه رایگان در ووکامرس</label></td></tr>
		<?php foreach ( array( 'irr' => 'ریال', 'usd' => 'دلار' ) as $currency => $label ) : ?>
			<tr><th scope="row"><label for="mm_replace_price_<?php echo esc_attr( $currency ); ?>">هزینه هر دستگاه · <?php echo esc_html( $label ); ?></label></th><td><input id="mm_replace_price_<?php echo esc_attr( $currency ); ?>" name="mm_settings[replace_price_<?php echo esc_attr( $currency ); ?>]" inputmode="decimal" value="<?php echo esc_attr( $policy[ 'price_' . $currency ] ); ?>"><p class="description">با فعال بودن پرداخت، مقدار خالی تعویض پولی در این ارز را می‌بندد. صفر یعنی رایگان.</p></td></tr>
		<?php endforeach; ?>
		<tr><th scope="row">هویت</th><td><label><input type="checkbox" name="mm_settings[replace_phone]" value="1" <?php checked( $policy['phone'] ); ?>> الزام شمارهٔ تأییدشدهٔ VoiceWeb Auth</label></td></tr>
		<tr><th scope="row"><label for="mm_replace_customer_message">متن اعلان دانشجو</label></th><td><textarea id="mm_replace_customer_message" name="mm_settings[replace_customer_message]" rows="3" class="large-text"><?php echo esc_textarea( $policy['customer_message'] ); ?></textarea></td></tr>
		<tr><th scope="row"><label for="mm_replace_admin_message">متن اعلان مدیر</label></th><td><textarea id="mm_replace_admin_message" name="mm_settings[replace_admin_message]" rows="3" class="large-text"><?php echo esc_textarea( $policy['admin_message'] ); ?></textarea></td></tr>
	</tbody></table>
	<?php
} );

add_filter( 'mm_academy_sanitize_settings', static function ( array $settings, array $posted ): array {
	foreach ( array( 'enabled', 'payment', 'phone' ) as $key ) { $settings[ 'replace_' . $key ] = ! empty( $posted[ 'replace_' . $key ] ); }
	$settings['replace_free'] = min( 99, max( 0, (int) ( $posted['replace_free'] ?? 1 ) ) );
	$settings['replace_days'] = min( 3650, max( 0, (int) ( $posted['replace_days'] ?? 90 ) ) );
	$settings['replace_max'] = min( 20, max( 1, (int) ( $posted['replace_max'] ?? 2 ) ) );
	foreach ( array( 'IRR', 'USD' ) as $currency ) {
		$key = 'replace_price_' . strtolower( $currency );
		$raw = is_scalar( $posted[ $key ] ?? '' ) ? (string) ( $posted[ $key ] ?? '' ) : '';
		$amount = mm_academy_minor_units( $raw, $currency );
		$settings[ $key ] = null === $amount ? '' : mm_academy_decimal( $amount, $currency );
	}
	foreach ( array( 'customer_message', 'admin_message' ) as $key ) {
		$settings[ 'replace_' . $key ] = sanitize_textarea_field( $posted[ 'replace_' . $key ] ?? '' );
	}
	return $settings;
}, 20, 2 );

function mm_academy_replacement_user_override( $user ): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_user', $user->ID ) ) { return; }
	$stored = get_user_meta( $user->ID, '_mm_replacement_policy', true );
	?>
	<h2>استثنای تعویض دستگاه آکادمی</h2>
	<p>مقدار خالی از سیاست عمومی استفاده می‌کند. صفر برای تعداد رایگان یا فاصله زمانی مجاز است.</p>
	<?php wp_nonce_field( 'mm_replace_user_' . $user->ID, 'mm_replace_user_nonce' ); ?>
	<table class="form-table"><tbody>
		<tr><th><label for="mm_replace_user_free">تعداد دستگاه رایگان</label></th><td><input id="mm_replace_user_free" name="mm_replace_user_free" type="number" min="0" max="99" value="<?php echo esc_attr( $stored['free'] ?? '' ); ?>"></td></tr>
		<tr><th><label for="mm_replace_user_days">فاصلهٔ درخواست‌ها (روز)</label></th><td><input id="mm_replace_user_days" name="mm_replace_user_days" type="number" min="0" max="3650" value="<?php echo esc_attr( $stored['days'] ?? '' ); ?>"></td></tr>
	</tbody></table>
	<?php
}
add_action( 'show_user_profile', 'mm_academy_replacement_user_override' );
add_action( 'edit_user_profile', 'mm_academy_replacement_user_override' );

function mm_academy_replacement_save_override( int $user_id ): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_user', $user_id ) || ! wp_verify_nonce( mm_academy_replacement_input( 'mm_replace_user_nonce' ), 'mm_replace_user_' . $user_id ) ) { return; }
	$policy = array();
	foreach ( array( 'free' => 99, 'days' => 3650 ) as $key => $limit ) {
		$value = mm_academy_replacement_input( 'mm_replace_user_' . $key );
		if ( preg_match( '/^\d{1,4}$/D', $value ) ) { $policy[ $key ] = min( $limit, (int) $value ); }
	}
	update_user_meta( $user_id, '_mm_replacement_policy', $policy );
}
add_action( 'personal_options_update', 'mm_academy_replacement_save_override' );
add_action( 'edit_user_profile_update', 'mm_academy_replacement_save_override' );
