<?php
/** Fresh-process bootstrap/guard fixture; no WordPress database is loaded. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$scenario = $argv[1] ?? '';
$content = $argv[2] ?? '';
$plugin = dirname(__DIR__);
$wordpress = dirname($plugin, 3);
$checks = 0;
$assert = static function ($condition, string $message) use (&$checks): void {
    if (!$condition) { throw new RuntimeException($message); }
    $checks++;
};

if ($scenario === 'direct-loader' || $scenario === 'direct-guard') {
    require $scenario === 'direct-loader' ? $plugin . '/drop-in-loader.php' : $plugin . '/includes/class-avan-cache-guard.php';
    echo 'DIRECT_ACCESS_GUARD_FAILED';
    exit(1);
}

define('ABSPATH', $wordpress . '/');
define('WPINC', 'wp-includes');
define('WP_CONTENT_DIR', $content);
define('WP_PLUGIN_DIR', dirname($plugin));
define('MULTISITE', false);
$GLOBALS['_wp_using_ext_object_cache'] = false;
$GLOBALS['blog_id'] = 1;

if ($scenario === 'guard-lifecycle' || $scenario === 'guard-symlink') {
    require $plugin . '/includes/class-avan-cache-guard.php';
    $path = Avan_Cache_Guard::path();
    $assert(!Avan_Cache_Guard::is_tripped(), 'Guard initially clear.');
    if ($scenario === 'guard-symlink') {
        $target = $content . '/foreign-target.php';
        file_put_contents($target, 'foreign-target');
        if (!@symlink($target, $path)) {
            echo json_encode(['ok' => true, 'checks' => $checks, 'skipped' => 'OS does not permit creating a test symlink.']);
            exit;
        }
        $assert(Avan_Cache_Guard::is_tripped(), 'Symlink latches persistence.');
        $assert(!Avan_Cache_Guard::trip('test'), 'Trip refuses ownership of symlink.');
        $assert(!Avan_Cache_Guard::clear(), 'Clear refuses symlink.');
        $assert(is_link($path) && file_get_contents($target) === 'foreign-target', 'Symlink target remains untouched.');
        unlink($path);
        unlink($target);
    } else {
        $assert(Avan_Cache_Guard::trip('outage'), 'Own latch created.');
        $assert(Avan_Cache_Guard::is_tripped(), 'Own latch is active.');
        $status = Avan_Cache_Guard::status();
        $assert($status['owned'] && $status['tripped'] && $status['time'] > 0, 'Owned status is accurate.');
        $original = file_get_contents($path);
        $assert(Avan_Cache_Guard::trip('second'), 'Repeated trip is idempotent.');
        $assert(file_get_contents($path) === $original, 'Repeated trip does not rewrite first failure.');
        $assert(Avan_Cache_Guard::clear() && !Avan_Cache_Guard::is_tripped(), 'Owned latch clears.');
        $assert(Avan_Cache_Guard::clear(), 'Clear on absent latch succeeds.');
        $foreign = "<?php return 'foreign';\n";
        file_put_contents($path, $foreign);
        $assert(Avan_Cache_Guard::is_tripped(), 'Foreign file still blocks persistence.');
        $assert(!Avan_Cache_Guard::trip('outage'), 'Trip refuses to overwrite foreign file.');
        $assert(!Avan_Cache_Guard::clear(), 'Clear refuses foreign file.');
        $assert(file_get_contents($path) === $foreign, 'Foreign file bytes preserved.');
        unlink($path);
        file_put_contents($path, '<?php');
        $assert(Avan_Cache_Guard::is_tripped() && !Avan_Cache_Guard::clear(), 'Partial latch blocks and is never automatically cleared.');
        unlink($path);
    }
    echo json_encode(['ok' => true, 'checks' => $checks]);
    exit;
}

$config = ['version' => 1, 'enabled' => true, 'namespace' => str_repeat('a', 32), 'backend' => 'memcached', 'host' => '127.0.0.1', 'port' => 11211, 'timeout_ms' => 100, 'plugin_directory' => basename($plugin)];
$configPath = $content . '/avan-object-cache-config.php';
$latchPath = $content . '/avan-object-cache-disabled.php';
$persistentScenario = strpos($scenario, 'persistent-') === 0;
if ($persistentScenario) {
    $GLOBALS['avan_bootstrap_transport_file'] = $content . '/transport-store.bin';
    require __DIR__ . '/bootstrap-memcached.php';
}
switch ($scenario) {
    case 'no-config': break;
    case 'disabled': $config['enabled'] = false; break;
    case 'emergency': define('AVAN_OBJECT_CACHE_DISABLED', true); break;
    case 'latched': file_put_contents($latchPath, "<?php\n/* AVAN_OBJECT_CACHE_LATCH_V1 */\nreturn array();\n"); break;
    case 'foreign-latch': file_put_contents($latchPath, 'foreign-latch'); break;
    case 'bad-namespace': $config['namespace'] = '../escape'; break;
    case 'bad-version': $config['version'] = 2; break;
    case 'bad-plugin-directory': $config['plugin_directory'] = '../foreign'; break;
    case 'missing-engine-files': $config['plugin_directory'] = 'avan-cache-missing-test-fixture'; break;
    case 'malformed-config': break;
    case 'absent-extension':
        $assert(!class_exists('Memcached', false) && !class_exists('Memcache', false), 'PHP -n excludes both cache extensions.');
        break;
    default:
        if (!$persistentScenario) { throw new RuntimeException('Unknown bootstrap scenario.'); }
}
if ($scenario === 'persistent-recover') {
    require $plugin . '/includes/class-avan-cache-guard.php';
    $assert(Avan_Cache_Guard::clear(), 'Explicit recovery clears only own latch.');
    $config['namespace'] = str_repeat('b', 32);
}
if ($scenario !== 'no-config') {
    $bytes = $scenario === 'malformed-config' ? '<?php return [' : "<?php\nif (!defined('ABSPATH')) { exit; }\nreturn " . var_export($config, true) . ";\n";
    file_put_contents($configPath, $bytes);
}
copy($plugin . '/drop-in-loader.php', $content . '/object-cache.php');

// These are the real core boot functions. Only cache-addition suspension is
// supplied here to avoid loading functions.php and its unrelated dependencies.
function wp_suspend_cache_addition($suspend = null) { static $value = false; if (is_bool($suspend)) { $value = $suspend; } return $value; }
require ABSPATH . WPINC . '/plugin.php';
require ABSPATH . WPINC . '/load.php';
wp_start_object_cache();

if ($persistentScenario && $scenario !== 'persistent-latched-reader') {
    $assert(get_class($GLOBALS['wp_object_cache']) === 'Avan_Object_Cache', 'Actual core starts production custom cache through the test transport.');
    $assert(wp_using_ext_object_cache(), 'Successful bootstrap truthfully uses external API.');
    $assert(($GLOBALS['avan_object_cache_boot_status']['state'] ?? '') === 'persistent', 'Successful boot status is persistent.');
    $apiFile = str_replace('\\', '/', (new ReflectionFunction('wp_cache_init'))->getFileName());
    $assert($apiFile === str_replace('\\', '/', $plugin . '/includes/object-cache-api.php'), 'Native facade comes from production plugin API.');
    $cache = $GLOBALS['wp_object_cache'];
    if ($scenario === 'persistent-writer') {
        $assert(wp_cache_set('cross-key', 'written-in-process-one', 'fixture'), 'Writer stores cross-process value.');
        $assert(wp_cache_set('false', false, 'fixture') && wp_cache_set('null', null, 'fixture'), 'Writer stores false and null.');
        $object = (object)['value' => 'original'];
        $assert(wp_cache_set('object', $object, 'fixture'), 'Writer stores object.');
        $object->value = 'changed';
        $assert(wp_cache_get('object', 'fixture')->value === 'original', 'Set clones top-level objects.');
        $copy = wp_cache_get('object', 'fixture'); $copy->value = 'mutated-return';
        $assert(wp_cache_get('object', 'fixture')->value === 'original', 'Get clones top-level objects.');
        $assert(wp_cache_set('local-count', 23, 'counts'), 'Writer stores non-persistent value.');
    } elseif ($scenario === 'persistent-reader') {
        $assert(wp_cache_get('cross-key', 'fixture') === 'written-in-process-one', 'Fresh process retrieves persisted value via real adapter.');
        $found = null;
        $assert(wp_cache_get('false', 'fixture', false, $found) === false && $found === true, 'Persisted false retains found flag.');
        $assert(wp_cache_get('null', 'fixture', false, $found) === null && $found === true, 'Persisted null retains found flag.');
        $assert(wp_cache_get('object', 'fixture')->value === 'original', 'Persisted object preserves value.');
        $assert(wp_cache_get('local-count', 'counts', false, $found) === false && !$found, 'Non-persistent group does not cross requests.');
        $multiple = wp_cache_get_multiple(['cross-key', 'false', 'null', 'missing'], 'fixture', true);
        $assert($multiple === ['cross-key' => 'written-in-process-one', 'false' => false, 'null' => null, 'missing' => false], 'Multi-get uses real adapter and preserves ordered values/misses.');
        wp_cache_flush_runtime();
        $assert(wp_cache_get('cross-key', 'fixture') === 'written-in-process-one', 'Runtime flush preserves remote data.');
        wp_start_object_cache();
        $assert(wp_cache_get('cross-key', 'fixture') === 'written-in-process-one' && wp_using_ext_object_cache(), 'Repeated actual core bootstrap uses facade without redeclaration.');
    } elseif ($scenario === 'persistent-force-and-cas') {
        $other = new Avan_Object_Cache($config, Avan_Cache_Backend::connect($config));
        $assert(wp_cache_set('fresh', 'old', 'fixture'), 'Forced-read fixture seeded.');
        $assert($other->set('fresh', 'new', 'fixture'), 'Independent client writes fresh value.');
        $assert(wp_cache_get('fresh', 'fixture') === 'old', 'Ordinary reads retain request-local value.');
        $assert(wp_cache_get('fresh', 'fixture', true) === 'new', 'Force bypasses local value.');
        $assert(!wp_cache_add('fresh', 'wrong', 'fixture') && wp_cache_get('fresh', 'fixture', true) === 'new', 'Atomic add collision preserves stored value.');
        $assert(wp_cache_set('counter', 10, 'fixture', 3600000), 'TTL over thirty days accepted.');
        $assert(wp_cache_get('counter', 'fixture', true) === 10, 'TTL over thirty days is converted correctly for native transport.');
        Memcached::$casFailuresRemaining = 2;
        $assert(wp_cache_incr('counter', -5, 'fixture') === 5, 'CAS contention retries and negative increment subtracts.');
        $assert(wp_cache_decr('counter', -8, 'fixture') === 13, 'Negative decrement adds.');
        $assert(wp_cache_decr('counter', 30, 'fixture') === 0, 'Counter clamps below zero.');
        Memcached::$casFailuresRemaining = 100;
        $assert(wp_cache_incr('counter', 1, 'fixture') === false, 'Exhausted CAS contention is a failed mutation.');
        Memcached::$casFailuresRemaining = 0;
        $assert(wp_cache_get('counter', 'fixture', true) === 0, 'Exhausted CAS does not fabricate stored counter change.');
        $assert(wp_cache_set('expired', 'gone', 'fixture', -1), 'Negative TTL write does not crash.');
        $found = null;
        $assert(wp_cache_get('expired', 'fixture', true, $found) === false && !$found, 'Negative TTL is already expired.');
        $assert(wp_cache_set('short-lived', 'gone', 'fixture', 1), 'Short TTL write succeeds.');
        sleep(2);
        $assert(wp_cache_get('short-lived', 'fixture', true, $found) === false && !$found, 'Expired TTL is a remote miss.');
    } elseif ($scenario === 'persistent-flush-isolation') {
        $otherConfig = $config; $otherConfig['namespace'] = str_repeat('c', 32);
        $other = new Avan_Object_Cache($otherConfig, Avan_Cache_Backend::connect($otherConfig));
        $assert(wp_cache_set('key', 'one', 'first') && wp_cache_set('key', 'two', 'second') && $other->set('key', 'foreign', 'first'), 'Two groups and independent installation seeded.');
        $assert(wp_cache_flush_group('first'), 'Group flush succeeds.');
        $found = null;
        $assert(wp_cache_get('key', 'first', true, $found) === false && !$found, 'Flushed group misses.');
        $assert(wp_cache_get('key', 'second', true) === 'two', 'Group flush preserves other group.');
        $assert($other->get('key', 'first', true) === 'foreign', 'Group flush preserves other installation.');
        $assert(wp_cache_flush(), 'Installation-only flush succeeds without daemon flush.');
        $assert(wp_cache_get('key', 'second', true, $found) === false && !$found, 'Installation flush misses old generation.');
        $assert($other->get('key', 'first', true) === 'foreign', 'Installation flush preserves other installation.');
        $assert(wp_cache_set('resurrection', 'old-generation', 'fixture'), 'Generation eviction fixture seeded.');
        Memcached::fixtureRemoveGenerations();
        wp_cache_flush_runtime();
        $assert(wp_cache_get('resurrection', 'fixture', true, $found) === false && !$found, 'Evicted generation tokens never resurrect old cached values.');
    } elseif ($scenario === 'persistent-outage') {
        $assert(wp_cache_set('outage-key', 'pre-outage', 'fixture'), 'Outage fixture seeded.');
        Memcached::$transportDown = true;
        $probeBackend = Avan_Cache_Backend::connect($config);
        $assert(!$probeBackend->probe(), 'Disconnected service fails the native diagnostic probe.');
        $details = $probeBackend->probe_diagnostics();
        $assert($details['stage'] === 'write' && $details['code'] === Memcached::RES_CONNECTION_FAILURE && $details['symbol'] === 'RES_CONNECTION_FAILURE' && $details['message'] === 'CONNECTION FAILURE', 'Probe preserves exact failure stage, native code and message.');
        $found = null;
        $assert(wp_cache_get('outage-key', 'fixture', true, $found) === false && !$found, 'Transport outage evicts stale local data.');
        $assert(Avan_Cache_Guard::is_tripped() && !$cache->is_persistent(), 'Outage trips durable stop latch and cache reports disconnected.');
        $assert(wp_cache_set('outage-key', 'runtime-only', 'fixture') && wp_cache_get('outage-key', 'fixture') === 'runtime-only', 'Outage retains request-local cache functionality.');
        wp_start_object_cache();
        $assert(wp_using_ext_object_cache(), 'Outage does not flip facade flag and cause native API redeclaration.');
        Memcached::$transportDown = false;
        $assert(wp_cache_get('outage-key', 'fixture', true) === 'runtime-only', 'Request does not silently reconnect to pre-outage data.');
    } elseif ($scenario === 'persistent-recover') {
        $found = null;
        $assert(wp_cache_get('outage-key', 'fixture', true, $found) === false && !$found, 'Explicit recovery with rotated namespace cannot revive pre-outage data.');
        $assert(!Avan_Cache_Guard::is_tripped(), 'Recovered guard remains clear.');
    } else { throw new RuntimeException('Unknown persistent bootstrap scenario.'); }
    echo json_encode(['ok' => true, 'checks' => $checks, 'state' => $GLOBALS['avan_object_cache_boot_status']['state'], 'transport' => 'file-backed test double; not a live Memcached daemon']);
    exit;
}

$assert(get_class($GLOBALS['wp_object_cache']) === 'WP_Object_Cache', 'Actual WordPress starts its native cache.');
$assert(!wp_using_ext_object_cache(), 'Fallback truthfully reports non-persistent object cache.');
$assert(wp_cache_set('bootstrap-test', ['value' => 42], 'fixture'), 'Native cache writes.');
$assert(wp_cache_get('bootstrap-test', 'fixture') === ['value' => 42], 'Native cache reads.');
$assert(wp_cache_set('false', false, 'fixture'), 'Native false value writes.');
$found = null;
$assert(wp_cache_get('false', 'fixture', false, $found) === false && $found === true, 'Native false retains found flag.');
wp_start_object_cache();
$assert(wp_cache_get('bootstrap-test', 'fixture') === ['value' => 42], 'Repeated real wp_start_object_cache has no redeclaration fatal or data loss.');
$cacheApiFile = str_replace('\\', '/', (new ReflectionFunction('wp_cache_init'))->getFileName());
$assert($cacheApiFile === str_replace('\\', '/', ABSPATH . WPINC . '/cache.php'), 'Fallback API comes from actual WordPress core.');
$expected = ['no-config' => 'not_configured', 'disabled' => 'disabled', 'emergency' => 'emergency_disabled', 'latched' => 'latched', 'foreign-latch' => 'latched', 'persistent-latched-reader' => 'latched'];
$assert(($GLOBALS['avan_object_cache_boot_status']['state'] ?? '') === ($expected[$scenario] ?? 'unavailable'), 'Boot status identifies the fallback cause.');
$shouldLatch = true;
$assert(file_exists($latchPath) === $shouldLatch, 'Failure guard creation matches scenario.');
if ($scenario === 'foreign-latch') { $assert(file_get_contents($latchPath) === 'foreign-latch', 'Bootstrap preserves foreign latch file.'); }
echo json_encode(['ok' => true, 'checks' => $checks, 'state' => $GLOBALS['avan_object_cache_boot_status']['state']]);
