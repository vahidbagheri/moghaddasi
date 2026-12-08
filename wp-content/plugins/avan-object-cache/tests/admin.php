<?php
/** CLI-only lifecycle tests; real site files, settings and cache service are never touched. */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 403 ); exit; }

$fixture = __DIR__ . '/tmp/admin-' . bin2hex( random_bytes( 8 ) );
$plugin = $fixture . '/content/plugins/avan-object-cache';
mkdir( $plugin . '/includes', 0777, true );
define( 'ABSPATH', $fixture . '/wordpress/' );
define( 'WP_CONTENT_DIR', $fixture . '/content' );
define( 'AVAN_OBJECT_CACHE_PLUGIN_FILE', $plugin . '/avan-object-cache.php' );
define( 'AVAN_OBJECT_CACHE_VERSION', '1.0.0' );
copy( dirname( __DIR__ ) . '/includes/class-avan-cache-admin.php', $plugin . '/includes/class-avan-cache-admin.php' );
copy( dirname( __DIR__ ) . '/drop-in-loader.php', $plugin . '/drop-in-loader.php' );
file_put_contents( $plugin . '/includes/class-avan-cache-backend.php', '<?php /* Backend is controlled by this CLI test. */' );
$GLOBALS['test_options'] = array();
$GLOBALS['test_probe_connect'] = true;
$GLOBALS['test_probe_readwrite'] = true;
$GLOBALS['test_probe_calls'] = 0;
$GLOBALS['test_allow_files'] = true;
$GLOBALS['test_network'] = false;
$GLOBALS['test_guard_order'] = array();
$GLOBALS['test_guard_enable'] = false;
$GLOBALS['test_ext'] = false;
$GLOBALS['test_admin_cap'] = true;
$GLOBALS['test_nonce'] = true;

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function plugin_basename( $path ) { return basename( dirname( $path ) ) . '/' . basename( $path ); }
function is_multisite() { return $GLOBALS['test_network']; }
function wp_die( $message ) { throw new RuntimeException( $message ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value ); }
function get_option( $key, $default = false ) { return $GLOBALS['test_options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['test_options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['test_options'][ $key ] ); return true; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function wp_unslash( $value ) { return stripslashes( $value ); }
function wp_is_file_mod_allowed( $context ) { return $GLOBALS['test_allow_files']; }
function wp_using_ext_object_cache() { return $GLOBALS['test_ext']; }
function current_user_can( ...$args ) { return $GLOBALS['test_admin_cap']; }
function check_admin_referer( $action ) { if ( ! $GLOBALS['test_nonce'] ) { throw new RuntimeException( 'Invalid nonce' ); } }

final class Avan_Test_WPDB {
    public string $options = 'test_options';
    public function esc_like( string $value ): string { return addcslashes( $value, '_%\\' ); }
    public function prepare( string $sql, ...$args ): string { $GLOBALS['test_transient_query'] = array( $sql, $args ); return $sql; }
    public function get_col( string $sql ): array {
        return array_values( array_filter( array_keys( $GLOBALS['test_options'] ), static fn( $name ) => strpos( $name, '_transient_' ) === 0 || strpos( $name, '_site_transient_' ) === 0 ) );
    }
}
$GLOBALS['wpdb'] = new Avan_Test_WPDB();

final class Avan_Cache_Backend {
    public static function connect( array $config ): ?self { $GLOBALS['test_probe_calls']++; $GLOBALS['test_probe_config'] = $config; return $GLOBALS['test_probe_connect'] ? new self() : null; }
    public function probe(): bool { return $GLOBALS['test_probe_readwrite']; }
    public function probe_diagnostics(): array { return $GLOBALS['test_probe_details'] ?? array(); }
    public function name(): string { return 'Memcached'; }
}

final class Avan_Cache_Guard {
    public static function path(): string { return WP_CONTENT_DIR . '/avan-object-cache-disabled.php'; }
    public static function is_tripped(): bool { return file_exists( self::path() ); }
    public static function status(): array { return array( 'owned' => self::is_tripped() && file_get_contents( self::path() ) === 'owned-latch' ); }
    public static function clear(): bool {
        if ( $GLOBALS['test_guard_enable'] ) {
            $config_path = WP_CONTENT_DIR . '/avan-object-cache-config.php';
            $loader_path = WP_CONTENT_DIR . '/object-cache.php';
            $stored = get_option( 'avan_object_cache_settings', array() );
            $GLOBALS['test_guard_order'][] = is_file( $config_path ) && is_file( $loader_path ) && ! empty( $stored['config_sha256'] ) && hash_file( 'sha256', $config_path ) === $stored['config_sha256'];
        }
        if ( ! self::is_tripped() ) { return true; }
        if ( ! self::status()['owned'] ) { return false; }
        return unlink( self::path() );
    }
}

final class Avan_Object_Cache {
    public bool $persistent = true;
    public function is_persistent(): bool { return $this->persistent; }
    public function diagnostics(): array { return array( 'hits' => 3, 'misses' => 2 ); }
}
require $plugin . '/includes/class-avan-cache-admin.php';
$checks = 0;
$skipped = array();
$assert = static function( bool $condition, string $message ) use ( &$checks ): void { if ( ! $condition ) { throw new RuntimeException( $message ); } $checks++; };
$reject = static function( callable $callback, string $message ) use ( $assert ): void { try { $callback(); } catch ( Throwable $error ) { $assert( true, $message ); return; } $assert( false, $message ); };
$connection = array( 'backend' => 'auto', 'host' => '127.0.0.1', 'port' => 11211 );
$dropin = WP_CONTENT_DIR . '/object-cache.php';
$config_path = WP_CONTENT_DIR . '/avan-object-cache-config.php';
$remove_fixture = static function( string $directory ) use ( $fixture, &$remove_fixture ): void {
    $actual = realpath( $directory ); $root = realpath( $fixture );
    if ( $actual === false || $root === false || ( $actual !== $root && strpos( $actual, $root . DIRECTORY_SEPARATOR ) !== 0 ) ) { throw new RuntimeException( 'Unsafe fixture cleanup path.' ); }
    foreach ( scandir( $directory ) as $name ) {
        if ( $name === '.' || $name === '..' ) { continue; }
        $path = $directory . '/' . $name;
        if ( is_dir( $path ) && ! is_link( $path ) ) { $remove_fixture( $path ); } else { unlink( $path ); }
    }
    rmdir( $directory );
};
$report = array();
try {
    $GLOBALS['test_options']['active_plugins'] = array( 'unrelated/plugin.php', 'avan-object-cache/drop-in-loader.php', 'avan-object-cache/avan-object-cache.php' );
    Avan_Cache_Admin::migrate_legacy_entry();
    $assert( $GLOBALS['test_options']['active_plugins'] === array( 'unrelated/plugin.php', 'avan-object-cache/avan-object-cache.php' ), 'Legacy template entry migrates to one real plugin and preserves unrelated plugins.' );
    $GLOBALS['test_options'] = array();
    $GLOBALS['test_admin_cap'] = false;
    $reject( static fn() => Avan_Cache_Admin::handle_action(), 'Missing manage_options rejected before action.' );
    $GLOBALS['test_admin_cap'] = true; $GLOBALS['test_nonce'] = false;
    $reject( static fn() => Avan_Cache_Admin::handle_action(), 'Invalid admin nonce rejected before action.' );
    $GLOBALS['test_nonce'] = true;
    Avan_Cache_Admin::activate();
    $assert( ! file_exists( $dropin ) && ! file_exists( $config_path ) && $GLOBALS['test_probe_calls'] === 0, 'Activation does not install or connect.' );
    $GLOBALS['test_probe_connect'] = false;
    $reject( static fn() => Avan_Cache_Admin::enable( $connection ), 'Connection failure blocks enabling.' );
    $assert( ! file_exists( $dropin ) && ! file_exists( $config_path ) && ! $GLOBALS['test_options'], 'Connection failure leaves files and options unchanged.' );
    $GLOBALS['test_probe_connect'] = true; $GLOBALS['test_probe_readwrite'] = false;
    $GLOBALS['test_probe_details'] = array( 'stage' => 'write', 'code' => 3, 'symbol' => 'RES_CONNECTION_FAILURE', 'message' => 'CONNECTION FAILURE' );
    $diagnostic_error = '';
    try { Avan_Cache_Admin::enable( $connection ); } catch ( RuntimeException $error ) { $diagnostic_error = $error->getMessage(); }
    $assert( strpos( $diagnostic_error, 'RES_CONNECTION_FAILURE' ) !== false && strpos( $diagnostic_error, 'CONNECTION FAILURE' ) !== false && strpos( $diagnostic_error, 'نوشتن' ) !== false, 'Connection diagnostics expose stage and native failure reason to administrator.' );
    unset( $GLOBALS['test_probe_details'] );
    $reject( static fn() => Avan_Cache_Admin::enable( $connection ), 'Failed data probe blocks enabling.' );
    $assert( ! file_exists( $dropin ) && ! file_exists( $config_path ), 'Failed probe leaves no files.' );
    $GLOBALS['test_probe_readwrite'] = true;
    $GLOBALS['test_options'] = array( '_transient_old' => 'old', '_transient_timeout_old' => 123, '_site_transient_old' => 'old-site', '_site_transient_timeout_old' => 123, 'ordinary_option' => 'keep', 'my_transient_option' => 'keep' );
    file_put_contents( Avan_Cache_Guard::path(), 'owned-latch' );
    $GLOBALS['test_guard_enable'] = true;
    $assert( Avan_Cache_Admin::enable( $connection ) === 'Memcached', 'Successful fresh probe installs loader.' );
    $settings = Avan_Cache_Admin::settings(); $first_namespace = $settings['namespace'];
    $assert( is_file( $dropin ) && is_file( $config_path ), 'Both early files exist.' );
    $assert( hash_file( 'sha256', $dropin ) === hash_file( 'sha256', $plugin . '/drop-in-loader.php' ), 'Installed loader is exact packaged bytes.' );
    $assert( preg_match( '/^[a-f0-9]{32}$/D', $first_namespace ) === 1, 'Namespace is random 128-bit hex.' );
    $config = require $config_path;
    $assert( $config['namespace'] === $first_namespace && $config['plugin_directory'] === 'avan-object-cache', 'Early config matches persisted installation.' );
    $assert( ! Avan_Cache_Guard::is_tripped() && $GLOBALS['test_guard_order'] === array( true ), 'Latch clear occurs only after complete files and persisted metadata.' );
    $assert( get_option( 'ordinary_option' ) === 'keep' && get_option( 'my_transient_option' ) === 'keep', 'Ordinary options remain intact.' );
    $assert( get_option( '_transient_old' ) === false && get_option( '_site_transient_old' ) === false && get_option( '_transient_timeout_old' ) === false && get_option( '_site_transient_timeout_old' ) === false, 'Only old transient values and timeouts are invalidated.' );
    $assert( $GLOBALS['test_transient_query'][1] === array( '\\_transient\\_%', '\\_site\\_transient\\_%' ), 'Transient SQL LIKE underscores are escaped.' );
    $before_calls = $GLOBALS['test_probe_calls'];
    Avan_Cache_Admin::enable( $connection );
    $assert( Avan_Cache_Admin::settings()['namespace'] !== $first_namespace && $GLOBALS['test_probe_calls'] === $before_calls + 1, 'Every reenable freshly tests and rotates namespace.' );
    $saved_config = file_get_contents( $config_path ); $saved_loader = file_get_contents( $dropin );
    file_put_contents( $dropin, '<?php /* foreign owner */' );
    $reject( static fn() => Avan_Cache_Admin::enable( $connection ), 'Foreign drop-in blocks installation.' );
    $assert( file_get_contents( $dropin ) === '<?php /* foreign owner */' && file_get_contents( $config_path ) === $saved_config, 'Foreign drop-in and existing config unchanged.' );
    file_put_contents( $dropin, $saved_loader ); file_put_contents( $config_path, '<?php /* foreign config */' );
    $reject( static fn() => Avan_Cache_Admin::enable( $connection ), 'Foreign config blocks installation.' );
    $assert( file_get_contents( $config_path ) === '<?php /* foreign config */' && file_get_contents( $dropin ) === $saved_loader, 'Foreign config preserved.' );
    file_put_contents( $config_path, $saved_config ); file_put_contents( Avan_Cache_Guard::path(), 'foreign latch' );
    $reject( static fn() => Avan_Cache_Admin::enable( $connection ), 'Foreign latch is never removed.' );
    $assert( file_get_contents( Avan_Cache_Guard::path() ) === 'foreign latch', 'Foreign latch bytes unchanged.' );
    unlink( Avan_Cache_Guard::path() );
    $GLOBALS['test_allow_files'] = false;
    $reject( static fn() => Avan_Cache_Admin::enable( $connection ), 'File modification policy respected.' );
    $GLOBALS['test_allow_files'] = true;
    $reflect = new ReflectionMethod( 'Avan_Cache_Admin', 'normalize' ); $reflect->setAccessible( true );
    foreach ( array( array( 'backend' => 'memcache', 'host' => 'localhost', 'port' => 11211 ), array( 'backend' => 'auto', 'host' => 'https://example.com', 'port' => 11211 ), array( 'backend' => 'auto', 'host' => 'localhost', 'port' => 0 ), array( 'backend' => 'auto', 'host' => '/socket', 'port' => 11211 ), array( 'backend' => 'auto', 'host' => 'localhost', 'port' => '11211x' ) ) as $bad ) { $reject( static fn() => $reflect->invoke( null, $bad ), 'Invalid connection input rejected.' ); }
    $assert( $reflect->invoke( null, array( 'backend' => 'auto', 'host' => '/run/memcached.sock', 'port' => 0 ) )['port'] === 0, 'Unix socket accepts port zero.' );
    $GLOBALS['test_ext'] = true; $GLOBALS['wp_object_cache'] = new Avan_Object_Cache();
    $assert( Avan_Cache_Admin::status()['persistent'], 'Status reports genuine persistent engine.' );
    $GLOBALS['wp_object_cache']->persistent = false;
    $assert( ! Avan_Cache_Admin::status()['persistent'], 'Midrequest failed engine does not report active from native flag alone.' );
    $GLOBALS['test_guard_enable'] = false;
    Avan_Cache_Admin::disable();
    $assert( ! file_exists( $dropin ) && ! file_exists( $config_path ), 'Disable removes owned files.' );
    $assert( Avan_Cache_Admin::settings()['host'] === '127.0.0.1', 'Disable retains connection settings.' );
    file_put_contents( $dropin, '<?php /* foreign owner */' );
    Avan_Cache_Admin::disable();
    $assert( file_get_contents( $dropin ) === '<?php /* foreign owner */', 'Disable preserves unrelated drop-in.' );
    unlink( $dropin );
    $target = WP_CONTENT_DIR . '/foreign-target.php'; file_put_contents( $target, 'foreign-target' );
    if ( @symlink( $target, $dropin ) ) {
        $reject( static fn() => Avan_Cache_Admin::enable( $connection ), 'Symlink drop-in is foreign.' );
        $assert( is_link( $dropin ) && file_get_contents( $target ) === 'foreign-target', 'Symlink target never changed.' );
        unlink( $dropin );
    } else { $skipped[] = 'Symlink creation unsupported by current Windows privilege.'; }
    Avan_Cache_Admin::enable( $connection );
    Avan_Cache_Admin::uninstall();
    $assert( ! file_exists( $dropin ) && ! file_exists( $config_path ) && get_option( 'avan_object_cache_settings' ) === false, 'Uninstall cleans owned files and own settings.' );
    $assert( get_option( 'ordinary_option' ) === 'keep', 'Uninstall preserves ordinary settings.' );
    $before_calls = $GLOBALS['test_probe_calls'];
    define( 'AVAN_OBJECT_CACHE_DISABLED', true );
    $reject( static fn() => Avan_Cache_Admin::enable( $connection ), 'Emergency constant blocks enabling.' );
    $assert( $GLOBALS['test_probe_calls'] === $before_calls && ! file_exists( $dropin ), 'Emergency block does not connect or install.' );
    $GLOBALS['test_network'] = true;
    $reject( static fn() => Avan_Cache_Admin::activate( true ), 'Network activation rejected clearly.' );
    $report = array( 'ok' => true, 'assertions' => $checks, 'skipped' => $skipped );
} catch ( Throwable $error ) { $report = array( 'ok' => false, 'assertions' => $checks, 'error' => $error->getMessage(), 'trace' => $error->getTraceAsString() ); }
finally { $remove_fixture( $fixture ); }
echo json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
exit( $report['ok'] ? 0 : 1 );
