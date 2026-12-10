<?php
/** Accessible RTL course chooser. The quote API returns public presentation only. */
defined( 'ABSPATH' ) || exit;

function mm_academy_enqueue_course_assets(): void {
	wp_enqueue_style( 'mm-academy-course', MM_ACADEMY_URL . 'assets/course.css', array(), MM_ACADEMY_VERSION );
	wp_enqueue_script( 'mm-academy-course', MM_ACADEMY_URL . 'assets/course.js', array(), MM_ACADEMY_VERSION, array( 'strategy' => 'defer', 'in_footer' => true ) );
	wp_localize_script( 'mm-academy-course', 'mmAcademy', array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'mm_academy_shop' ) ) );
}

add_action( 'wp_enqueue_scripts', static function () {
	$post = get_post();
	if ( ( is_singular( 'product' ) && mm_academy_is_course( get_queried_object_id() ) ) || ( $post && has_shortcode( $post->post_content, 'mm_course' ) ) ) { mm_academy_enqueue_course_assets(); }
} );

add_action( 'wp', static function () {
	if ( ! is_singular( 'product' ) || ! mm_academy_is_course( get_queried_object_id() ) ) { return; }
	remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30 );
	add_action( 'woocommerce_single_product_summary', 'mm_academy_render_product_selector', 30 );
} );

function mm_academy_render_product_selector(): void {
	mm_academy_render_selector( get_the_ID() );
}

function mm_academy_render_currency_switcher(): void {
	$currency = mm_academy_currency();
	$redirect = home_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) );
	?>
	<form class="mm-currency-switcher" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="mm_academy_currency">
		<input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirect ); ?>">
		<?php wp_nonce_field( 'mm_academy_currency', 'nonce', false ); ?>
		<label><span class="screen-reader-text">واحد پرداخت</span><select name="currency" aria-label="واحد پرداخت">
			<option value="IRR" <?php selected( $currency, 'IRR' ); ?>>ریال</option>
			<option value="USD" <?php selected( $currency, 'USD' ); ?>>USD · دلار</option>
		</select></label>
		<button type="submit" aria-label="اعمال واحد پرداخت">اعمال</button>
	</form>
	<?php
}
add_shortcode( 'mm_academy_currency', static function () { ob_start(); mm_academy_render_currency_switcher(); return ob_get_clean(); } );

function mm_academy_render_selector( $product_id ): void {
	$product_id = absint( $product_id );
	if ( ! mm_academy_is_course( $product_id ) ) { return; }
	mm_academy_enqueue_course_assets();
	$sections = mm_academy_available_sections( $product_id );
	$bundle = mm_academy_is_bundle( $product_id );
	$currency = mm_academy_currency();
	$owned = is_user_logged_in() && function_exists( 'mm_academy_owned_sections' ) ? mm_academy_owned_sections( get_current_user_id(), $product_id ) : array();
	$full_price = mm_academy_minor_units( get_post_meta( $product_id, '_mm_academy_full_' . strtolower( $currency ), true ), $currency );
	$initial_mode = null !== $full_price ? 'full' : 'selected';
	$preselected = array();
	if ( isset( $_GET['mm_sections'] ) && is_scalar( $_GET['mm_sections'] ) ) {
		$requested = array_map( 'sanitize_key', explode( ',', wp_unslash( $_GET['mm_sections'] ) ) );
		$preselected = array_values( array_diff( array_intersect( $requested, array_column( $sections, 'id' ) ), $owned ) );
		if ( $preselected ) { $initial_mode = 'selected'; }
	}
	$quote = mm_academy_quote( $product_id, $preselected, $initial_mode, $currency, get_current_user_id() );
	$ready = ! is_wp_error( $quote ) ? mm_academy_purchase_ready( $quote ) : $quote;
	$remaining = array_values( array_diff( array_column( $sections, 'id' ), $owned ) );
	$setup_pending = mm_academy_bundle_setup_pending( $product_id );
	?>
	<section class="mm-course-picker" aria-labelledby="mm-picker-title-<?php echo $product_id; ?>" dir="rtl">
		<div class="mm-picker-heading">
			<h2 id="mm-picker-title-<?php echo $product_id; ?>"><?php echo $bundle ? 'دوره‌های این مجموعه' : 'انتخاب سرفصل‌های دوره'; ?></h2>
			<?php if ( $remaining && ! $setup_pending ) : ?>
				<p><?php echo $bundle ? 'یک یا چند دوره را انتخاب کنید یا کل مجموعه را بخرید.' : 'دورهٔ کامل یا سرفصل‌های دلخواهتان را انتخاب کنید.'; ?></p>
			<?php endif; ?>
		</div>
		<?php if ( $setup_pending ) : ?>
			<p class="mm-picker-empty">ثبت‌نام این مجموعه پس از تکمیل اطلاعات آموزشی باز خواهد شد.</p>
		<?php elseif ( ! $sections ) : ?>
			<p class="mm-picker-empty">اطلاعات ثبت‌نام و سرفصل‌های این آموزش به‌زودی منتشر می‌شود.</p>
		<?php elseif ( ! $remaining ) : ?>
			<div class="mm-owned-message"><h3>این آموزش در حساب شماست</h3><p><?php echo $bundle ? 'تمام دوره‌های این مجموعه در حساب شما ثبت شده‌اند؛ وضعیت صدور را در آموزش‌های من بررسی کنید.' : 'به همه سرفصل‌های فعلی دسترسی دارید.'; ?></p><a class="mm-button" href="<?php echo esc_url( wc_get_account_endpoint_url( 'my-courses' ) ); ?>">ورود به دوره‌های من</a></div>
		<?php else : ?>
		<?php $checkout_id = wp_unique_id( 'mm-course-checkout-' ); ?>
		<form class="mm-course-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-mm-course="<?php echo $product_id; ?>" data-mm-bundle="<?php echo $bundle ? '1' : '0'; ?>">
			<input type="hidden" name="action" value="mm_academy_add">
			<input type="hidden" name="product_id" value="<?php echo $product_id; ?>">
			<input type="hidden" name="catalog_version" value="<?php echo esc_attr( mm_academy_catalog_version( $product_id ) ); ?>">
			<input type="hidden" name="quote_fingerprint" value="<?php echo esc_attr( ! is_wp_error( $quote ) ? mm_academy_quote_fingerprint( $quote ) : '' ); ?>">
			<?php wp_nonce_field( 'mm_academy_shop', 'nonce', false ); ?>
			<div class="mm-picker-options">
				<fieldset class="mm-purchase-modes">
					<legend class="screen-reader-text">نوع ثبت‌نام</legend>
					<label class="mm-mode-option<?php echo null === $full_price ? ' is-unavailable' : ''; ?>">
						<input type="radio" name="mm_mode" value="full" <?php checked( $initial_mode, 'full' ); ?> <?php disabled( null === $full_price ); ?>>
						<span>
							<strong><?php echo $bundle ? ( $owned ? 'تکمیل مجموعه' : 'خرید مجموعه کامل' ) : ( $owned ? 'تکمیل دوره' : 'دوره کامل' ); ?></strong>
							<small><?php echo null === $full_price ? 'ثبت‌نام کامل هنوز فعال نیست' : ( $owned ? 'خرید بخش‌های باقی‌مانده' : 'دسترسی به تمام بخش‌های فعلی' ); ?></small>
						</span>
					</label>
					<label class="mm-mode-option">
						<input type="radio" name="mm_mode" value="selected" <?php checked( $initial_mode, 'selected' ); ?>>
						<span>
							<strong><?php echo $bundle ? 'انتخاب دوره‌های مستقل' : 'انتخاب سرفصل'; ?></strong>
							<small>یک یا چند بخش دلخواه</small>
						</span>
					</label>
				</fieldset>
				<?php if ( count( $sections ) > 4 ) : ?>
					<a class="mm-checkout-jump" href="#<?php echo esc_attr( $checkout_id ); ?>">مشاهدهٔ مبلغ و سبد خرید <span aria-hidden="true">↓</span></a>
				<?php endif; ?>
				<div class="mm-section-list">
					<?php foreach ( $sections as $row ) :
						$is_owned = in_array( $row['id'], $owned, true );
						$price = mm_academy_minor_units( $row[ 'price_' . strtolower( $currency ) ] ?? '', $currency );
						$available = ! $is_owned && null !== $price;
						?>
						<div class="mm-section-row<?php echo $is_owned ? ' is-owned' : ''; ?>">
							<label class="mm-section-select">
								<input type="checkbox" name="mm_sections[]" value="<?php echo esc_attr( $row['id'] ); ?>" <?php checked( ! $is_owned && ( 'full' === $initial_mode || in_array( $row['id'], $preselected, true ) ) ); ?> <?php disabled( ! $available ); ?> data-mm-selectable="<?php echo $available ? '1' : '0'; ?>">
								<span class="mm-section-name">
									<strong><?php echo esc_html( $row['title'] ); ?></strong>
									<?php if ( ! empty( $row['minutes'] ) ) : ?><small><?php echo esc_html( number_format_i18n( $row['minutes'] ) ); ?> دقیقه آموزش</small><?php endif; ?>
								</span>
								<span class="mm-section-price">
									<?php if ( $is_owned ) : ?>
										<span class="mm-owned-badge">خریداری شده</span>
									<?php elseif ( null === $price ) : ?>
										<span class="mm-unavailable-label">ثبت‌نام تکی به‌زودی</span>
									<?php else : ?>
										<?php echo wp_kses_post( mm_academy_money( mm_academy_decimal( $price, $currency ), $currency ) ); ?>
									<?php endif; ?>
								</span>
							</label>
							<?php if ( ! empty( $row['description'] ) ) : ?>
								<details class="mm-section-details">
									<summary><?php echo $bundle ? 'درباره این دوره' : 'درباره این سرفصل'; ?></summary>
									<p><?php echo nl2br( esc_html( $row['description'] ) ); ?></p>
								</details>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
			<div id="<?php echo esc_attr( $checkout_id ); ?>" class="mm-picker-checkout" tabindex="-1">
				<div class="mm-purchase-summary">
					<div>
						<span class="mm-summary-label">مبلغ انتخاب شما</span>
						<strong class="mm-quote-total" aria-live="polite"><?php echo ! is_wp_error( $quote ) ? wp_kses_post( mm_academy_money( $quote['total'], $currency ) ) : ( $bundle ? 'دوره‌های موردنظر را انتخاب کنید' : 'سرفصل‌ها را انتخاب کنید' ); ?></strong>
						<small class="mm-quote-count"><?php echo ! is_wp_error( $quote ) ? esc_html( number_format_i18n( count( $quote['sections'] ) ) . ( $bundle ? ' دوره' : ' سرفصل' ) ) : ''; ?></small>
					</div>
					<button class="mm-button mm-add-course" type="submit" <?php disabled( is_wp_error( $ready ) && 'selected' !== $initial_mode ); ?>>
						افزودن به سبد خرید <span aria-hidden="true">←</span>
					</button>
				</div>
				<p class="mm-quote-message" role="status" aria-live="polite"><?php echo is_wp_error( $ready ) && 'selected' !== $initial_mode ? esc_html( $ready->get_error_message() ) : ''; ?></p>
				<?php if ( $bundle ) : ?><p class="mm-purchase-note">سهمیه دستگاه‌ها برای هر دوره مستقل است؛ خرید ظرفیت اضافه فقط روی لایسنس همان دوره اعمال می‌شود.</p><?php endif; ?>
				<p class="mm-purchase-note">قیمت ریالی و دلاری مستقل است. دسترسی به نام حساب شما ثبت می‌شود و مشاهده آموزش با اسپات‌پلیر خواهد بود.</p>
				<?php if ( $owned ) : ?><p class="mm-purchase-note">در تکمیل دوره، مبلغ کمترِ قیمت بسته کامل و مجموع قیمت فعلی بخش‌های باقی‌مانده محاسبه می‌شود. خریدهای قبلی دوباره محاسبه نمی‌شوند.</p><?php endif; ?>
			</div>
		</form>
		<?php endif; ?>
	</section>
	<?php
}

add_shortcode( 'mm_course', static function ( $attributes ) {
	$attributes = shortcode_atts( array( 'id' => get_the_ID() ), $attributes, 'mm_course' );
	ob_start(); mm_academy_render_selector( absint( $attributes['id'] ) ); return ob_get_clean();
} );
