<?php
/** Render only the selected student's records, scoped to a single workflow. */
defined( 'ABSPATH' ) || exit;

function mm_academy_desk_detail( array $ctx, array $row, bool $pinned = false ): void {
	$id = (int) $row['user_id'];
	if ( ! $id || $id !== $ctx['student'] || ! current_user_can( 'manage_woocommerce' ) ) { return; }
	$user = get_userdata( $id );
	$sections = mm_academy_desk_sections();
	$section = $ctx['section'];
	$limit = 8;
	$page = $ctx['part'];
	?>
	<section class="mm-detail" aria-label="پروندهٔ دانشجو" tabindex="-1" data-mm-detail="<?php echo $id; ?>">
		<?php if ( mm_academy_spot_arg( 'saved' ) === '1' ) : ?>
			<p class="mm-flash" role="status"><?php echo 'licenses' === $section ? esc_html( mm_academy_license_success( mm_academy_spot_arg( 'result' ) ) ) : 'وضعیت درخواست ذخیره شد.'; ?></p>
		<?php endif; ?>
		<?php if ( $pinned ) : ?><p>این پرونده خارج از نتایج فعلی است. برای بازگشت به فهرست، پرونده را ببندید.</p><?php endif; ?>
		<div class="mm-profile">
			<strong><?php echo esc_html( $user ? $user->display_name : 'حساب حذف‌شده' ); ?></strong>
			<?php if ( $user ) : ?>
				<bdi dir="ltr"><?php echo esc_html( $user->user_login ); ?></bdi>
				<?php if ( current_user_can( 'edit_user', $id ) ) : ?>
					<a href="<?php echo esc_url( get_edit_user_link( $id ) ); ?>">پروفایل و سهمیهٔ تعویض</a>
				<?php endif; ?>
				<?php echo mm_academy_switch_link( $id, 'desk', $id ); ?>
			<?php endif; ?>
		</div>
		<nav class="mm-case-nav" aria-label="بخش‌های پرونده">
			<?php foreach ( $sections as $slug => $label ) :
				$url = mm_academy_desk_url( array( 'section' => $slug, 'part' => 1 ) + $ctx ) . '#mm-student-' . $id; ?>
				<a data-mm-open href="<?php echo esc_url( $url ); ?>" <?php if ( $slug === $section ) { echo 'aria-current="page"'; } ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
		if ( $section === 'orders' ) {
			$pages = mm_academy_desk_orders( $id, $page, $limit );
		} else {
			$pages = mm_academy_desk_records( $id, $section, $page, $limit );
		}
		mm_academy_desk_navigation( $ctx, $page, $pages, true );
		?>
	</section>
	<?php
}

function mm_academy_desk_orders( int $student, int $page, int $limit ): int {
	if ( ! current_user_can( 'edit_shop_orders' ) ) { return 0; }
	$result = wc_get_orders( array(
		'customer_id' => $student, 'type' => 'shop_order', 'paginate' => true,
		'limit' => $limit, 'paged' => $page, 'orderby' => 'date', 'order' => 'DESC',
	) );
	if ( ! $result->orders ) { echo '<p class="mm-no-record">سفارشی در این صفحه نیست.</p>'; }
	foreach ( $result->orders as $order ) {
		if ( (int) $order->get_customer_id() !== $student ) { continue; }
		$date = $order->get_date_created();
		?>
		<div class="mm-order">
			<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">سفارش #<?php echo esc_html( $order->get_order_number() ); ?></a>
			<span><?php mm_academy_admin_order_kind( $order ); ?></span>
			<span><?php echo esc_html( $date ? wc_format_datetime( $date ) : '—' ); ?></span>
			<span><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></span>
			<?php echo mm_academy_desk_badge( wc_get_order_status_name( $order->get_status() ), $order->is_paid() ? 'green' : 'neutral' ); ?>
		</div>
		<?php
	}
	return (int) $result->max_num_pages;
}

/** Include entitlements waiting for a license. Different bundle parts never share a join. */
function mm_academy_desk_records( int $student, string $section, int &$page, int $limit ): int {
	global $wpdb;
	$prefix = $wpdb->prefix;
	$states = array();
	switch ( $section ) {
		case 'licenses':
			$source = $wpdb->prepare(
				"FROM (
					SELECT course_id,license_scope FROM {$prefix}mm_licenses WHERE user_id=%d
					UNION SELECT course_id,license_scope FROM {$prefix}mm_entitlements WHERE user_id=%d
				) x LEFT JOIN {$prefix}mm_licenses l ON l.course_id=x.course_id AND l.license_scope=x.license_scope AND l.user_id=%d",
				$student, $student, $student
			);
			$fields = 'l.id,l.user_id,x.course_id,x.license_scope,l.remote_id,l.state,l.last_error,l.policy_snapshot,l.updated_at';
			if ( mm_academy_license_history_ready() ) { $fields .= ',l.revoked_history'; }
			$order = 'l.id IS NULL DESC, ' . mm_academy_license_attention_sql() . ' DESC, l.updated_at DESC, l.id DESC, x.course_id DESC, x.license_scope';
			break;
		case 'tickets':
			$source = $wpdb->prepare( "FROM {$prefix}mm_license_support WHERE user_id=%d", $student );
			$fields = '*';
			$order = "state IN ('new','reviewing') DESC, id DESC";
			$states = mm_academy_support_states();
			break;
		case 'devices':
			$source = $wpdb->prepare(
				"FROM {$prefix}mm_device_replacements d LEFT JOIN {$prefix}mm_licenses l ON l.id=d.license_id AND d.user_id=l.user_id WHERE d.user_id=%d", $student
			);
			$fields = 'd.*, l.course_id, l.license_scope';
			$order = "d.state NOT IN ('completed','rejected') DESC, d.id DESC";
			$states = mm_academy_replacement_states();
			break;
		case 'capacity':
			$source = $wpdb->prepare( "FROM {$prefix}mm_activation_requests WHERE user_id=%d", $student );
			$fields = '*';
			$order = "state IN ('pending','reserved','creating','refund_review') DESC, id DESC";
			$states = array(
				'reserved' => 'رزرو', 'creating' => 'ساخت فاکتور', 'pending' => 'منتظر پرداخت',
				'paid' => 'پرداخت‌شده', 'refund_review' => 'بررسی بازپرداخت', 'refunded' => 'بازپرداخت', 'canceled' => 'لغوشده',
			);
			break;
		default:
			return 0;
	}
	$count = (int) $wpdb->get_var( "SELECT COUNT(*) $source" );
	// Review and resolution can change the sort order. Locate the saved record within this student only.
	$focus = absint( mm_academy_spot_arg( 'record' ) );
	if ( $focus && $count > $limit ) {
		$key = array( 'devices' => 'd.id', 'licenses' => 'l.id' )[ $section ] ?? 'id';
		$sorted = $wpdb->get_col( "SELECT $key $source ORDER BY $order" );
		$position = array_search( $focus, array_map( 'intval', $sorted ), true );
		if ( false !== $position ) { $page = 1 + intdiv( $position, $limit ); }
	}
	$page = min( $page, max( 1, (int) ceil( $count / $limit ) ) );
	$rows = $wpdb->get_results( "SELECT $fields $source ORDER BY $order " . $wpdb->prepare( 'LIMIT %d OFFSET %d', $limit, ( $page - 1 ) * $limit ), ARRAY_A );
	if ( $wpdb->last_error ) {
		echo '<p role="alert">خواندن اطلاعات این بخش ممکن نشد.</p>';
		return 0;
	}
	if ( ! $rows ) {
		$empty = array(
			'licenses' => 'هنوز دوره یا لایسنسی ثبت نشده است.',
			'tickets'  => 'درخواستی برای بررسی لایسنس ثبت نشده است.',
			'devices'  => 'درخواستی برای تعویض دستگاه ثبت نشده است.',
			'capacity' => 'سابقهٔ خرید ظرفیت اضافه وجود ندارد.',
		);
		echo '<p class="mm-no-record">' . esc_html( $count ? 'رکوردی در این صفحه نیست.' : $empty[ $section ] ) . '</p>';
	}
	if ( ! in_array( $focus, array_map( 'intval', array_column( $rows, 'id' ) ), true ) ) { $focus = 0; }
	foreach ( $rows as $i => $item ) {
		$course = (int) $item['course_id'];
		$scope = (string) $item['license_scope'];
		$title = $course ? mm_academy_scoped_title( $student, $course, $scope ) : '';
		$title = $title ?: ( $course ? 'دورهٔ #' . $course : 'لایسنس #' . (int) ( $item['license_id'] ?? 0 ) );
		$state = (string) $item['state'];
		$label = $state ? ( $states[ $state ] ?? mm_academy_event_state( $state ) ) : 'بدون لایسنس';
		$tone = in_array( $state, array( 'resolved', 'active', 'completed', 'paid' ), true ) ? 'green' :
			( in_array( $state, array( 'rejected', 'revoked', 'closed', 'inactive', 'refunded', 'canceled' ), true ) ? 'neutral' : 'amber' );
		$expanded = $focus ? $focus === (int) $item['id'] : $i === 0;
		?>
		<details class="mm-item" <?php echo $expanded ? 'open' : ''; ?>>
			<summary>
				<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				<strong><?php echo esc_html( $title ); ?></strong>
				<?php if ( $item['id'] ) : ?><bdi>#<?php echo (int) $item['id']; ?></bdi><?php endif; ?>
				<?php if ( $item['updated_at'] ) : ?><small><?php echo esc_html( get_date_from_gmt( $item['updated_at'], 'Y/m/d H:i' ) ); ?></small><?php endif; ?>
				<?php echo mm_academy_desk_badge( $label, $tone ); ?>
			</summary>
			<?php
			if ( 'tickets' === $section ) {
				mm_academy_support_admin_card( $item, true );
			} elseif ( 'devices' === $section ) {
				mm_academy_replacement_admin_card( $item, true );
			} elseif ( 'capacity' === $section ) {
				$invoice = $item['order_id'] && current_user_can( 'edit_shop_orders' ) ? wc_get_order( $item['order_id'] ) : null;
				echo '<div class="mm-desk-record"><p class="mm-desk-facts"><span>سیستم‌عامل <strong>' . esc_html( mm_academy_platforms()[ $item['platform'] ] ?? $item['platform'] ) . '</strong></span>';
				if ( $invoice && (int) $invoice->get_customer_id() === $student ) {
					echo '<a href="' . esc_url( $invoice->get_edit_order_url() ) . '">فاکتور #' . (int) $item['order_id'] . '</a> ' . wp_kses_post( $invoice->get_formatted_order_total() );
				} else {
					echo $item['order_id'] ? 'فاکتور #' . (int) $item['order_id'] . ' در دسترس نیست' : 'فاکتور هنوز صادر نشده است.';
				}
				$license_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$prefix}mm_licenses WHERE user_id=%d AND course_id=%d AND license_scope=%s", $student, $course, $scope ) );
				echo mm_academy_desk_license_link( $student, (int) $license_id );
				echo '</p><p class="description">افزایش ظرفیت پس از تأیید پرداخت ووکامرس انجام می‌شود.</p></div>';
			} elseif ( $item['id'] ) {
				mm_academy_access_admin_card( $item, true );
			} else {
				$rights = $wpdb->get_results( $wpdb->prepare(
					"SELECT id,section_title,state,order_id FROM {$prefix}mm_entitlements WHERE user_id=%d AND course_id=%d AND license_scope=%s ORDER BY id DESC",
					$student, $course, $scope
				), ARRAY_A );
				echo '<div class="mm-desk-record"><p>برای این دوره لایسنسی ثبت نشده است. وضعیت پرداخت و دسترسی را در سفارش بررسی کنید.</p>';
				$active_id = 0;
				foreach ( $rights as $right ) {
					if ( 'active' === $right['state'] ) { $active_id = (int) $right['id']; }
					$label = array( 'active' => 'فعال', 'revoked' => 'لغوشده', 'refunded' => 'بازپرداخت‌شده' )[ $right['state'] ] ?? $right['state'];
					$order = current_user_can( 'edit_shop_orders' ) ? wc_get_order( $right['order_id'] ) : null;
					echo '<p class="mm-desk-facts"><span>' . esc_html( $right['section_title'] . ' · ' . $label ) . '</span>';
					$number = 'سفارش #' . (int) $right['order_id'];
					echo $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">' . $number . '</a>' : $number;
					echo '</p>';
				}
				if ( $active_id ) {
					?>
					<form method="post" class="mm-desk-actions" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php mm_academy_spot_nonce_field( 'mm_recover_' . $active_id ); ?>
						<input type="hidden" name="action" value="mm_academy_access">
						<input type="hidden" name="right_id" value="<?php echo $active_id; ?>">
						<button class="button" name="operation" value="recover-license">بازیابی پروندهٔ لایسنس</button>
						<span class="description">برای ثبت دستی یا بررسی صدور، بدون ساخت خودکار کلید</span>
					</form>
					<?php
				}
				echo '</div>';
			}
			?>
		</details>
		<?php
	}
	return (int) ceil( $count / $limit );
}
