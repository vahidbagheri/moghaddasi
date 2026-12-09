<?php
/** Operator education; does not store or expose SpotPlayer API credentials. */
defined( 'ABSPATH' ) || exit;

add_action( 'admin_menu', static function () {
	add_submenu_page( 'mm-academy', 'راهنمای اجرایی اسپات‌پلیر', 'راهنمای اسپات‌پلیر', 'manage_woocommerce', 'mm-academy-spot-guide', 'mm_academy_spot_guide' );
}, 35 );

function mm_academy_spot_guide(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
	$settings = mm_academy_settings();
	$has_key = ( defined( 'MM_SPOTPLAYER_API_KEY' ) && MM_SPOTPLAYER_API_KEY ) || ! empty( $settings['spot_api_key'] );
	$gateways = array(
		'IRR' => count( (array) ( $settings['gateways_irr'] ?? array() ) ),
		'USD' => count( (array) ( $settings['gateways_usd'] ?? array() ) ),
	);
	?>
	<div class="wrap mm-spot-guide" dir="rtl">
		<h1>راهنمای جامع فروش آموزش و اسپات‌پلیر</h1>
		<p class="description">این راهنما بخشی از خود پنل مدیریت است. اقدامات با توضیح پیامدها و مراحل تست آمده‌اند؛ قبل از فروش واقعی با سفارش آزمایشی بررسی کنید.</p>
		<div class="notice notice-info inline"><p><strong>وضعیت فعلی اتصال:</strong>
			کلید API <?php echo $has_key ? 'ثبت شده' : 'ثبت نشده'; ?>؛
			درگاه ریالی: <?php echo esc_html( $gateways['IRR'] ); ?> گزینه؛
			درگاه دلاری: <?php echo esc_html( $gateways['USD'] ); ?> گزینه.
			وجود تنظیمات به معنی موفقیت تست پرداخت یا صدور واقعی نیست.</p></div>
		<nav aria-label="فهرست راهنما" class="mm-guide-links">
			<a href="#mm-guide-setup">شروع کار</a>
			<a href="#mm-guide-product">پیکربندی دوره</a>
			<a href="#mm-guide-devices">دستگاه و لایسنس</a>
			<a href="#mm-guide-payment">پرداخت</a>
			<a href="#mm-guide-operations">پشتیبانی</a>
			<a href="#mm-guide-tests">تست تحویل</a>
		</nav>

		<section id="mm-guide-setup"><h2>۱. آماده‌سازی حساب مدرس در اسپات‌پلیر</h2>
			<ol>
				<li>در <a href="https://panel.spotplayer.ir/" target="_blank" rel="noopener noreferrer">پنل مدرسین اسپات‌پلیر</a> وارد حساب شوید. ساخت دوره و مدیریت فایل‌های ویدیویی در آن پنل انجام می‌شود، نه در وردپرس.</li>
				<li>یک دوره بسازید؛ برای هر سرفصل، ویدئوها و محتواهای مرتبط را در پنل مرتب کنید. ترتیب محتوا و شمارهٔ نمایشی آن مهم است.</li>
				<li>در پنل مدرس، شناسهٔ ۲۴کاراکتری دوره را بردارید. این شناسه را در ویرایش محصول ووکامرس، تب «آموزش و سرفصل‌ها»، وارد کنید.</li>
				<li>از داشبورد اسپات‌پلیر، کلید API اختصاصی همان حساب را بردارید؛ در <a href="<?php echo esc_url( admin_url( 'admin.php?page=mm-academy-settings' ) ); ?>">تنظیمات آکادمی</a> ثبت کنید. آن را در مرورگر، جاوااسکریپت یا محتوای عمومی سایت نگذارید.</li>
				<li>تنظیمات اولیهٔ واترمارک و مدت آفلاین را با سیاست آموزشی خود هماهنگ کنید. برای هر کاربر و دوره، واترمارک باید قابل‌تشخیص و در همان دوره منحصر به فرد باشد.</li>
			</ol>
			<p><strong>نکته:</strong> افزونه آکادمی، صدور و به‌روزرسانی لایسنس خودش را مدیریت می‌کند. برای همان محصول، هم‌زمان صدور خودکار افزونهٔ رسمی اسپات‌پلیر را فعال نکنید تا دو سیستم برای یک سفارش کلید صادر نکنند.</p>
		</section>

		<section id="mm-guide-product"><h2>۲. تعریف محصول، انتخاب سرفصل و نگاشت محتوا</h2>
			<ol>
				<li>از <a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=product' ) ); ?>">محصول جدید</a>، محصول ساده بسازید. تیک «فعال‌سازی فروش آموزش» را در تب اختصاصی فعال کنید؛ نیازی به یک محصول به ازای هر سرفصل نیست.</li>
				<li>برای هر سرفصل، نام، توضیح، مدت، قیمت مستقل ریالی و دلاری و شماره‌های محتوای اسپات‌پلیر را وارد کنید؛ مثلاً <code dir="ltr">0-3,7</code>. بازهٔ باز مانند <code>0-</code> به‌دلیل افزودن محتواهای آتی مجاز نیست.</li>
				<li>قیمت کامل دوره در هر ارز مستقل است؛ قیمت خالی در هر ارز به معنی فروش‌نرفتن در همان ارز است و صفر به معنی رایگان است.</li>
				<li>در صفحه محصول، کاربر یک، چند یا همهٔ سرفصل‌ها را انتخاب می‌کند. سیستم حقوق دسترسی را از سفارش‌های پرداخت‌شده محاسبه و با اسپات‌پلیر همگام می‌کند.</li>
				<li>اگر شماره یا ترتیب ویدئوهای پنل را تغییر دادید، پیش از فروش جدید و پیش از همگام‌سازی، نگاشت سرفصل‌های قبلی و لایسنس‌های صادرشده را بررسی کنید.</li>
			</ol>
		</section>

		<section id="mm-guide-bundle"><h2>مدل دوم: مجموعه چند دوره مستقل</h2><ol><li>یک محصول ساده بسازید و مدل «مجموعه چند دوره مستقل / خرید تکی و کامل» را انتخاب کنید.</li><li>قیمت ریالی و دلاری هر پارت و قیمت مستقل مجموعه کامل را تنظیم کنید. حداقل دو پارت فعال تعریف کنید؛ هر پارت یک شناسه ۲۴کاراکتری متفاوت از پنل اسپات‌پلیر دارد.</li><li>محدوده خالی به معنی کل همان دوره اسپات‌پلیر، شامل ویدیوهای آینده آن است. در صورت نیاز بازه بسته بدهید.</li><li>خریدار می‌تواند یک یا چند پارت یا کل مجموعه را در یک سفارش بخرد. پس از پرداخت برای هر پارت جدید یک کلید مستقل صادر می‌شود. کلیدهای مشترک نسخه قبلی تغییر نمی‌کنند. سهمیه و خرید دستگاه اضافه برای هر کلید مستقل است. در تکمیل مجموعه فقط دوره‌های باقی‌مانده در سفارش قرار می‌گیرند.</li><li>برای تغییر ترکیب، محصول جدید بسازید. در لغو کامل، لایسنس را در پنل اسپات‌پلیر نیز لغو کنید.</li></ol></section>
		<section id="mm-guide-devices"><h2>۳. مفهوم لایسنس، تعداد دستگاه و پرداخت فعال‌سازی اضافه</h2>
			<p><strong>برای هر خریدار در هر دوره، یک کلید اسپات‌پلیر صادر می‌کنیم.</strong> «لایسنس ویندوز» و «لایسنس لینوکس» کلیدهای جدا نیستند؛ همان کد با محدودیت سیستم‌عاملی تعریف‌شده فعال می‌شود.</p>
			<table class="widefat striped"><thead><tr><th>پارامتر API</th><th>معنا</th><th>مثال</th></tr></thead><tbody>
			<tr><td><code>p0</code></td><td>سقف مجموع دستگاه‌ها</td><td>۲ دستگاه</td></tr>
			<tr><td><code>p1</code></td><td>ویندوز</td><td>حداکثر ۲</td></tr>
			<tr><td><code>p2</code></td><td>macOS</td><td>حداکثر ۲</td></tr>
			<tr><td><code>p3</code></td><td>Ubuntu / لینوکس</td><td>حداکثر ۲</td></tr>
			<tr><td><code>p4</code></td><td>اندروید</td><td>حداکثر ۲</td></tr>
			<tr><td><code>p5</code></td><td>iOS</td><td>بر اساس پشتیبانی نسخه پلیر</td></tr>
			<tr><td><code>p6</code></td><td>WebApp</td><td>بر اساس پشتیبانی نسخه پلیر</td></tr>
			</tbody></table>
			<p>مثلاً <code dir="ltr">p0=2, p1=2, p3=2</code> یعنی در مجموع فقط دو دستگاه، با سقف حداکثر دو ویندوز یا دو اوبونتو؛ مجموع اعداد سیستم‌عامل سقف کلی را افزایش نمی‌دهد.</p>
			<p>برای فعال‌سازی دستگاه سوم، دانشجو از «آموزش‌های من» سیستم‌عامل مدنظر را انتخاب می‌کند. سایت یک فاکتور ووکامرس با قیمت مستقل همان ارز می‌سازد و دانشجو به صفحه پرداخت می‌رود. <strong>فقط رویداد تأییدشدهٔ پرداخت</strong> یک سهمیه به <code>p0</code> و همان سیستم‌عامل اضافه می‌کند و دستور ویرایش لایسنس موجود را در صف می‌گذارد.</p>
			<p>«درخواست مجدد لایسنس» فقط کلید موجود را دوباره نمایش می‌دهد یا پیگیری صدور را ثبت می‌کند. صدور کد تازه برای دورزدن سقف، خودکار انجام نمی‌شود.</p>
			<p><strong>توجه:</strong> API عمومی مستندشده، تعداد ثبت‌شدهٔ واقعی دستگاه‌ها یا حذف/ریست کردن نصب موجود را برای این افزونه ارائه نمی‌کند. رابط فقط سقف‌های مجاز را می‌گوید، نه «شما دقیقاً ۱ دستگاه مصرف کرده‌اید». بازیابی یک دستگاه قبلاً ثبت‌شده، ممکن است نیازمند مداخله در پنل اسپات‌پلیر باشد.</p>
		</section>

		<section id="mm-guide-payment"><h2>۴. درگاه‌های پرداخت و سفارش‌ها</h2>
			<ol>
				<li>در <a href="<?php echo esc_url( admin_url( 'admin.php?page=mm-academy-settings' ) ); ?>">تنظیمات آکادمی</a> برای هر ارز، درگاهی را انتخاب کنید که واقعاً ریال یا دلار دریافت می‌کند. ظاهر چندارزی به‌تنهایی درگاه دلاری ایجاد نمی‌کند.</li>
				<li>مبلغ درخواست دستگاه اضافه در تب دوره و در بخش «سیاست لایسنس» تنظیم می‌شود. هیچ قیمت از سمت مرورگر پذیرفته نمی‌شود.</li>
				<li>فاکتور دستگاه اضافه در سفارش‌های عادی ووکامرس دیده می‌شود؛ نوع سفارش و سیستم‌عامل در جزئیات ثبت می‌شوند.</li>
				<li>پس از پرداخت واقعی، وضعیت سفارش از طریق درگاه به «در حال انجام» یا «تکمیل‌شده» تغییر می‌کند؛ پردازش همگام‌سازی در صف انجام می‌شود.</li>
				<li>پرداخت ناموفق یا سفارش در انتظار پرداخت هیچ سهمیه‌ای اضافه نمی‌کند. چندبار رسیدن پیام بانک هم سهمیه را چندبار افزایش نمی‌دهد.</li>
			</ol>
		</section>

		<section id="mm-guide-operations"><h2>۵. پشتیبانی، خطای صدور و بازپرداخت</h2>
			<p>در <a href="<?php echo esc_url( admin_url( 'admin.php?page=mm-academy-access' ) ); ?>">ووکامرس ← دسترسی آموزش‌ها</a> وضعیت فعال‌سازی، آخرین خطا، تلاش مجدد و پیوند امن کلید موجود مشخص است.</p>
			<ul>
				<li><strong>needs_configuration:</strong> کلید API، شناسه دوره یا شماره محتوای واقعی کامل نشده است.</li>
				<li><strong>pending / syncing:</strong> همگام‌سازی در صف یا در حال اجراست. اگر صف پردازش WordPress Cron متوقف است، ابتدا آن را بررسی کنید.</li>
				<li><strong>needs_review:</strong> پاسخ ایجاد لایسنس نامطمئن بوده؛ قبل از هر تلاش ساخت مجدد، پنل اسپات‌پلیر را بررسی و در صورت ساخت، همان کلید را پیوند دهید.</li>
				<li><strong>revocation_required:</strong> حق دسترسی در سایت لغو شده ولی لغو کامل در پنل اسپات‌پلیر باید جداگانه بررسی و ثبت شود.</li>
			</ul>
			<p>بازپرداخت یک دستگاه اضافه باعث درخواست کاهش سهمیه می‌شود. چون دستگاه قبلاً فعال‌شده ممکن است تا همگام‌سازی یا پایان بازهٔ آفلاین فعال بماند، لغو را از پنل مدرس کنترل کنید. بازپرداخت جزئی برای بررسی دستی علامت‌گذاری می‌شود.</p>
		</section>

		<section id="mm-guide-tests"><h2>۶. چک‌لیست تست قبل از فروش</h2>
			<ol>
				<li>در یک سایت staging، برای دوره نمونه شناسه و شماره‌های واقعی اسپات‌پلیر را وارد کنید.</li>
				<li>کلید API تست و حالت لایسنس تستی را فعال و با یک سفارش آزمایشی بررسی کنید؛ برای فروش واقعی حالت تست را خاموش کنید.</li>
				<li>خرید یک سرفصل و سپس خرید بخش دیگر را بررسی کنید؛ هر دو باید زیر همان کلید محدودشده در اسپات‌پلیر باشند.</li>
				<li>دو دستگاه از سیستم‌عامل‌های مجاز را فعال و محدودیت سوم را عملاً امتحان کنید.</li>
				<li>قیمت دستگاه اضافه در ریال و دلار و درگاه متناظر را تست کنید؛ سفارش پرداخت‌نشده سهمیه جدید ندهد.</li>
				<li>بعد از پرداخت واقعی آزمون، تغییر <code>p0</code> و پلتفرم هدف را در پنل اسپات‌پلیر تأیید کنید.</li>
				<li>تست درخواست مجدد، بسته‌بودن کلید برای کاربر دیگر، تکرار webhook، بازپرداخت و خطای قطع API را انجام دهید.</li>
				<li>در پایان، متن‌ها و قیمت‌های نمایشی را با اطلاعات قطعی کارفرما جایگزین کنید.</li>
			</ol>
		</section>
		<p><strong>منابع رسمی:</strong>
			<a target="_blank" rel="noopener noreferrer" href="https://spotplayer.ir/help/api">API اسپات‌پلیر</a>،
			<a target="_blank" rel="noopener noreferrer" href="https://spotplayer.ir/help/license">دستگاه‌ها و لایسنس‌ها</a>،
			<a target="_blank" rel="noopener noreferrer" href="https://spotplayer.ir/help/wordpress">اتصال وردپرس</a>.
		</p>
	</div>
	<style>
	.mm-spot-guide{max-width:1100px;line-height:2;color:#25333a}
	.mm-spot-guide section{padding:18px 22px;background:#fff;border:1px solid #e0e5e9;border-radius:12px;margin:18px 0}
	.mm-spot-guide h2{color:#184b45;border-bottom:1px solid #edf2f2;padding-bottom:8px}
	.mm-guide-links{display:flex;flex-wrap:wrap;gap:12px}
	.mm-guide-links a{padding:7px 12px;border:1px solid #cfddd9;border-radius:7px;background:#fff}
	.mm-spot-guide li{padding:4px 0}
	</style>
	<?php
}

add_action( 'mm_academy_admin_dashboard', static function () {
	echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=mm-academy-spot-guide' ) ) . '">راهنمای قدم‌به‌قدم راه‌اندازی اسپات‌پلیر و فروش</a></p>';
} );

/** Admin order panel works with legacy orders and HPOS. */
function mm_academy_order_admin_box( $object ): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
	$order = $object instanceof WC_Order ? $object : wc_get_order( $object->ID ?? 0 );
	if ( ! $order ) { return; }
	$upgrade = $order->get_meta( '_mm_activation_upgrade', true );
	echo '<div dir="rtl" style="line-height:1.9"><p><strong>وضعیت پرداخت:</strong> ' . esc_html( $order->is_paid() ? 'تأییدشده' : $order->get_status() ) . '</p>';
	if ( is_array( $upgrade ) && ! empty( $upgrade['course_id'] ) ) {
		$p = mm_academy_platforms();
		echo '<p><strong>نوع سفارش:</strong> خرید فعال‌سازی اضافه</p><p><strong>دوره:</strong> ' . esc_html( get_the_title( (int) $upgrade['course_id'] ) ) . '</p>';
		echo '<p><strong>سیستم‌عامل:</strong> ' . esc_html( $p[$upgrade['platform']] ?? $upgrade['platform'] ) . '</p>';
		echo '<p><strong>مبلغ سفارش:</strong> ' . wp_kses_post( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ) . '</p>';
	} else {
		$course_found = false;
		foreach ( $order->get_items() as $item ) {
			$p = $item->get_meta( '_mm_purchase', true );
			if ( ! is_array( $p ) || empty( $p['course_id'] ) ) { continue; }
			$course_found = true;
			echo '<p><strong>دوره:</strong> ' . esc_html( get_the_title( (int) $p['course_id'] ) ) . '</p><p><strong>' . ( ( $p['delivery_mode'] ?? '' ) === 'bundle' ? 'دوره‌های مجموعه:' : 'سرفصل‌ها:' ) . '</strong></p><ul>';
			foreach ( (array) ( $p['sections'] ?? array() ) as $section ) { echo '<li>' . esc_html( $section['title'] ?? '' ) . '</li>'; }
			echo '</ul>';
		}
		if ( ! $course_found ) { echo '<p>این سفارش خرید آموزشی ندارد.</p>'; }
	}
	echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=mm-academy-access' ) ) . '">مشاهدهٔ وضعیت لایسنس‌ها</a></p></div>';
}
add_action( 'add_meta_boxes', static function () {
	add_meta_box( 'mm_academy_order_access', 'لایسنس و محتوای آموزشی', 'mm_academy_order_admin_box', 'shop_order', 'side', 'default' );
} );
add_action( 'add_meta_boxes_woocommerce_page_wc-orders', static function () {
	add_meta_box( 'mm_academy_order_access', 'لایسنس و محتوای آموزشی', 'mm_academy_order_admin_box', 'woocommerce_page_wc-orders', 'side', 'default' );
} );


/** Label academy purchases in BOTH HPOS and legacy order lists without removing existing columns. */
function mm_academy_admin_order_kind( $order ): void {
    if ( ! $order instanceof WC_Order ) { echo '—'; return; }
    $upgrade = $order->get_meta( '_mm_activation_upgrade', true );
    if ( is_array( $upgrade ) && ! empty( $upgrade['course_id'] ) ) {
        $names = mm_academy_platforms();
        echo '<strong>دستگاه اضافه</strong><small style="display:block">' . esc_html( $names[$upgrade['platform']] ?? $upgrade['platform'] ?? '' ) . '</small>';
        echo '<small>' . esc_html( $order->is_paid() ? 'پرداخت تأییدشده' : 'در انتظار پرداخت' ) . '</small>';
        return;
    }
    $found = array();
    foreach ( $order->get_items() as $item ) {
        $purchase = $item->get_meta( '_mm_purchase', true );
        if ( is_array( $purchase ) && ! empty( $purchase['course_id'] ) ) {
            $found[] = get_the_title( (int) $purchase['course_id'] );
        }
    }
    if ( ! $found ) { echo '—'; return; }
    echo '<strong>دورهٔ آموزشی</strong><small style="display:block">' . esc_html( implode( '، ', array_unique( $found ) ) ) . '</small>';
}
add_filter( 'manage_woocommerce_page_wc-orders_columns', static function ( $columns ) {
    $columns['mm_academy_order_kind'] = 'آموزش / لایسنس';
    return $columns;
}, 90 );
add_action( 'manage_woocommerce_page_wc-orders_custom_column', static function ( $column, $order ) {
    if ( $column === 'mm_academy_order_kind' ) { mm_academy_admin_order_kind( $order ); }
}, 10, 2 );
add_filter( 'manage_edit-shop_order_columns', static function ( $columns ) {
    $columns['mm_academy_order_kind'] = 'آموزش / لایسنس';
    return $columns;
}, 90 );
add_action( 'manage_shop_order_posts_custom_column', static function ( $column, $order_id ) {
    if ( $column === 'mm_academy_order_kind' ) { mm_academy_admin_order_kind( wc_get_order( $order_id ) ); }
}, 10, 2 );
