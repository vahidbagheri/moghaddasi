<?php
/**
 * Plugin Name: ورود محصولات تصویری آوان
 * Description: ورود مرحله‌ای بستهٔ تصاویر و محصولات آوان به ووکامرس، با پیش‌نمایش و جلوگیری از ثبت تکراری.
 * Version: 1.0.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Avan Charm
 * Text Domain: avan-photo-products
 */

defined( 'ABSPATH' ) || exit;

final class Avan_Photo_Products {

	private const LOCK_OPTION = 'avan_photo_pack_import_lock';
	private const KEY_META = '_avan_photo_pack_key';
	private const COMPLETE_META = '_avan_photo_pack_complete';
	private const IMAGE_META = '_avan_photo_pack_image_sha256';
	private const STORED_IMAGE_META = '_avan_photo_pack_stored_sha256';
	private string $page_hook = '';
	private string $lock_value = '';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		add_action( 'wp_ajax_avan_photo_pack_status', array( $this, 'ajax_status' ) );
		add_action( 'wp_ajax_avan_photo_pack_import', array( $this, 'ajax_import' ) );
	}

	public function admin_menu(): void {
		$this->page_hook = (string) add_submenu_page( 'edit.php?post_type=product', 'ورود محصولات آوان', 'ورود محصولات آوان', 'manage_woocommerce', 'avan-photo-products', array( $this, 'admin_page' ) );
	}

	private function may_view(): bool {
		return current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_products' );
	}

	private function dependencies(): array {
		$errors = array();
		if ( ! class_exists( 'WC_Product_Simple' ) || ! function_exists( 'wc_get_product' ) || ! taxonomy_exists( 'product_cat' ) ) {
			$errors[] = 'برای ورود محصولات، ووکامرس باید فعال باشد.';
		}
		if ( ! function_exists( 'voiceweb_wc_product_is_inquiry' ) ) {
			$errors[] = 'قالب دارای قابلیت درخواست تماس ویس‌وب باید فعال باشد تا حالت «تماس بگیرید» روی محصول‌ها کار کند.';
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			$errors[] = 'حساب شما مجوز بارگذاری رسانه را ندارد.';
		}
		return $errors;
	}

	/** The packaged manifest is data; no arbitrary PHP or paths are evaluated. */
	private function manifest(): array {
		$file = __DIR__ . '/products.json';
		if ( ! is_readable( $file ) ) {
			throw new RuntimeException( 'فایل فهرست محصولات در بستهٔ افزونه وجود ندارد.' );
		}
		$manifest = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $manifest ) || empty( $manifest['version'] ) || ! is_string( $manifest['version'] ) || ! preg_match( '/^[a-zA-Z0-9._-]{1,64}$/D', $manifest['version'] ) || ! isset( $manifest['products'] ) || ! is_array( $manifest['products'] ) ) {
			throw new RuntimeException( 'ساختار فهرست محصولات معتبر نیست.' );
		}
		$keys = array();
		foreach ( $manifest['products'] as &$product ) {
			if ( ! is_array( $product ) || ! isset( $product['key'], $product['title'], $product['slug'], $product['sku'], $product['short_description'], $product['description'], $product['categories'], $product['images'] ) ) {
				throw new RuntimeException( 'اطلاعات یکی از محصولات کامل نیست.' );
			}
			foreach ( array( 'key', 'title', 'slug', 'sku', 'short_description', 'description' ) as $field ) {
				if ( ! is_string( $product[ $field ] ) || trim( $product[ $field ] ) === '' ) {
					throw new RuntimeException( 'یکی از مشخصات متنی محصول معتبر نیست.' );
				}
			}
			if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,100}$/D', $product['key'] ) || isset( $keys[ $product['key'] ] ) || ! is_array( $product['categories'] ) || ! $product['categories'] || ! is_array( $product['images'] ) || ! $product['images'] ) {
				throw new RuntimeException( 'شناسه، دسته‌بندی یا تصاویر یکی از محصولات معتبر نیست.' );
			}
			$keys[ $product['key'] ] = true;
			if ( isset( $product['existing_key'] ) && ( ! is_string( $product['existing_key'] ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,100}$/D', $product['existing_key'] ) ) ) {
				throw new RuntimeException( 'شناسهٔ تطبیق محصول معتبر نیست.' );
			}
			foreach ( $product['categories'] as $slug ) {
				if ( ! is_string( $slug ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,100}$/D', $slug ) ) {
					throw new RuntimeException( 'شناسهٔ دسته‌بندی معتبر نیست.' );
				}
			}
			foreach ( $product['images'] as $image ) {
				if ( ! is_array( $image ) || ! isset( $image['file'], $image['sha256'], $image['alt'] ) || ! is_string( $image['file'] ) || ! preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9._ -]*\.(?:jpe?g|png|webp)$/Di', $image['file'] ) || basename( $image['file'] ) !== $image['file'] || ! is_string( $image['sha256'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $image['sha256'] ) || ! is_string( $image['alt'] ) ) {
					throw new RuntimeException( 'مشخصات یکی از تصاویر معتبر نیست.' );
				}
			}
			$product['title'] = sanitize_text_field( $product['title'] );
		}
		unset( $product );
		return $manifest;
	}

	private function product_matches( string $meta_key, string $value ): array {
		return get_posts( array( 'post_type' => 'product', 'post_status' => array_values( get_post_stati() ), 'fields' => 'ids', 'posts_per_page' => 2, 'no_found_rows' => true, 'suppress_filters' => true, 'meta_key' => $meta_key, 'meta_value' => $value ) );
	}

	private function find_product( array $spec ): ?WC_Product {
		$ids = $this->product_matches( self::KEY_META, $spec['key'] );
		if ( ! $ids && ! empty( $spec['existing_key'] ) ) {
			$ids = $this->product_matches( '_voiceweb_avan_catalog_key', $spec['existing_key'] );
		}
		if ( count( $ids ) > 1 ) {
			throw new RuntimeException( 'بیش از یک محصول با این شناسه وجود دارد؛ ابتدا شناسه‌های تکراری را بررسی کنید.' );
		}
		if ( ! $ids ) { return null; }
		$product = wc_get_product( (int) $ids[0] );
		if ( ! $product ) { throw new RuntimeException( 'محصول تطبیق‌داده‌شده قابل خواندن نیست.' ); }
		if ( $product->get_status() === 'trash' ) { throw new RuntimeException( 'این محصول در زباله‌دان است؛ افزونه آن را بازیابی یا دوباره ایجاد نمی‌کند.' ); }
		if ( ! $product->is_type( array( 'simple', 'variable' ) ) ) { throw new RuntimeException( 'نوع محصول موجود برای حالت درخواست تماس پشتیبانی نمی‌شود.' ); }
		return $product;
	}

	private function image_file( array $image ): string {
		$file = __DIR__ . '/images/' . $image['file'];
		if ( ! is_readable( $file ) || ! hash_equals( $image['sha256'], (string) hash_file( 'sha256', $file ) ) ) {
			throw new RuntimeException( 'تصویر «' . $image['file'] . '» وجود ندارد یا با نسخهٔ اصلی بسته یکسان نیست.' );
		}
		$mime = wp_get_image_mime( $file );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			throw new RuntimeException( 'نوع واقعی تصویر «' . $image['file'] . '» معتبر نیست.' );
		}
		return $file;
	}

	private function category_ids( array $spec ): array {
		$ids = array();
		foreach ( $spec['categories'] as $slug ) {
			$term = get_term_by( 'slug', $slug, 'product_cat' );
			if ( ! $term instanceof WP_Term ) { throw new RuntimeException( 'دستهٔ «' . $slug . '» روی این سایت وجود ندارد. ابتدا دستهٔ مناسب را با همین نامک بسازید.' ); }
			$ids[] = (int) $term->term_id;
		}
		return array_values( array_unique( $ids ) );
	}

	private function completed( WC_Product $product, string $version, string $key ): bool {
		return $product->get_meta( self::COMPLETE_META, true, 'edit' ) === $version . ':' . $key;
	}

	private function snapshot(): array {
		$result = array( 'version' => '', 'errors' => array(), 'products' => array(), 'ready' => false );
		try {
			$manifest = $this->manifest();
			$result['version'] = $manifest['version'];
			if ( ! $manifest['products'] ) { return $result; }
			$result['errors'] = $this->dependencies();
			foreach ( $manifest['products'] as $spec ) {
				$row = array( 'key' => $spec['key'], 'title' => $spec['title'], 'categories' => array(), 'images' => array(), 'state' => 'pending', 'message' => 'آمادهٔ ورود', 'errors' => array(), 'id' => 0, 'edit_url' => '' );
				foreach ( $spec['categories'] as $slug ) {
					$term = taxonomy_exists( 'product_cat' ) ? get_term_by( 'slug', $slug, 'product_cat' ) : false;
					$row['categories'][] = $term instanceof WP_Term ? $term->name : $slug;
				}
				foreach ( $spec['images'] as $image ) {
					$row['images'][] = array( 'url' => plugins_url( 'images/' . rawurlencode( $image['file'] ), __FILE__ ), 'alt' => $image['alt'] );
					try { $this->image_file( $image ); } catch ( Throwable $error ) { $row['errors'][] = $error->getMessage(); }
				}
				try {
					$this->category_ids( $spec );
					if ( function_exists( 'wc_get_product' ) ) {
						$product = $this->find_product( $spec );
						if ( $product ) {
							if ( ! current_user_can( 'edit_post', $product->get_id() ) ) { throw new RuntimeException( 'مجوز ویرایش محصول تطبیق‌داده‌شده را ندارید.' ); }
							$row['id'] = $product->get_id();
							$row['edit_url'] = (string) get_edit_post_link( $product->get_id(), 'raw' );
							$row['message'] = 'محصول موجود تطبیق داده می‌شود؛ متن و تصویر اصلی آن حفظ می‌شود.';
							if ( $this->completed( $product, $manifest['version'], $spec['key'] ) ) { $row['state'] = 'done'; $row['message'] = 'قبلاً تکمیل شده؛ تغییرات بعدی شما حفظ می‌شود.'; }
						} else {
							if ( ! current_user_can( 'publish_products' ) ) { throw new RuntimeException( 'برای ایجاد محصول تازه، حساب شما به مجوز انتشار محصولات نیاز دارد.' ); }
							$collision = wc_get_product_id_by_sku( $spec['sku'] );
							if ( $collision ) { throw new RuntimeException( 'شناسهٔ کالا (SKU) به محصول دیگری تعلق دارد؛ برای جلوگیری از بازنویسی، ورود این مورد متوقف است.' ); }
						}
					}
				} catch ( Throwable $error ) { $row['errors'][] = $error->getMessage(); }
				if ( $row['errors'] ) { $row['state'] = 'blocked'; $row['message'] = implode( ' ', $row['errors'] ); }
				$result['products'][] = $row;
			}
			$result['ready'] = ! $result['errors'] && ! array_filter( $result['products'], static fn( array $row ): bool => ! empty( $row['errors'] ) );
		} catch ( Throwable $error ) { $result['errors'][] = $error->getMessage(); }
		return $result;
	}

	public function admin_assets( string $hook ): void {
		if ( $hook !== $this->page_hook || ! $this->may_view() ) { return; }
		wp_enqueue_style( 'avan-photo-products', plugins_url( 'assets/admin.css', __FILE__ ), array(), '1.0.0' );
		wp_enqueue_script( 'avan-photo-products', plugins_url( 'assets/admin.js', __FILE__ ), array(), '1.0.0', true );
		wp_localize_script( 'avan-photo-products', 'AvanPhotoPack', array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'avan_photo_pack' ), 'initial' => $this->snapshot() ) );
	}

	public function admin_page(): void {
		if ( ! $this->may_view() ) { wp_die( esc_html( 'مجوز مشاهدهٔ این صفحه را ندارید.' ) ); }
		$data = $this->snapshot();
		$done = count( array_filter( $data['products'], static fn( array $row ): bool => $row['state'] === 'done' ) );
		?>
		<div class="wrap avan-photo-pack" dir="rtl">
			<h1>ورود محصولات آوان</h1>
			<?php if ( ! $data['products'] && ! $data['errors'] ) : ?>
				<div class="notice notice-info inline"><p><strong>فهرست این بسته خالی است.</strong> محتوای محصولات و تصاویر قبلی از این نسخه پاک شده است. خود افزونه حفظ شده و در حالت فعلی محصول یا رسانه‌ای برای ورود ندارد.</p></div>
			<?php endif; ?>
			<p class="avan-photo-pack__intro">این بسته، محصولات تصویری را در دسته‌بندی‌های موجود و حالت «تماس بگیرید» وارد می‌کند. فعال‌کردن افزونه به‌تنهایی هیچ محصولی وارد نمی‌کند.</p>
			<div class="avan-photo-pack__notice"><strong>محصول‌های تکراری ساخته نمی‌شوند.</strong> برای محصول تطبیق‌داده‌شده، متن و تصویر اصلی حفظ و عکس‌های این بسته به گالری اضافه می‌شود. محصول تازه با محتوای آماده و بدون قیمت ساختگی ثبت می‌شود. موارد تکمیل‌شده در اجراهای بعدی تغییر نمی‌کنند.</div>
			<?php foreach ( $data['errors'] as $error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endforeach; ?>
			<div class="avan-photo-pack__controls">
				<button type="button" class="button button-primary button-hero" data-avan-start <?php disabled( ! $data['ready'] || $done === count( $data['products'] ) ); ?>><?php echo esc_html( $done ? 'ادامهٔ ورود محصولات' : 'شروع ورود محصولات' ); ?></button>
				<div class="avan-photo-pack__progress"><progress data-avan-progress max="<?php echo esc_attr( max( 1, count( $data['products'] ) ) ); ?>" value="<?php echo esc_attr( $done ); ?>"></progress><span data-avan-progress-text><?php echo esc_html( $done . ' از ' . count( $data['products'] ) . ' محصول تکمیل شده' ); ?></span></div>
			</div>
			<p class="avan-photo-pack__live" data-avan-live role="status" aria-live="polite"><?php echo esc_html( ! $data['products'] && ! $data['errors'] ? 'فهرست خالی است؛ عملیاتی برای ورود محصول وجود ندارد.' : 'برای شروع، فهرست و دسته‌بندی محصولات را بررسی کنید. در صورت قطع اتصال، با بازکردن همین صفحه می‌توانید ادامه دهید.' ); ?></p>
			<div class="avan-photo-pack__list">
			<?php foreach ( $data['products'] as $row ) : ?>
				<article class="avan-photo-pack__item" data-avan-key="<?php echo esc_attr( $row['key'] ); ?>" data-state="<?php echo esc_attr( $row['state'] ); ?>">
					<div class="avan-photo-pack__photos">
						<?php foreach ( $row['images'] as $image ) : ?><img src="<?php echo esc_url( $image['url'] ); ?>" alt="<?php echo esc_attr( $image['alt'] ); ?>" width="96" height="96" loading="lazy"><?php endforeach; ?>
					</div>
					<div class="avan-photo-pack__details"><h2><?php echo esc_html( $row['title'] ); ?></h2><p class="avan-photo-pack__categories"><?php echo esc_html( implode( ' · ', $row['categories'] ) ); ?></p><p data-avan-message><?php echo esc_html( $row['message'] ); ?></p><a data-avan-edit href="<?php echo esc_url( $row['edit_url'] ); ?>" <?php if ( ! $row['edit_url'] ) { echo 'hidden'; } ?>>ویرایش محصول</a></div>
					<div class="avan-photo-pack__item-actions"><span class="avan-photo-pack__badge" data-avan-badge><?php echo esc_html( array( 'done' => 'تکمیل شده', 'pending' => 'در انتظار', 'blocked' => 'نیاز به بررسی' )[ $row['state'] ] ); ?></span><button type="button" class="button" data-avan-retry hidden>تلاش دوباره</button></div>
				</article>
			<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	private function ajax_authorize( bool $mutation ): void {
		check_ajax_referer( 'avan_photo_pack', 'nonce' );
		if ( ! $this->may_view() || ( $mutation && ! current_user_can( 'upload_files' ) ) ) {
			wp_send_json_error( array( 'message' => 'مجوز لازم برای این عملیات را ندارید.' ), 403 );
		}
	}

	public function ajax_status(): void {
		$this->ajax_authorize( false );
		wp_send_json_success( $this->snapshot() );
	}

	/** add_option is an atomic unique-key insertion; stale locks use compare-and-delete. */
	private function acquire_lock(): void {
		$value = wp_json_encode( array( 'owner' => wp_generate_uuid4(), 'expires' => time() + 900 ) );
		if ( ! add_option( self::LOCK_OPTION, $value, '', false ) ) {
			$old = get_option( self::LOCK_OPTION, '' );
			$decoded = is_string( $old ) ? json_decode( $old, true ) : null;
			if ( ! is_array( $decoded ) || empty( $decoded['expires'] ) || (int) $decoded['expires'] >= time() ) {
				throw new RuntimeException( 'ورود محصول دیگری در حال اجراست. پس از پایان آن دوباره تلاش کنید.' );
			}
			$this->delete_lock_value( $old );
			if ( ! add_option( self::LOCK_OPTION, $value, '', false ) ) { throw new RuntimeException( 'عملیات دیگری قفل ورود را گرفته است. کمی بعد دوباره تلاش کنید.' ); }
		}
		$this->lock_value = (string) $value;
	}

	private function delete_lock_value( string $value ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, $value ) );
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	private function assert_lock(): void {
		$lock = json_decode( $this->lock_value, true );
		if ( ! $this->lock_value || get_option( self::LOCK_OPTION, '' ) !== $this->lock_value || empty( $lock['expires'] ) || (int) $lock['expires'] <= time() ) {
			throw new RuntimeException( 'مهلت عملیات پایان یافته است. برای ادامه دوباره تلاش کنید.' );
		}
	}

	private function import_image( array $image ): int {
		$source = $this->image_file( $image );
		$candidates = get_posts( array( 'post_type' => 'attachment', 'post_status' => array( 'inherit', 'publish', 'private' ), 'fields' => 'ids', 'posts_per_page' => -1, 'no_found_rows' => true, 'suppress_filters' => true, 'meta_key' => self::IMAGE_META, 'meta_value' => $image['sha256'] ) );
		foreach ( $candidates as $id ) {
			$file = function_exists( 'wp_get_original_image_path' ) ? wp_get_original_image_path( $id ) : get_attached_file( $id );
			$metadata = wp_get_attachment_metadata( $id );
			$stored_sha = get_post_meta( $id, self::STORED_IMAGE_META, true ) ?: $image['sha256'];
			if ( $file && is_readable( $file ) && wp_attachment_is_image( $id ) && ! empty( $metadata['width'] ) && hash_equals( $stored_sha, (string) hash_file( 'sha256', $file ) ) ) { return (int) $id; }
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$temp = wp_tempnam( $image['file'] );
		$uploaded = array();
		$attachment_id = 0;
		try {
			if ( ! $temp || ! copy( $source, $temp ) ) { throw new RuntimeException( 'ایجاد نسخهٔ موقت تصویر ممکن نشد.' ); }
			$this->assert_lock();
			$sideload = array( 'name' => $image['file'], 'type' => wp_get_image_mime( $source ), 'tmp_name' => $temp, 'error' => 0, 'size' => filesize( $temp ) );
			$uploaded = wp_handle_sideload( $sideload, array( 'test_form' => false ) );
			if ( ! empty( $uploaded['error'] ) || empty( $uploaded['file'] ) ) { throw new RuntimeException( 'بارگذاری تصویر انجام نشد: ' . ( $uploaded['error'] ?? 'خطای نامشخص' ) ); }
			$inserted = wp_insert_attachment( array( 'post_title' => sanitize_text_field( $image['alt'] ), 'post_mime_type' => $uploaded['type'], 'post_status' => 'inherit', 'meta_input' => array( '_wp_attachment_image_alt' => sanitize_text_field( $image['alt'] ) ) ), $uploaded['file'], 0, true );
			if ( is_wp_error( $inserted ) ) { throw new RuntimeException( $inserted->get_error_message() ); }
			$attachment_id = (int) $inserted;
			$metadata = wp_generate_attachment_metadata( $attachment_id, $uploaded['file'] );
			if ( ! is_array( $metadata ) || empty( $metadata['width'] ) || empty( $metadata['height'] ) ) { throw new RuntimeException( 'ساخت اطلاعات رسانهٔ تصویر انجام نشد.' ); }
			wp_update_attachment_metadata( $attachment_id, $metadata );
			$saved_metadata = wp_get_attachment_metadata( $attachment_id );
			$stored_file = function_exists( 'wp_get_original_image_path' ) ? wp_get_original_image_path( $attachment_id ) : get_attached_file( $attachment_id );
			if ( empty( $saved_metadata['width'] ) || empty( $saved_metadata['height'] ) || ! $stored_file || ! is_readable( $stored_file ) ) { throw new RuntimeException( 'ثبت اطلاعات رسانهٔ تصویر انجام نشد.' ); }
			// WordPress upload filters may convert JPEG to WebP; retain both source and stored-file integrity.
			$stored_sha = (string) hash_file( 'sha256', $stored_file );
			update_post_meta( $attachment_id, self::STORED_IMAGE_META, $stored_sha );
			update_post_meta( $attachment_id, self::IMAGE_META, $image['sha256'] );
			if ( get_post_meta( $attachment_id, self::IMAGE_META, true ) !== $image['sha256'] || get_post_meta( $attachment_id, self::STORED_IMAGE_META, true ) !== $stored_sha ) { throw new RuntimeException( 'ثبت شناسهٔ تصویر انجام نشد.' ); }
			return $attachment_id;
		} catch ( Throwable $error ) {
			if ( $attachment_id ) { wp_delete_attachment( $attachment_id, true ); }
			elseif ( ! empty( $uploaded['file'] ) ) { wp_delete_file( $uploaded['file'] ); }
			throw $error;
		} finally {
			if ( $temp && is_file( $temp ) ) { wp_delete_file( $temp ); }
		}
	}

	private function import_product( array $spec, string $version ): array {
		$categories = $this->category_ids( $spec );
		$product = $this->find_product( $spec );
		if ( $product && ! current_user_can( 'edit_post', $product->get_id() ) ) { throw new RuntimeException( 'مجوز ویرایش محصول تطبیق‌داده‌شده را ندارید.' ); }
		if ( $product && $this->completed( $product, $version, $spec['key'] ) ) {
			return array( 'key' => $spec['key'], 'id' => $product->get_id(), 'state' => 'done', 'message' => 'قبلاً تکمیل شده؛ تغییری اعمال نشد.', 'edit_url' => get_edit_post_link( $product->get_id(), 'raw' ) );
		}
		$is_new = ! $product;
		if ( $is_new && ! current_user_can( 'publish_products' ) ) { throw new RuntimeException( 'مجوز انتشار محصول تازه را ندارید.' ); }
		if ( $is_new && wc_get_product_id_by_sku( $spec['sku'] ) ) { throw new RuntimeException( 'شناسهٔ کالا (SKU) به محصول دیگری تعلق دارد؛ محصول دیگری بازنویسی نشد.' ); }
		foreach ( $spec['images'] as $image ) { $this->image_file( $image ); }
		$images = array();
		foreach ( $spec['images'] as $image ) { $this->assert_lock(); $images[] = $this->import_image( $image ); }
		$images = array_values( array_unique( $images ) );
		$this->assert_lock();
		if ( $is_new ) { $product = new WC_Product_Simple(); }
		try {
			if ( $is_new ) {
				$product->set_name( $spec['title'] );
				$product->set_slug( sanitize_title( $spec['slug'] ) );
				$product->set_sku( wc_clean( $spec['sku'] ) );
				$product->set_status( 'publish' );
				$product->set_catalog_visibility( 'visible' );
				$product->set_manage_stock( false );
				$product->set_stock_status( 'instock' );
				$product->set_regular_price( '' );
				$product->set_sale_price( '' );
				$product->set_price( '' );
				$product->set_short_description( wp_kses_post( $spec['short_description'] ) );
				$product->set_description( wp_kses_post( $spec['description'] ) );
				$product->set_reviews_allowed( false );
			}
			$featured = (int) $product->get_image_id( 'edit' );
			if ( ! $featured ) { $featured = (int) array_shift( $images ); $product->set_image_id( $featured ); }
			$gallery = array_values( array_diff( array_unique( array_merge( $product->get_gallery_image_ids( 'edit' ), $images ) ), array( $featured ) ) );
			$product->set_gallery_image_ids( $gallery );
			$product->set_category_ids( array_values( array_unique( array_merge( $product->get_category_ids( 'edit' ), $categories ) ) ) );
			$product->update_meta_data( '_voiceweb_purchase_mode', 'inquiry' );
			$product->update_meta_data( self::KEY_META, $spec['key'] );
			if ( $is_new && ! empty( $spec['existing_key'] ) ) { $product->update_meta_data( '_voiceweb_avan_catalog_key', $spec['existing_key'] ); }
			$id = $product->save();
			if ( ! $id ) { throw new RuntimeException( 'ذخیرهٔ محصول انجام نشد.' ); }
			$this->assert_lock();
			$product->update_meta_data( self::COMPLETE_META, $version . ':' . $spec['key'] );
			$product->save();
			$verified = wc_get_product( $id );
			if ( ! $verified || ! $this->completed( $verified, $version, $spec['key'] ) ) { throw new RuntimeException( 'ثبت وضعیت تکمیل محصول انجام نشد؛ می‌توانید دوباره تلاش کنید.' ); }
			wc_delete_product_transients( $id );
			return array( 'key' => $spec['key'], 'id' => $id, 'state' => 'done', 'message' => $is_new ? 'محصول با تصاویر و محتوای آماده ایجاد شد.' : 'تصاویر به گالری محصول موجود اضافه شد؛ متن و تصویر اصلی حفظ شد.', 'edit_url' => get_edit_post_link( $id, 'raw' ) );
		} catch ( Throwable $error ) {
			// Complete media stays reusable for retries; only this request's unfinished new product is removed.
			if ( $is_new && $product->get_id() && get_post_meta( $product->get_id(), self::COMPLETE_META, true ) !== $version . ':' . $spec['key'] ) { $product->delete( true ); }
			throw $error;
		}
	}

	public function ajax_import(): void {
		$this->ajax_authorize( true );
		$error = null;
		$result = null;
		try {
			$manifest = $this->manifest();
			if ( ! $manifest['products'] ) { throw new RuntimeException( 'فهرست این بسته خالی است؛ محصولی برای ورود وجود ندارد.' ); }
			$dependencies = $this->dependencies();
			if ( $dependencies ) { throw new RuntimeException( implode( ' ', $dependencies ) ); }
			$key = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
			$spec = null;
			foreach ( $manifest['products'] as $candidate ) { if ( $candidate['key'] === $key ) { $spec = $candidate; break; } }
			if ( ! $spec ) { throw new RuntimeException( 'این محصول در فهرست بسته وجود ندارد.' ); }
			$this->acquire_lock();
			$result = $this->import_product( $spec, $manifest['version'] );
		} catch ( Throwable $caught ) { $error = $caught->getMessage(); }
		finally {
			if ( $this->lock_value ) { $this->delete_lock_value( $this->lock_value ); $this->lock_value = ''; }
		}
		if ( $error !== null ) { wp_send_json_error( array( 'message' => $error ), 422 ); }
		wp_send_json_success( $result );
	}
}

new Avan_Photo_Products();
