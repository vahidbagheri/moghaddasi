<?php
/** WordPress administration and ownership-safe drop-in lifecycle. */
defined( 'ABSPATH' ) || exit;

final class Avan_Cache_Admin {

    private const OPTION = 'avan_object_cache_settings';
    private const DROPIN_MARKER = 'AVAN_OBJECT_CACHE_DROPIN_V1';
    private const CONFIG_MARKER = 'AVAN_OBJECT_CACHE_CONFIG_V1';
    private static string $page_hook = '';

    public static function register(): void {
        add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
        add_action( 'admin_init', array( __CLASS__, 'migrate_legacy_entry' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
        add_action( 'admin_post_avan_object_cache_manage', array( __CLASS__, 'handle_action' ) );
        add_filter( 'plugin_action_links_' . plugin_basename( AVAN_OBJECT_CACHE_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
    }

    public static function activate( bool $network_wide = false ): void {
        if ( $network_wide || is_multisite() ) {
            wp_die( esc_html( 'نسخهٔ فعلی آبجکت‌کش آوان برای نصب تک‌سایته است. فعال‌سازی روی وردپرس شبکه پشتیبانی نمی‌شود.' ) );
        }
        // A plugin activation never installs a drop-in or opens a cache connection.
    }

    /** Repair only the accidental template entry from the first package. */
    public static function migrate_legacy_entry(): void {
        if ( is_multisite() || ! current_user_can( 'manage_options' ) ) { return; }
        $main = plugin_basename( AVAN_OBJECT_CACHE_PLUGIN_FILE );
        $legacy = dirname( $main ) . '/drop-in-loader.php';
        $active = get_option( 'active_plugins', array() );
        if ( ! is_array( $active ) || ! in_array( $legacy, $active, true ) ) { return; }
        $active = array_map( static fn( $file ) => $file === $legacy ? $main : $file, $active );
        update_option( 'active_plugins', array_values( array_unique( $active ) ) );
    }

    public static function deactivate(): void {
        try {
            self::disable();
        } catch ( Throwable $error ) {
            // If filesystem permissions change, keep an explicit diagnostic for the next admin visit.
            update_option( 'avan_object_cache_cleanup_error', sanitize_text_field( $error->getMessage() ), false );
        }
    }

    public static function uninstall(): void {
        try { self::disable(); } catch ( Throwable $error ) { return; }
        if ( class_exists( 'Avan_Cache_Guard' ) ) { Avan_Cache_Guard::clear(); }
        delete_option( self::OPTION );
        delete_option( 'avan_object_cache_cleanup_error' );
        global $wpdb;
        $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'avan_object_cache_notice_' ) . '%' ) );
        foreach ( $names as $name ) { delete_option( $name ); }
    }

    public static function admin_menu(): void {
        self::$page_hook = (string) add_options_page( 'آبجکت‌کش آوان', 'آبجکت‌کش آوان', 'manage_options', 'avan-object-cache', array( __CLASS__, 'page' ) );
    }

    public static function action_links( array $links ): array {
        array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=avan-object-cache' ) ) . '">تنظیمات</a>' );
        return $links;
    }

    public static function assets( string $hook ): void {
        if ( $hook === self::$page_hook ) {
            wp_enqueue_style( 'avan-object-cache-admin', plugins_url( '../assets/admin.css', __FILE__ ), array(), AVAN_OBJECT_CACHE_VERSION );
        }
    }

    private static function directory(): string { return dirname( __DIR__ ); }
    private static function dropin_path(): string { return WP_CONTENT_DIR . '/object-cache.php'; }
    private static function config_path(): string { return WP_CONTENT_DIR . '/avan-object-cache-config.php'; }

    public static function settings(): array {
        $saved = get_option( self::OPTION, array() );
        return array_merge( array( 'backend' => 'auto', 'host' => '127.0.0.1', 'port' => 11211, 'namespace' => '', 'timeout_ms' => 250, 'dropin_sha256' => '', 'config_sha256' => '' ), is_array( $saved ) ? $saved : array() );
    }

    private static function owned( string $path, string $marker, string $recorded_hash = '' ): bool {
        if ( ! is_file( $path ) || is_link( $path ) || ! is_readable( $path ) ) { return false; }
        $bytes = file_get_contents( $path );
        if ( ! is_string( $bytes ) || strpos( $bytes, $marker ) === false ) { return false; }
        $hash = hash( 'sha256', $bytes );
        if ( $recorded_hash !== '' && hash_equals( $recorded_hash, $hash ) ) { return true; }
        if ( $marker === self::DROPIN_MARKER ) {
            $template = self::directory() . '/drop-in-loader.php';
            return is_readable( $template ) && hash_equals( (string) hash_file( 'sha256', $template ), $hash );
        }
        return false;
    }

    public static function status(): array {
        $settings = self::settings();
        $dropin = self::dropin_path();
        $owned = self::owned( $dropin, self::DROPIN_MARKER, $settings['dropin_sha256'] );
        global $wp_object_cache;
        $ours = is_object( $wp_object_cache ) && is_a( $wp_object_cache, 'Avan_Object_Cache' );
        $persistent = $ours && wp_using_ext_object_cache() && method_exists( $wp_object_cache, 'is_persistent' ) && $wp_object_cache->is_persistent();
        $stats = array();
        if ( $ours && method_exists( $wp_object_cache, 'diagnostics' ) ) {
            $stats = $wp_object_cache->diagnostics();
        }
        return array( 'installed' => $owned, 'foreign' => ( file_exists( $dropin ) || is_link( $dropin ) ) && ! $owned, 'persistent' => $persistent, 'disabled' => defined( 'AVAN_OBJECT_CACHE_DISABLED' ) && AVAN_OBJECT_CACHE_DISABLED, 'latched' => class_exists( 'Avan_Cache_Guard' ) && Avan_Cache_Guard::is_tripped(), 'stats' => is_array( $stats ) ? $stats : array() );
    }

    private static function normalize( array $input ): array {
        $backend = isset( $input['backend'] ) && is_string( $input['backend'] ) ? sanitize_key( $input['backend'] ) : 'auto';
        if ( ! in_array( $backend, array( 'auto', 'memcached' ), true ) ) { throw new RuntimeException( 'درایور PHP از نوع Memcached لازم است.' ); }
        $host = isset( $input['host'] ) && is_string( $input['host'] ) ? trim( wp_unslash( $input['host'] ) ) : '';
        if ( $host === '' || strlen( $host ) > 255 || preg_match( '/[\x00-\x20\x7f]/', $host ) ) { throw new RuntimeException( 'آدرس سرور معتبر نیست.' ); }
        $socket = $host[0] === '/';
        if ( ! $socket && ! preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9.:-]*$/D', $host ) ) { throw new RuntimeException( 'نام میزبان، IP یا مسیر کامل سوکت یونیکس را وارد کنید؛ آدرس وب با http/https معتبر نیست.' ); }
        $raw_port = $input['port'] ?? '';
        if ( ! is_scalar( $raw_port ) || ! preg_match( '/^[0-9]{1,5}$/D', (string) $raw_port ) ) { throw new RuntimeException( 'پورت باید یک عدد معتبر باشد.' ); }
        $port = (int) $raw_port;
        if ( $socket ? $port !== 0 : ( $port < 1 || $port > 65535 ) ) { throw new RuntimeException( 'برای اتصال شبکه پورت ۱ تا ۶۵۵۳۵ و برای سوکت یونیکس پورت صفر را وارد کنید.' ); }
        return array( 'backend' => $backend, 'host' => $host, 'port' => $port, 'timeout_ms' => 250 );
    }

    private static function configuration( array $settings, bool $new_namespace ): array {
        $namespace = $settings['namespace'] ?? '';
        if ( $new_namespace || ! is_string( $namespace ) || ! preg_match( '/^[a-f0-9]{32}$/D', $namespace ) ) { $namespace = bin2hex( random_bytes( 16 ) ); }
        return array( 'version' => 1, 'enabled' => true, 'backend' => $settings['backend'], 'host' => $settings['host'], 'port' => (int) $settings['port'], 'namespace' => $namespace, 'timeout_ms' => (int) $settings['timeout_ms'], 'plugin_directory' => dirname( plugin_basename( AVAN_OBJECT_CACHE_PLUGIN_FILE ) ) );
    }

    private static function probe( array $config ): string {
        require_once self::directory() . '/includes/class-avan-cache-backend.php';
        if ( defined( 'AVAN_OBJECT_CACHE_USERNAME' ) ) { $config['username'] = AVAN_OBJECT_CACHE_USERNAME; }
        if ( defined( 'AVAN_OBJECT_CACHE_PASSWORD' ) ) { $config['password'] = AVAN_OBJECT_CACHE_PASSWORD; }
        $backend = Avan_Cache_Backend::connect( $config );
        if ( ! $backend ) { throw new RuntimeException( 'اتصال برقرار نشد. افزونهٔ PHP از نوع Memcached، فعال بودن سرویس و آدرس و پورت اختصاص‌داده‌شدهٔ هاست را بررسی کنید. افزونهٔ قدیمی Memcache به‌تنهایی پشتیبانی نمی‌شود.' ); }
        if ( ! $backend->probe() ) {
            $diagnostic = method_exists( $backend, 'probe_diagnostics' ) ? $backend->probe_diagnostics() : array();
            $symbol = $diagnostic['symbol'] ?? '';
            $message = 'تست سرویس Memcached موفق نبود.';
            if ( in_array( $symbol, array( 'RES_CONNECTION_FAILURE', 'RES_NO_SERVERS', 'RES_SERVER_MARKED_DEAD', 'RES_SERVER_TEMPORARILY_DISABLED', 'RES_ERRNO', 'RES_WRITE_FAILURE', 'RES_READ_FAILURE' ), true ) ) {
                $message = 'اتصال به سرویس در این نشانی برقرار نشد یا ارتباط قطع شد. آدرس و پورت یا مسیر سوکت اختصاصی Memcached را از هاست بگیرید.';
            } elseif ( $symbol === 'RES_TIMEOUT' ) {
                $message = 'پاسخ سرویس در مهلت مقرر نرسید. آدرس سرویس و دسترس‌پذیری آن را با هاست بررسی کنید.';
            } elseif ( $symbol === 'RES_HOST_LOOKUP_FAILURE' ) {
                $message = 'نام میزبان سرویس به آدرس شبکه تبدیل نشد. نام سرور اعلام‌شده توسط هاست را بررسی کنید.';
            } elseif ( in_array( $symbol, array( 'RES_AUTH_FAILURE', 'RES_AUTH_PROBLEM', 'RES_AUTH_CONTINUE' ), true ) ) {
                $message = 'احراز هویت Memcached موفق نبود. مشخصات SASL و روش اتصال موردنیاز را از هاست بگیرید.';
            } elseif ( $symbol === 'RES_PROTOCOL_ERROR' ) {
                $message = 'پاسخ این نشانی با پروتکل موردنیاز Memcached سازگار نبود. آدرس سرویس و تنظیم احراز هویت را با هاست بررسی کنید.';
            }
            $stages = array( 'random' => 'ساخت کلید آزمایشی', 'write' => 'نوشتن', 'read' => 'خواندن', 'add_collision' => 'کلید تکراری', 'replace' => 'جایگزینی', 'cas_read' => 'خواندن CAS', 'cas_write' => 'نوشتن CAS', 'cas_collision' => 'تداخل CAS', 'cas_verify' => 'تأیید CAS', 'delete' => 'حذف', 'delete_verify' => 'تأیید حذف' );
            if ( isset( $stages[ $diagnostic['stage'] ?? '' ] ) ) { $message .= ' مرحله: ' . $stages[ $diagnostic['stage'] ] . '.'; }
            if ( isset( $diagnostic['code'] ) ) { $message .= ' کد سرویس: ' . (int) $diagnostic['code'] . ( $symbol !== '' ? ' (' . $symbol . ')' : '' ) . '.'; }
            if ( ! empty( $diagnostic['message'] ) ) { $message .= ' ' . sanitize_text_field( $diagnostic['message'] ); }
            throw new RuntimeException( $message );
        }
        return $backend->name();
    }

    private static function file_changes_allowed(): void {
        if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'avan-object-cache' ) ) { throw new RuntimeException( 'تغییر فایل‌ها در پیکربندی وردپرس غیرفعال است.' ); }
        if ( ! is_dir( WP_CONTENT_DIR ) || ! is_writable( WP_CONTENT_DIR ) ) { throw new RuntimeException( 'پوشهٔ wp-content قابل نوشتن نیست. دسترسی نوشتن را از هاست بررسی کنید.' ); }
    }

    /** Remove only transient cache options, through the API to invalidate alloptions correctly. */
    private static function clear_database_transients(): void {
        global $wpdb;
        $names = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like( '_transient_' ) . '%',
            $wpdb->esc_like( '_site_transient_' ) . '%'
        ) );
        foreach ( $names as $name ) { delete_option( $name ); }
    }

    /** Complete bytes are prepared next to the destination and then renamed. */
    private static function atomic_write( string $path, string $bytes ): void {
        $temporary = dirname( $path ) . '/.avan-object-cache-' . bin2hex( random_bytes( 12 ) ) . '.tmp';
        try {
            $written = file_put_contents( $temporary, $bytes, LOCK_EX );
            if ( $written !== strlen( $bytes ) ) { throw new RuntimeException( 'نوشتن کامل فایل تنظیمات ممکن نشد.' ); }
            @chmod( $temporary, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
            if ( ! @rename( $temporary, $path ) ) { throw new RuntimeException( 'جایگزینی اتمی فایل کش ممکن نشد. دسترسی فایل‌ها را بررسی کنید.' ); }
            clearstatcache( true, $path );
        } finally {
            if ( is_file( $temporary ) ) { @unlink( $temporary ); }
        }
    }

    private static function with_lock( callable $callback ): void {
        $path = WP_CONTENT_DIR . '/.avan-object-cache-admin.lock';
        if ( is_link( $path ) ) { throw new RuntimeException( 'فایل قفل مدیریت قابل استفاده نیست.' ); }
        $handle = @fopen( $path, 'c' );
        if ( ! $handle || ! flock( $handle, LOCK_EX | LOCK_NB ) ) { if ( is_resource( $handle ) ) { fclose( $handle ); } throw new RuntimeException( 'عملیات دیگری در حال اجراست؛ کمی بعد دوباره تلاش کنید.' ); }
        try { $callback(); } finally { flock( $handle, LOCK_UN ); fclose( $handle ); }
    }

    public static function enable( array $connection ): string {
        if ( is_multisite() ) { throw new RuntimeException( 'این نسخه روی وردپرس شبکه فعال نمی‌شود.' ); }
        if ( defined( 'AVAN_OBJECT_CACHE_DISABLED' ) && AVAN_OBJECT_CACHE_DISABLED ) { throw new RuntimeException( 'ثابت AVAN_OBJECT_CACHE_DISABLED فعال است. ابتدا آن را از پیکربندی بردارید.' ); }
        self::file_changes_allowed();
        $connection = self::normalize( $connection );
        $old = self::settings();
        $config = self::configuration( array_merge( $old, $connection ), true );
        $backend_name = self::probe( $config );
        self::with_lock( static function() use ( $old, $config ): void {
            $dropin = self::dropin_path(); $config_path = self::config_path();
            if ( ( file_exists( $dropin ) || is_link( $dropin ) ) && ! self::owned( $dropin, self::DROPIN_MARKER, $old['dropin_sha256'] ) ) { throw new RuntimeException( 'فایل object-cache.php متعلق به افزونهٔ دیگری است؛ برای جلوگیری از تداخل جایگزین نمی‌شود. ابتدا آبجکت‌کش قبلی را از ابزار خودش غیرفعال کنید.' ); }
            if ( ( file_exists( $config_path ) || is_link( $config_path ) ) && ! self::owned( $config_path, self::CONFIG_MARKER, $old['config_sha256'] ) ) { throw new RuntimeException( 'فایل تنظیمات همنام و ناشناخته وجود دارد؛ جایگزینی انجام نشد.' ); }
            if ( class_exists( 'Avan_Cache_Guard' ) && Avan_Cache_Guard::is_tripped() && empty( Avan_Cache_Guard::status()['owned'] ) ) { throw new RuntimeException( 'فایل توقف اضطراری ناشناخته است؛ فعال‌سازی برای جلوگیری از حذف فایل دیگری متوقف شد.' ); }
            $template = self::directory() . '/drop-in-loader.php';
            $loader = is_readable( $template ) ? file_get_contents( $template ) : false;
            if ( ! is_string( $loader ) || strpos( $loader, self::DROPIN_MARKER ) === false ) { throw new RuntimeException( 'فایل راه‌انداز کش در بستهٔ افزونه وجود ندارد یا معتبر نیست.' ); }
            $config_bytes = "<?php\n/** " . self::CONFIG_MARKER . " — managed by Avan Object Cache. */\ndefined( 'ABSPATH' ) || exit;\nreturn " . var_export( $config, true ) . ";\n";
            $previous_config = is_file( $config_path ) ? file_get_contents( $config_path ) : null;
            $previous_dropin = is_file( $dropin ) ? file_get_contents( $dropin ) : null;
            $new_settings = array_merge( self::settings(), $config, array( 'dropin_sha256' => hash( 'sha256', $loader ), 'config_sha256' => hash( 'sha256', $config_bytes ) ) );
            try {
                self::atomic_write( $config_path, $config_bytes );
                // Recheck immediately before replacing the drop-in; never overwrite a foreign owner.
                if ( ( file_exists( $dropin ) || is_link( $dropin ) ) && ! self::owned( $dropin, self::DROPIN_MARKER, $old['dropin_sha256'] ) ) { throw new RuntimeException( 'مالک فایل object-cache.php در زمان عملیات تغییر کرده است؛ عملیات متوقف شد.' ); }
                self::atomic_write( $dropin, $loader );
                update_option( self::OPTION, $new_settings, false );
                $stored = self::settings();
                if ( $stored['config_sha256'] !== $new_settings['config_sha256'] ) { throw new RuntimeException( 'ثبت تنظیمات پایدار افزونه انجام نشد.' ); }
                self::clear_database_transients();
                if ( class_exists( 'Avan_Cache_Guard' ) && ! Avan_Cache_Guard::clear() ) { throw new RuntimeException( 'برداشتن توقف اضطراری ممکن نشد؛ کش دائمی فعال نشده است.' ); }
                delete_option( 'avan_object_cache_cleanup_error' );
            } catch ( Throwable $error ) {
                if ( is_file( $dropin ) && hash_equals( hash( 'sha256', $loader ), (string) hash_file( 'sha256', $dropin ) ) ) {
                    if ( is_string( $previous_dropin ) ) { self::atomic_write( $dropin, $previous_dropin ); } else { @unlink( $dropin ); }
                }
                if ( is_file( $config_path ) && hash_equals( hash( 'sha256', $config_bytes ), (string) hash_file( 'sha256', $config_path ) ) ) {
                    if ( is_string( $previous_config ) ) { self::atomic_write( $config_path, $previous_config ); } else { @unlink( $config_path ); }
                }
                update_option( self::OPTION, $old, false );
                throw $error;
            }
        } );
        return $backend_name;
    }

    public static function disable(): void {
        $settings = self::settings();
        $dropin = self::dropin_path(); $config_path = self::config_path();
        $owns_dropin = self::owned( $dropin, self::DROPIN_MARKER, $settings['dropin_sha256'] );
        $owns_config = self::owned( $config_path, self::CONFIG_MARKER, $settings['config_sha256'] );
        if ( ! $owns_dropin && ! $owns_config ) { return; }
        self::file_changes_allowed();
        self::with_lock( static function() use ( $settings, $dropin, $config_path ): void {
            if ( self::owned( $dropin, self::DROPIN_MARKER, $settings['dropin_sha256'] ) && ! @unlink( $dropin ) ) { throw new RuntimeException( 'حذف راه‌انداز کش ممکن نشد. برای قطع اضطراری نام فایل wp-content/object-cache.php را تغییر دهید.' ); }
            if ( self::owned( $config_path, self::CONFIG_MARKER, $settings['config_sha256'] ) && ! @unlink( $config_path ) ) { throw new RuntimeException( 'حذف فایل تنظیمات ممکن نشد؛ راه‌انداز کش قطع شده است.' ); }
            self::clear_database_transients();
            if ( class_exists( 'Avan_Cache_Guard' ) ) { Avan_Cache_Guard::clear(); }
            $settings['enabled'] = false;
            $settings['dropin_sha256'] = '';
            $settings['config_sha256'] = '';
            update_option( self::OPTION, $settings, false );
            delete_option( 'avan_object_cache_cleanup_error' );
        } );
    }

    public static function handle_action(): void {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html( 'مجوز مدیریت این تنظیمات را ندارید.' ), '', array( 'response' => 403 ) ); }
        check_admin_referer( 'avan_object_cache_manage' );
        $message = ''; $type = 'success';
        try {
            $operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( $_POST['operation'] ) : '';
            if ( is_multisite() ) { throw new RuntimeException( 'این نسخه برای وردپرس تک‌سایته است.' ); }
            if ( $operation === 'disable' ) {
                self::disable(); $message = 'آبجکت‌کش آوان قطع شد. وردپرس از درخواست بعدی با کش عادی خود ادامه می‌دهد.';
            } elseif ( $operation === 'flush' ) {
                global $wp_object_cache;
                if ( ! is_object( $wp_object_cache ) || ! is_a( $wp_object_cache, 'Avan_Object_Cache' ) || ! wp_using_ext_object_cache() || ! $wp_object_cache->is_persistent() || ! $wp_object_cache->flush() || ! $wp_object_cache->is_persistent() ) { throw new RuntimeException( 'پاک‌سازی انجام نشد؛ اتصال فعال آبجکت‌کش آوان را بررسی کنید.' ); }
                $message = 'فقط آبجکت‌کش همین نصب پاک‌سازی شد. اطلاعات اصلی سایت تغییر نکرد.';
            } elseif ( in_array( $operation, array( 'test', 'enable' ), true ) ) {
                $connection = self::normalize( $_POST );
                if ( $operation === 'test' ) {
                    $config = self::configuration( array_merge( self::settings(), $connection ), false );
                    $name = self::probe( $config );
                    update_option( self::OPTION, array_merge( self::settings(), $connection ), false );
                    $message = 'تست واقعی خواندن، نوشتن، برخورد کلید و حذف با ' . $name . ' موفق بود. برای استفادهٔ دائمی، دکمهٔ فعال‌سازی را بزنید.';
                } else {
                    $name = self::enable( $connection );
                    $message = 'راه‌انداز آبجکت‌کش با اتصال تأییدشدهٔ ' . $name . ' نصب شد. وضعیت اتصال درخواست تازه در پایین نمایش داده می‌شود.';
                }
            } else { throw new RuntimeException( 'عملیات معتبر نیست.' ); }
        } catch ( Throwable $error ) { $message = $error->getMessage(); $type = 'error'; }
        // Options remain database-backed across a native/persistent cache transition.
        update_option( 'avan_object_cache_notice_' . get_current_user_id(), array( 'type' => $type, 'message' => $message, 'expires' => time() + 90 ), false );
        wp_safe_redirect( admin_url( 'options-general.php?page=avan-object-cache' ) );
        exit;
    }

    public static function page(): void {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html( 'مجوز مشاهدهٔ این صفحه را ندارید.' ) ); }
        $settings = self::settings(); $status = self::status();
        $notice = get_option( 'avan_object_cache_notice_' . get_current_user_id(), false );
        delete_option( 'avan_object_cache_notice_' . get_current_user_id() );
        if ( ! is_array( $notice ) || (int) ( $notice['expires'] ?? 0 ) < time() ) { $notice = false; }
        $cleanup = get_option( 'avan_object_cache_cleanup_error', '' );
        $label = $status['persistent'] ? 'فعال و متصل' : ( $status['installed'] ? 'راه‌انداز نصب است؛ اتصال دائمی برقرار نیست' : 'غیرفعال' );
        ?>
        <div class="wrap avan-object-cache" dir="rtl">
            <h1>آبجکت‌کش آوان</h1>
            <p class="avan-object-cache__intro">نتیجهٔ درخواست‌های تکراری وردپرس را در سرویس Memcached نگه می‌دارد تا مراجعه به دیتابیس کمتر شود. فعال‌سازی افزونه به‌تنهایی کش دائمی را راه نمی‌اندازد؛ اتصال باید آزمایش و تأیید شود.</p>
            <?php if ( is_array( $notice ) ) : ?><div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> inline"><p><?php echo esc_html( $notice['message'] ); ?></p></div><?php endif; ?>
            <?php if ( $cleanup ) : ?><div class="notice notice-error inline"><p><?php echo esc_html( $cleanup ); ?></p></div><?php endif; ?>
            <?php if ( $status['foreign'] ) : ?><div class="notice notice-warning inline"><p>فایل object-cache.php متعلق به ابزار دیگری است. این افزونه آن را تغییر نمی‌دهد؛ برای استفاده، آبجکت‌کش قبلی را از تنظیمات همان ابزار قطع کنید.</p></div><?php endif; ?>
            <?php if ( $status['disabled'] ) : ?><div class="notice notice-warning inline"><p>ثابت AVAN_OBJECT_CACHE_DISABLED فعال است و کش دائمی را به‌صورت اضطراری دور می‌زند.</p></div><?php endif; ?>
            <?php if ( $status['latched'] ) : ?><div class="notice notice-warning inline"><p>پس از قطع اتصال یا توقف اضطراری، کش دائمی متوقف مانده تا اطلاعات قدیمی دوباره استفاده نشود. اتصال را بررسی کنید و «تست و فعال‌سازی آبجکت‌کش» را بزنید؛ فضای کش تازه ساخته می‌شود.</p></div><?php endif; ?>
            <?php if ( is_multisite() ) : ?><div class="notice notice-error inline"><p>نسخهٔ فعلی برای نصب تک‌سایته است و فعال‌سازی روی شبکه پشتیبانی نمی‌شود.</p></div><?php endif; ?>
            <section class="avan-object-cache__card" aria-labelledby="avan-object-cache-status">
                <h2 id="avan-object-cache-status">وضعیت فعلی: <span class="avan-object-cache__status <?php echo $status['persistent'] ? 'is-active' : ''; ?>"><?php echo esc_html( $label ); ?></span></h2>
                <dl class="avan-object-cache__facts"><div><dt>افزونهٔ PHP Memcached</dt><dd><?php echo class_exists( 'Memcached' ) ? 'نصب است' : 'نصب نیست؛ از هاست بخواهید فعال کند'; ?></dd></div></dl>
                <p>وجود افزونهٔ PHP، فعال بودن سرویس را تضمین نمی‌کند. تست زیر خواندن و نوشتن واقعی را بررسی می‌کند. در قطع سرویس، وردپرس باید با کش حافظهٔ همان درخواست ادامه دهد؛ وضعیت سلامت سایت پنهان نمی‌شود.</p>
                <?php if ( $status['persistent'] && $status['stats'] ) : ?><p class="description">آمار زیر فقط مربوط به همین درخواست مدیریت است، نه مجموع بازدیدهای سایت.</p><dl class="avan-object-cache__facts"><?php foreach ( array( 'hits' => 'پاسخ از کش', 'misses' => 'کلید پیدا نشده' ) as $key => $title ) : if ( isset( $status['stats'][ $key ] ) ) : ?><div><dt><?php echo esc_html( $title ); ?></dt><dd><?php echo esc_html( (string) $status['stats'][ $key ] ); ?></dd></div><?php endif; endforeach; ?></dl><?php endif; ?>
            </section>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="avan-object-cache__card">
                <input type="hidden" name="action" value="avan_object_cache_manage">
                <?php wp_nonce_field( 'avan_object_cache_manage' ); ?>
                <h2>اتصال به سرویس هاست</h2>
                <table class="form-table" role="presentation"><tbody>
                    <tr><th scope="row"><label for="avan-object-cache-backend">درایور PHP</label></th><td><select id="avan-object-cache-backend" name="backend"><?php foreach ( array( 'auto' => 'انتخاب خودکار Memcached', 'memcached' => 'Memcached' ) as $value => $title ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['backend'], $value ); ?>><?php echo esc_html( $title ); ?></option><?php endforeach; ?></select><p class="description">درایور Memcached برای عملیات اتمی لازم است؛ افزونهٔ قدیمی Memcache به‌تنهایی پشتیبانی نمی‌شود.</p></td></tr>
                    <tr><th scope="row"><label for="avan-object-cache-host">آدرس سرور یا سوکت</label></th><td><input class="regular-text" dir="ltr" id="avan-object-cache-host" name="host" type="text" value="<?php echo esc_attr( $settings['host'] ); ?>" maxlength="255" required autocomplete="off"><p class="description">مثلاً <code dir="ltr">127.0.0.1</code>؛ برای سوکت، مسیر کامل مانند <code dir="ltr">/run/memcached.sock</code>. مقدار درست را از هاست بگیرید.</p></td></tr>
                    <tr><th scope="row"><label for="avan-object-cache-port">پورت</label></th><td><input class="small-text" dir="ltr" id="avan-object-cache-port" name="port" type="number" min="0" max="65535" value="<?php echo esc_attr( (string) $settings['port'] ); ?>" required><p class="description">معمولاً 11211؛ برای سوکت یونیکس صفر.</p></td></tr>
                </tbody></table>
                <p class="avan-object-cache__buttons"><button class="button button-secondary" type="submit" name="operation" value="test" <?php disabled( is_multisite() ); ?>>تست اتصال</button><button class="button button-primary" type="submit" name="operation" value="enable" <?php disabled( $status['foreign'] || $status['disabled'] || is_multisite() ); ?>>تست و فعال‌سازی آبجکت‌کش</button></p>
                <p class="description">فعال‌سازی فقط پس از تست موفق همین تنظیمات انجام می‌شود. هر فعال‌سازی فضای کش تازه‌ای می‌سازد تا داده‌های دورهٔ غیرفعال بودن دوباره استفاده نشوند.</p>
                <hr>
                <h2>مدیریت کش</h2>
                <p class="avan-object-cache__buttons"><button class="button" type="submit" name="operation" value="flush" <?php disabled( ! $status['persistent'] ); ?>>پاک‌سازی آبجکت‌کش همین سایت</button><button class="button" type="submit" name="operation" value="disable" <?php disabled( ! $status['installed'] && ! is_file( self::config_path() ) ); ?>>قطع آبجکت‌کش آوان</button></p>
                <p>پاک‌سازی روی داده‌های اصلی سایت و کش برنامه‌های دیگر سرور اثر ندارد. کش HTML فروشگاه و تنظیمات آن مستقل باقی می‌مانند.</p>
            </form>
            <section class="avan-object-cache__card"><h2>قطع اضطراری و اتصال دارای رمز</h2><p>برای قطع اضطراری، این ثابت را قبل از خط پایان تنظیمات <code>wp-config.php</code> قرار دهید:</p><pre dir="ltr"><code>define( 'AVAN_OBJECT_CACHE_DISABLED', true );</code></pre><p>اگر هاست احراز هویت SASL می‌خواهد، درایور Memcached و پشتیبانی SASL لازم است. نام کاربری و رمز را فقط در <code>wp-config.php</code> با ثابت‌های <code>AVAN_OBJECT_CACHE_USERNAME</code> و <code>AVAN_OBJECT_CACHE_PASSWORD</code> تنظیم کنید. رمز در این صفحه نمایش داده یا ذخیره نمی‌شود.</p></section>
        </div>
        <?php
    }
}
