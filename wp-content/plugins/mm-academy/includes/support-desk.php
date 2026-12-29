<?php
/** Student support desk. All mutations stay with the existing admin-post handlers. */
defined( 'ABSPATH' ) || exit;

function mm_academy_desk_archives(): array {
	$pages = array(
		'spot'        => 'گزارش کلی اسپات‌پلیر',
		'history'     => 'تاریخچهٔ عملیات',
		'support'     => 'همهٔ درخواست‌های لایسنس',
		'access'      => 'همهٔ لایسنس‌ها',
		'replacements' => 'همهٔ تعویض‌ها',
		'activations' => 'همهٔ خریدهای ظرفیت',
	);
	if ( mm_academy_switch_operator( wp_get_current_user() ) ) {
		$pages['customers'] = 'سوابق ورود پشتیبانی';
	}
	return $pages;
}

// Keep registered hooks until WordPress has authorized deep links and dispatched the screen.
add_action( 'admin_head', static function () {
	global $submenu, $plugin_page, $submenu_file;
	if ( empty( $submenu['mm-academy'] ) ) { return; }
	$archives = array_keys( mm_academy_desk_archives() );
	$archives[] = 'customers';
	foreach ( array_unique( $archives ) as $slug ) {
		remove_submenu_page( 'mm-academy', 'mm-academy-' . $slug );
		if ( ( $plugin_page ?? '' ) === 'mm-academy-' . $slug ) { $submenu_file = 'mm-academy'; }
	}
	foreach ( $submenu['mm-academy'] as $index => $item ) {
		if ( $item[2] === 'mm-academy' ) { $submenu['mm-academy'][ $index ][0] = 'پشتیبانی دانشجویان'; }
	}
} );

add_action( 'admin_enqueue_scripts', static function ( $hook ) {
	if ( $hook === 'toplevel_page_mm-academy' || str_ends_with( $hook, '_page_mm-academy-access' ) ) {
		wp_enqueue_style( 'mm-license-admin', MM_ACADEMY_URL . 'assets/license-admin.css', array( 'dashicons' ), MM_ACADEMY_VERSION );
	}
	if ( $hook !== 'toplevel_page_mm-academy' ) { return; }
	wp_enqueue_style( 'mm-support-desk', MM_ACADEMY_URL . 'assets/support-desk.css', array( 'dashicons' ), MM_ACADEMY_VERSION );
	wp_enqueue_script( 'mm-support-desk', MM_ACADEMY_URL . 'assets/support-desk.js', array(), MM_ACADEMY_VERSION, true );
	$font = '/assets/fonts/dana/DanaFaNum-';
	foreach ( array( 'Regular' => 400, 'Medium' => 500, 'Bold' => 700 ) as $face => $weight ) {
		$file = $font . $face . '.woff2';
		if ( is_file( get_template_directory() . $file ) ) {
			wp_add_inline_style( 'mm-support-desk', '@font-face{font-family:MMDesk;src:url("' . esc_url_raw( get_template_directory_uri() . $file ) . '") format("woff2");font-weight:' . $weight . ';font-display:swap}' );
		}
	}
} );

function mm_academy_desk_ready(): bool {
	return mm_academy_operations_ready() && mm_academy_support_ready()
		&& get_option( 'mm_academy_access_schema' ) === '4' && get_option( 'mm_academy_activation_schema' ) === '3';
}

function mm_academy_desk_filters(): array {
	return array(
		'all'       => 'همهٔ دانشجویان',
		'tickets'   => 'درخواست لایسنس',
		'attention' => 'لایسنس نیازمند اقدام',
		'devices'   => 'تعویض دستگاه',
		'capacity'  => 'پیگیری ظرفیت',
		'active'    => 'لایسنس فعال',
	);
}

function mm_academy_desk_sections(): array {
	$sections = array(
		'licenses' => 'دوره‌ها و لایسنس‌ها',
		'tickets'  => 'درخواست‌های لایسنس',
		'devices'  => 'تعویض دستگاه',
		'capacity' => 'ظرفیت اضافه',
	);
	if ( current_user_can( 'edit_shop_orders' ) ) { $sections['orders'] = 'سفارش‌ها'; }
	return $sections;
}

/** Only accept navigation fields. Never send a submitted URL, code or nonce to the redirect. */
function mm_academy_desk_context( array $args ): array {
	$get = static fn( $key ) => is_string( $args[ $key ] ?? null ) ? sanitize_text_field( $args[ $key ] ) : '';
	$filter = $get( 'filter' );
	return array(
		'q'       => wp_html_excerpt( $get( 'q' ), 120, '' ),
		'filter'  => isset( mm_academy_desk_filters()[ $filter ] ) ? $filter : 'all',
		'paged'   => max( 1, min( 100000, absint( $get( 'paged' ) ) ) ),
		'student' => absint( $get( 'student' ) ),
		'section' => isset( mm_academy_desk_sections()[ $get( 'section' ) ] ) ? $get( 'section' ) : 'licenses',
		'part'    => max( 1, min( 100000, absint( $get( 'part' ) ) ) ),
	);
}

function mm_academy_desk_url( array $args = array() ): string {
	$defaults = array( 'filter' => 'all', 'paged' => 1, 'q' => '', 'part' => 1, 'student' => 0 );
	$args = array_diff_assoc( $args, $defaults );
	if ( empty( $args['student'] ) ) { unset( $args['section'], $args['part'] ); }
	return add_query_arg( array( 'page' => 'mm-academy' ) + array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) );
}

function mm_academy_desk_return( string $section, int $record = 0, string $result = '' ): void {
	$ref = wp_get_referer();
	if ( ! $ref ) { return; }
	parse_str( (string) wp_parse_url( $ref, PHP_URL_QUERY ), $query );
	if ( ( $query['page'] ?? '' ) !== 'mm-academy' ) { return; }
	$context = mm_academy_desk_context( $query );
	if ( ! $context['student'] || $section !== $context['section'] ) { return; }
	$context['saved'] = 1;
	$fields = array( 'licenses' => 'license_id', 'tickets' => 'ticket_id', 'devices' => 'request_id' );
	if ( isset( $fields[ $section ] ) ) {
		$context['record'] = $record ?: absint( mm_academy_replacement_input( $fields[ $section ] ) );
	}
	if ( $result ) { $context['result'] = $result; }
	wp_safe_redirect( mm_academy_desk_url( $context ) . '#mm-student-' . $context['student'] );
	exit;
}

function mm_academy_desk_badge( string $text, string $tone = 'neutral' ): string {
	return '<span class="mm-badge mm-badge-' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span>';
}

function mm_academy_desk_license_link( int $student, int $license ): string {
	$ctx = mm_academy_desk_context( wp_unslash( $_GET ) );
	if ( ! $license || $ctx['student'] !== $student ) { return ''; }
	$url = mm_academy_desk_url( array( 'section' => 'licenses', 'part' => 1, 'record' => $license ) + $ctx );
	return '<a data-mm-open href="' . esc_url( $url . '#mm-student-' . $student ) . '">بررسی لایسنس #' . $license . '</a>';
}

function mm_academy_desk_navigation( array $args, int $page, int $pages, bool $detail = false ): void {
	if ( $pages <= 1 && $page === 1 ) { return; }
	$key = $detail ? 'part' : 'paged';
	echo '<nav class="mm-pages" aria-label="' . ( $detail ? 'صفحه‌های پرونده' : 'صفحه‌های دانشجویان' ) . '">';
	foreach ( array( -1 => 'قبلی', 0 => '', 1 => 'بعدی' ) as $diff => $label ) {
		if ( ! $diff ) {
			echo '<span>صفحهٔ ' . esc_html( number_format_i18n( $page ) ) . ' از ' . esc_html( number_format_i18n( max( 1, $pages ) ) ) . '</span>';
			continue;
		}
		$target = $page + $diff;
		if ( $target > 0 && $target <= $pages ) {
			$url = mm_academy_desk_url( array( $key => $target ) + $args );
			echo '<a ' . ( $detail ? 'data-mm-open ' : '' ) . 'href="' . esc_url( $url . ( $detail ? '#mm-student-' . $args['student'] : '' ) ) . '">' . esc_html( $label ) . '</a>';
		}
	}
	echo '</nav>';
}

// A normal GET URL works without JS. Inline requests load just the permitted student's records.
add_action( 'load-toplevel_page_mm-academy', static function () {
	if ( ( $_SERVER['HTTP_X_MM_DESK'] ?? '' ) !== 'student' ) { return; }
	nocache_headers();
	if ( ! current_user_can( 'manage_woocommerce' ) || ! mm_academy_desk_ready() ) {
		status_header( 403 );
		exit;
	}
	$ctx = mm_academy_desk_context( wp_unslash( $_GET ) );
	$selected = $ctx['student'] ? mm_academy_desk_query( '', 'all', 1, 1, $ctx['student'] ) : array();
	if ( empty( $selected['rows'] ) ) {
		status_header( 404 );
		exit;
	}
	require_once __DIR__ . '/support-desk-detail.php';
	header( 'Content-Type: text/html; charset=UTF-8' );
	mm_academy_desk_detail( $ctx, $selected['rows'][0] );
	exit;
} );

function mm_academy_desk_page(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
	require_once __DIR__ . '/support-desk-detail.php';

	$ctx = mm_academy_desk_context( wp_unslash( $_GET ) );
	$list = array_intersect_key( $ctx, array_flip( array( 'q', 'filter', 'paged' ) ) );
	$ready = mm_academy_desk_ready();
	$limit = 20;
	?>
	<div class="wrap mm-desk" dir="rtl" data-mm-desk data-list="<?php echo esc_url( mm_academy_desk_url( $list ) ); ?>">
		<header class="mm-desk-head">
			<h1>پشتیبانی دانشجویان</h1>
			<div class="mm-tools">
				<a href="https://panel.spotplayer.ir/" target="_blank" rel="noopener noreferrer">پنل اسپات‌پلیر <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
				<details class="mm-reports"><summary><span class="dashicons dashicons-backup" aria-hidden="true"></span> گزارش‌ها و بایگانی</summary>
					<nav aria-label="گزارش‌ها و بایگانی">
						<?php foreach ( mm_academy_desk_archives() as $slug => $name ) : ?>
							<a href="<?php echo esc_url( mm_academy_spot_url( $slug ) ); ?>"><?php echo esc_html( $name ); ?></a>
						<?php endforeach; ?>
						<?php if ( current_user_can( 'edit_shop_orders' ) ) :
							$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(); ?>
							<a href="<?php echo esc_url( admin_url( $hpos ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order' ) ); ?>">سفارش‌های ووکامرس</a>
						<?php endif; ?>
					</nav>
				</details>
			</div>
		</header>
		<hr class="wp-header-end">
		<?php if ( ! $ready ) : ?>
			<p role="alert">جدول‌های آکادمی آماده نیستند. وضعیت ارتقای پایگاه داده را بررسی کنید.</p>
		</div>
		<?php return; endif;
		$data = mm_academy_desk_query( $ctx['q'], $ctx['filter'], $ctx['paged'], $limit );
		if ( ! empty( $data['error'] ) ) {
			echo '<p role="alert">خواندن اطلاعات دانشجویان ممکن نشد. صفحه را دوباره بارگذاری کنید.</p></div>';
			return;
		}
		$pinned = false;
		if ( $ctx['student'] && ! in_array( $ctx['student'], array_map( 'intval', array_column( $data['rows'], 'user_id' ) ), true ) ) {
			$selected = mm_academy_desk_query( '', 'all', 1, 1, $ctx['student'] );
			if ( $selected['rows'] ) {
				array_unshift( $data['rows'], $selected['rows'][0] );
				$pinned = true;
			} else { echo '<p role="alert">پروندهٔ انتخاب‌شده در دسترس نیست.</p>'; }
		}
		?>
		<div class="mm-desk-surface">
			<form class="mm-desk-search" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" role="search">
				<input type="hidden" name="page" value="mm-academy">
				<input type="hidden" name="filter" value="<?php echo esc_attr( $ctx['filter'] ); ?>">
				<label>
					<span class="dashicons dashicons-search" aria-hidden="true"></span>
					<span class="screen-reader-text">جست‌وجوی دانشجو، دوره، سفارش یا شناسهٔ لایسنس</span>
					<input type="search" dir="auto" name="q" maxlength="120" value="<?php echo esc_attr( $ctx['q'] ); ?>" placeholder="نام، موبایل، ایمیل، دوره، شماره سفارش یا شناسهٔ لایسنس">
				</label>
				<button type="submit" class="button button-primary">جست‌وجو</button>
				<?php if ( $ctx['q'] !== '' || 'all' !== $ctx['filter'] ) : ?><a href="<?php echo esc_url( mm_academy_desk_url() ); ?>">پاک کردن فیلترها</a><?php endif; ?>
			</form>
			<nav class="mm-queues" aria-label="فیلتر دانشجویان">
				<?php foreach ( mm_academy_desk_filters() as $key => $label ) : ?>
					<a href="<?php echo esc_url( mm_academy_desk_url( array( 'filter' => $key, 'q' => $ctx['q'] ) ) ); ?>" <?php if ( $key === $ctx['filter'] ) { echo 'aria-current="page"'; } ?>>
						<?php echo esc_html( $label ); ?> <span><?php echo esc_html( number_format_i18n( $data['counts'][ $key ] ) ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>
			<table class="mm-students" aria-label="دانشجویان و وضعیت پشتیبانی">
				<thead><tr><th scope="col">دانشجو و تماس</th><th scope="col">دوره‌های دارای دسترسی</th><th scope="col">لایسنس‌ها</th><th scope="col">درخواست‌های باز</th><th scope="col">آخرین فعالیت</th><th scope="col">عملیات</th></tr></thead>
				<?php foreach ( $data['rows'] as $row ) {
					mm_academy_desk_row( $row, $ctx, $list, $pinned && $ctx['student'] === (int) $row['user_id'] );
				} ?>
				<?php if ( ! $data['rows'] ) : ?>
					<tbody><tr><td class="mm-empty" colspan="6">
						<span class="dashicons dashicons-groups" aria-hidden="true"></span>
						<?php if ( $ctx['q'] !== '' || 'all' !== $ctx['filter'] || $ctx['paged'] > 1 ) : ?>
							<strong>دانشجویی با این مشخصات پیدا نشد</strong>
							<a href="<?php echo esc_url( mm_academy_desk_url() ); ?>">مشاهدهٔ همهٔ دانشجویان</a>
						<?php else : ?>
							<strong>هنوز پرونده‌ای برای نمایش نیست</strong>
							<p>با ثبت <?php echo mm_academy_switch_operator( wp_get_current_user() ) ? 'اولین دانشجو' : 'اولین دسترسی آموزشی یا درخواست'; ?>، اطلاعات پشتیبانی در این جدول نمایش داده می‌شود.</p>
						<?php endif; ?>
					</td></tr></tbody>
				<?php endif; ?>
			</table>
			<footer class="mm-desk-footer">
				<span><?php echo esc_html( number_format_i18n( $data['total'] ) ); ?> دانشجو</span>
				<?php mm_academy_desk_navigation( $list, $ctx['paged'], (int) ceil( $data['total'] / $limit ) ); ?>
			</footer>
		</div>
		<span class="screen-reader-text" role="status" data-mm-status></span>
	</div>
	<?php
}

function mm_academy_desk_row( array $row, array $ctx, array $list, bool $pinned ): void {
	$id       = (int) $row['user_id'];
	$user     = get_userdata( $id );
	$name     = $user ? ( $user->display_name ?: $user->user_login ) : 'حساب حذف‌شده';
	$verified = $user ? (string) get_user_meta( $id, '_voiceweb_verified_phone', true ) : '';
	$phone    = $verified ?: ( $user ? (string) get_user_meta( $id, 'billing_phone', true ) : '' );
	$open     = $ctx['student'] === $id;
	$link     = static fn( $section ) => mm_academy_desk_url( $list + array( 'student' => $id, 'section' => $section ) ) . '#mm-student-' . $id;
	$default = match ( $ctx['filter'] ) {
		'tickets', 'devices', 'capacity' => $ctx['filter'],
		'attention', 'active' => 'licenses',
		default => match ( true ) {
			$row['tickets'] > 0 => 'tickets',
			$row['attention'] + $row['missing'] > 0 => 'licenses',
			$row['devices'] > 0 => 'devices',
			$row['capacity'] > 0 => 'capacity',
			default => 'licenses',
		},
	};
	?>
	<tbody id="mm-student-<?php echo $id; ?>" class="mm-student<?php echo $open ? ' is-open' : ''; ?>" <?php if ( $pinned ) { echo 'data-mm-pinned'; } ?>>
		<tr class="mm-summary">
			<th scope="row">
				<a data-mm-open class="mm-name" href="<?php echo esc_url( $link( $default ) ); ?>"><?php echo esc_html( $name ); ?></a>
				<bdi class="mm-id">#<?php echo $id; ?></bdi>
				<?php if ( $phone ) : ?><small><bdi dir="ltr" data-mm-copy="شماره موبایل"><?php echo esc_html( $phone ); ?></bdi>
					<?php if ( $verified ) : ?><span class="dashicons dashicons-yes-alt" role="img" aria-label="موبایل تأییدشده" title="موبایل تأییدشده"></span><?php else : ?> <span>صورتحساب</span><?php endif; ?>
				</small><?php endif; ?>
				<?php if ( $user && $user->user_email ) : ?><small><bdi dir="ltr"><?php echo esc_html( $user->user_email ); ?></bdi></small><?php endif; ?>
			</th>
			<td data-label="دوره‌ها">
				<a class="mm-titles" data-mm-open href="<?php echo esc_url( $link( 'licenses' ) ); ?>">
					<?php foreach ( $row['titles'] as $title ) : ?><span><?php echo esc_html( $title ); ?></span><?php endforeach; ?>
					<?php if ( ! $row['courses'] ) : ?>بدون دسترسی فعال<?php elseif ( $row['courses'] > count( $row['titles'] ) ) : ?>
						<small>و <?php echo esc_html( number_format_i18n( $row['courses'] - count( $row['titles'] ) ) ); ?> دورهٔ دیگر</small>
					<?php endif; ?>
				</a>
			</td>
			<td data-label="لایسنس">
				<a class="mm-badges" data-mm-open href="<?php echo esc_url( $link( 'licenses' ) ); ?>">
					<?php
					if ( $row['active'] ) { echo mm_academy_desk_badge( number_format_i18n( $row['active'] ) . ' فعال', 'green' ); }
					if ( $row['attention'] ) { echo mm_academy_desk_badge( number_format_i18n( $row['attention'] ) . ' نیازمند اقدام', 'amber' ); }
					foreach ( array( 'pending' => 'در حال پردازش', 'revoked' => 'باطل‌شده', 'inactive' => 'غیرفعال' ) as $key => $label ) {
						if ( $row[ $key ] ) { echo mm_academy_desk_badge( number_format_i18n( $row[ $key ] ) . ' ' . $label ); }
					}
					if ( $row['missing'] ) { echo mm_academy_desk_badge( number_format_i18n( $row['missing'] ) . ' بدون لایسنس', 'amber' ); }
					if ( ! $row['licenses'] && ! $row['missing'] ) { echo '—'; }
					?>
				</a>
			</td>
			<td data-label="درخواست باز">
				<div class="mm-badges">
					<?php foreach ( array( 'tickets' => 'لایسنس', 'devices' => 'تعویض', 'capacity' => 'ظرفیت' ) as $key => $label ) :
						if ( ! $row[ $key ] ) { continue; } ?>
						<a data-mm-open href="<?php echo esc_url( $link( $key ) ); ?>"><?php echo mm_academy_desk_badge( number_format_i18n( $row[ $key ] ) . ' ' . $label, 'blue' ); ?></a>
					<?php endforeach; ?>
					<?php if ( ! $row['tickets'] && ! $row['devices'] && ! $row['capacity'] ) { echo '—'; } ?>
				</div>
			</td>
			<td data-label="آخرین فعالیت">
				<?php if ( $row['updated_at'] ) : ?>
					<bdi><?php echo esc_html( get_date_from_gmt( $row['updated_at'], 'Y/m/d' ) ); ?></bdi>
					<small><?php echo esc_html( get_date_from_gmt( $row['updated_at'], 'H:i' ) ); ?></small>
				<?php else : ?>—<?php endif; ?>
			</td>
			<td class="mm-ops">
				<a data-mm-toggle data-open-url="<?php echo esc_url( $link( $default ) ); ?>" href="<?php echo esc_url( $open ? mm_academy_desk_url( $list ) : $link( $default ) ); ?>" aria-controls="mm-case-<?php echo $id; ?>" aria-expanded="<?php echo $open ? 'true' : 'false'; ?>">
					<span><?php echo $open ? 'بستن' : 'بررسی'; ?></span><span aria-hidden="true" class="dashicons dashicons-arrow-down-alt2"></span>
				</a>
			</td>
		</tr>
		<tr class="mm-case" id="mm-case-<?php echo $id; ?>" <?php echo $open ? '' : 'hidden'; ?>>
			<td colspan="6"><?php if ( $open ) { mm_academy_desk_detail( $ctx, $row, $pinned ); } ?></td>
		</tr>
	</tbody>
	<?php
}
