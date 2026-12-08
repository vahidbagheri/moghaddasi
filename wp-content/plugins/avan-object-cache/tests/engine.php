<?php
/** Offline cache contract tests: php tests/engine.php. No WordPress/database/server changes. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
function is_multisite() { return $GLOBALS['aoc_multisite'] ?? true; }
function wp_suspend_cache_addition() { return ! empty( $GLOBALS['aoc_suspend'] ); }
require dirname( __DIR__ ) . '/includes/class-avan-cache-backend.php';
require dirname( __DIR__ ) . '/includes/class-avan-object-cache.php';

final class Avan_Test_Backend extends Avan_Cache_Backend {
	public static array $items = array();
	public static int $next_cas = 0;
	public $before_cas;
	public bool $reject_write = false;
	public bool $unresolvable = false;
	public bool $reject_cas = false;
	public int $batch_calls = 0;
	public array $batch_keys = array();
	public function __construct( $callback = null ) { $this->on_failure = $callback; }
	public function fail() { $this->failed( 'Simulated transport outage.' ); }
	public function get( string $key, &$found ) { $cas = null; return $this->get_with_cas( $key, $found, $cas ); }
	public function get_with_cas( string $key, &$found, &$cas ) {
		$found = false; $cas = null;
		if ( $this->unresolvable && substr( $key, -6 ) === ':epoch' ) { return false; }
		if ( ! $this->available || ! isset( self::$items[ $key ] ) ) { return false; }
		$item = self::$items[ $key ];
		if ( $item['expire'] && $item['expire'] <= time() ) { unset( self::$items[ $key ] ); return false; }
		$found = true; $cas = $item['cas']; return unserialize( serialize( $item['value'] ) );
	}
	public function set( string $key, $value, int $expire = 0 ): bool {
		if ( ! $this->available ) { return false; }
		if ( $this->reject_write ) { unset( self::$items[ $key ] ); return false; }
		self::$items[ $key ] = array( 'value' => unserialize( serialize( $value ) ), 'cas' => ++self::$next_cas, 'expire' => $expire ? time() + $expire : 0 ); return true;
	}
	public function add( string $key, $value, int $expire = 0 ): bool { if ( $this->unresolvable && substr( $key, -6 ) === ':epoch' ) { return false; } $found = false; $this->get( $key, $found ); return $found ? false : $this->set( $key, $value, $expire ); }
	public function replace( string $key, $value, int $expire = 0 ): bool { $found = false; $this->get( $key, $found ); return $found ? $this->set( $key, $value, $expire ) : false; }
	public function delete( string $key ): bool { if ( ! $this->available ) { return false; } $exists = isset( self::$items[ $key ] ); unset( self::$items[ $key ] ); return $exists; }
	public function compare_and_swap( string $key, $cas, $value, int $expire = 0 ): bool {
		if ( $this->reject_cas ) { return false; }
		if ( $this->before_cas ) { $callback = $this->before_cas; $this->before_cas = null; $callback( $key ); }
		if ( ! isset( self::$items[ $key ] ) || self::$items[ $key ]['cas'] !== $cas ) { return false; }
		return $this->set( $key, $value, $expire );
	}
	public function get_multiple( array $keys ): array { $this->batch_calls++; $this->batch_keys = $keys; return parent::get_multiple( $keys ); }
}

$checks = 0;
$assert = static function( $condition, string $label ) use ( &$checks ) { if ( ! $condition ) { throw new RuntimeException( $label ); } $checks++; };
$config = array( 'namespace' => str_repeat( 'a', 32 ) );
$make = static function( string $namespace = '' ) use ( $config ) { return new Avan_Object_Cache( $namespace === '' ? $config : array( 'namespace' => $namespace ), new Avan_Test_Backend() ); };
$a = $make(); $b = $make();
$assert( $a->is_persistent(), 'Engine initializes real epoch.' );
foreach ( array( false, null, 0, '', array(), array( 'a' => false ) ) as $index => $value ) {
	$assert( $a->set( 'typed-' . $index, $value ), 'Store typed value.' );
	$found = false; $assert( $b->get( 'typed-' . $index, '', true, $found ) === $value && $found, 'Preserve false/null/empty typed values across requests.' );
}
$found = true; $assert( $a->get( 'missing', '', false, $found ) === false && ! $found, 'Missing false is distinguishable.' );
$assert( ! $a->set( '', 1 ) && ! $a->set( array(), 1 ), 'Invalid keys rejected.' );
$assert( $a->set( str_repeat( 'long key ', 1000 ), 'safe' ) && $b->get( str_repeat( 'long key ', 1000 ), '', true ) === 'safe', 'Long keys are hashed within Memcached key length.' );
$a->set( 'force', 'old' ); $assert( $b->get( 'force' ) === 'old', 'Read warms local cache.' ); $a->set( 'force', 'new' );
$assert( $b->get( 'force' ) === 'old' && $b->get( 'force', '', true ) === 'new', 'Force bypasses local cache.' );
$object = (object) array( 'x' => 1 ); $a->set( 'object', $object ); $object->x = 2; $read = $a->get( 'object' ); $read->x = 3;
$assert( $a->get( 'object' )->x === 1 && $b->get( 'object', '', true )->x === 1, 'Clone objects on store and retrieval.' );
$a->add_non_persistent_groups( array( 'request' ) ); $b->add_non_persistent_groups( array( 'request' ) );
$assert( $a->set( 'local', 'yes', 'request' ) && $a->get( 'local', 'request', true ) === 'yes' && $b->get( 'local', 'request' ) === false, 'Nonpersistent groups remain per request even with force.' );
$assert( $a->add( 'unique', 1 ) && ! $b->add( 'unique', 2 ) && $b->get( 'unique', '', true ) === 1, 'Add is atomic and failed add does not poison local cache.' );
$assert( ! $a->replace( 'absent', 1 ) && $a->replace( 'unique', 3 ) && $b->get( 'unique', '', true ) === 3, 'Replace requires existing key.' );
$GLOBALS['aoc_suspend'] = true; $assert( ! $a->add( 'suspended', 1 ), 'Suspend addition respected.' ); $GLOBALS['aoc_suspend'] = false;
$a->set( 'counter', '10' );
$assert( $b->incr( 'counter', 2 ) === 12 && $a->decr( 'counter', 100 ) === 0, 'Numeric string mutation and zero clamp.' );
$assert( $a->incr( 'counter', -1 ) === 0 && $a->decr( 'counter', -2 ) === 2, 'Negative counter offsets match core.' );
$a->set( 'not-numeric', array( 1 ) ); $assert( $b->incr( 'not-numeric', 4 ) === 4, 'Nonnumeric counters normalize like core.' );
$assert( $a->incr( 'missing-counter' ) === false, 'Counter does not create missing item.' );
$transport = new Avan_Test_Backend(); $race = new Avan_Object_Cache( $config, $transport ); $race->set( 'race', 10 );
$transport->before_cas = static function( $key ) use ( $transport ) { $found = false; $entry = $transport->get( $key, $found ); $entry['value'] = 20; $transport->set( $key, $entry ); };
$assert( $race->incr( 'race', 2 ) === 22 && $b->get( 'race', '', true ) === 22, 'CAS collision retries without losing concurrent update.' );
$a->set( 'expired', 1, '', -1 ); $assert( $b->get( 'expired', '', true ) === false, 'Negative TTL expires immediately.' );
$a->set( 'long-ttl', 2, '', 31536000 ); $assert( $b->get( 'long-ttl', '', true ) === 2, 'Long TTL remains available.' );
$a->add_global_groups( array( 'users' ) ); $b->add_global_groups( array( 'users' ) );
$a->set( 'site', 'blog1', 'posts' ); $a->set( 'person', 'shared', 'users' ); $a->switch_to_blog( 2 ); $a->set( 'site', 'blog2', 'posts' );
$assert( $a->get( 'person', 'users' ) === 'shared' && $a->get( 'site', 'posts' ) === 'blog2', 'Global groups shared and normal groups scoped.' );
$a->flush_group( 'posts' ); $a->switch_to_blog( 1 );
$assert( $a->get( 'site', 'posts', true ) === 'blog1' && $a->get( 'person', 'users', true ) === 'shared', 'Group flush does not affect another blog or global groups.' );
$a->set( 'group-a', 1, 'one' ); $a->set( 'group-b', 2, 'two' ); $a->flush_group( 'one' );
$assert( $b->get( 'group-a', 'one', true ) === false && $b->get( 'group-b', 'two', true ) === 2, 'Group generation flush targets only one group.' );
$other = $make( str_repeat( 'b', 32 ) ); $other->set( 'external', 'safe' ); $a->flush();
$assert( $b->get( 'group-b', 'two', true ) === false && $other->get( 'external', '', true ) === 'safe', 'Installation flush never flushes another namespace.' );
$a->set( 'keep', 'remote' ); $a->flush_runtime(); $assert( $a->get( 'keep' ) === 'remote', 'Runtime flush leaves persistent cache intact.' );
$a->set( 'evicted-group', 'old', 'eviction' );
foreach ( array_keys( Avan_Test_Backend::$items ) as $key ) { if ( strpos( $key, ':group:' ) !== false ) { unset( Avan_Test_Backend::$items[ $key ] ); } }
$assert( $make()->get( 'evicted-group', 'eviction' ) === false, 'Evicted group epoch cannot resurrect old cache values.' );
$a = $make(); $a->set( 'evicted-root', 'old' );
foreach ( array_keys( Avan_Test_Backend::$items ) as $key ) { if ( substr( $key, -6 ) === ':epoch' ) { unset( Avan_Test_Backend::$items[ $key ] ); } }
$assert( $make()->get( 'evicted-root' ) === false, 'Evicted installation epoch cannot resurrect old cache values.' );
$multi = $make(); $assert( $multi->set_multiple( array( 'a' => 1, 'b' => false ), 'many' ) === array( 'a' => true, 'b' => true ), 'Multiple setters return per-key status.' );
$assert( $multi->get_multiple( array( 'a', 'b', 'missing' ), 'many' ) === array( 'a' => 1, 'b' => false, 'missing' => false ), 'Multiple getter preserves key map.' );
$assert( $multi->delete_multiple( array( 'a', 'missing' ), 'many' ) === array( 'a' => true, 'missing' => false ), 'Multiple delete returns per-key status.' );
$latches = 0; $outage = new Avan_Test_Backend( static function() use ( &$latches ) { $latches++; } ); $failing = new Avan_Object_Cache( $config, $outage ); $failing->set( 'stale', 'old' ); $outage->fail();
$assert( $failing->get( 'stale' ) === false && ! $failing->is_persistent() && $latches === 1, 'Outage clears stale local values and fires failure latch once.' );
$assert( $failing->set( 'fresh', 'runtime' ) && $failing->get( 'fresh' ) === 'runtime', 'Outage keeps safe per-request runtime operations available.' );
$reject = new Avan_Test_Backend(); $rejected = new Avan_Object_Cache( $config, $reject ); $rejected->set( 'large', 'old' ); $reject->reject_write = true;
$assert( ! $rejected->set( 'large', 'too large' ) && $rejected->get( 'large' ) === false, 'Rejected replacement does not retain stale local or remote value.' );
$assert( $failing->stats()['connected'] === false && is_int( $failing->stats()['hits'] ), 'Diagnostic state accurately distinguishes fallback.' );
$batch_transport = new Avan_Test_Backend(); $batch_seed = new Avan_Object_Cache( $config, $batch_transport ); $batch_seed->set_multiple( array( 'zero' => 0, 'false' => false, 'null' => null ), 'batch' );
$batch = new Avan_Object_Cache( $config, $batch_transport ); $batch->get( 'zero', 'batch' );
$assert( $batch->get_multiple( array( 'null', 'zero', 'false', 'missing' ), 'batch' ) === array( 'null' => null, 'zero' => 0, 'false' => false, 'missing' => false ), 'Bulk read preserves order, typed false/null and mixed local hits.' );
$assert( $batch_transport->batch_calls === 1 && count( $batch_transport->batch_keys ) === 3, 'Bulk read makes one request only for unresolved keys.' );
$assert( $batch->stats()['remote_hits'] === 3 && $batch->stats()['remote_misses'] === 1, 'Bulk statistics count typed false/null as hits.' );
$assert( $batch->get_multiple( array( 'zero', 'false', 'null' ), 'batch' ) === array( 'zero' => 0, 'false' => false, 'null' => null ) && $batch_transport->batch_calls === 1, 'Fully local bulk read does not contact remote data backend.' );
$batch_seed->set( 'zero', 99, 'batch' );
$assert( $batch->get_multiple( array( 'zero', 'false' ), 'batch', true ) === array( 'zero' => 99, 'false' => false ) && $batch_transport->batch_calls === 2, 'Forced bulk read refreshes remote values.' );
$GLOBALS['table_prefix'] = 'site_one_'; $clone_one = $make(); $clone_one->set( 'backup', 'site one' );
$GLOBALS['table_prefix'] = 'site_two_'; $clone_two = $make();
$assert( $clone_two->get( 'backup' ) === false, 'Backup-cloned namespace does not collide across database table prefixes.' );
$GLOBALS['table_prefix'] = '';
$GLOBALS['aoc_multisite'] = false; $single = $make(); $single->add_global_groups( 'users' ); $single->add_non_persistent_groups( array( 'request', 'users' ) ); $single->set( 'a', 'local', 'request' ); $single->set( 'b', 'global', 'users' ); $single->reset();
$assert( $single->get( 'a', 'request' ) === false && $single->get( 'b', 'users' ) === 'global', 'Deprecated reset clears nonglobal runtime groups on single-site.' );
$GLOBALS['aoc_multisite'] = true;
$epoch_latches = 0; $bad_epoch = new Avan_Test_Backend( static function() use ( &$epoch_latches ) { $epoch_latches++; } ); $epoch_cache = new Avan_Object_Cache( $config, $bad_epoch ); $epoch_cache->set( 'before', 'old' ); $bad_epoch->unresolvable = true; $epoch_cache->set( 'after', 'new' );
$assert( ! $epoch_cache->is_persistent() && $epoch_cache->get( 'before' ) === false && $epoch_latches === 1, 'Generation-resolution exhaustion trips failure latch and clears runtime cache.' );
$contention_backend = new Avan_Test_Backend(); $contention = new Avan_Object_Cache( $config, $contention_backend ); $contention->set( 'retry', 10 ); $contention_backend->reject_cas = true;
$assert( $contention->incr( 'retry' ) === false && $contention->get( 'retry', '', true ) === 10, 'CAS contention exhaustion returns false without invented update.' );
$probe = new Avan_Test_Backend(); $assert( $probe->probe(), 'Full diagnostic probe verifies set/get/add/replace/CAS/delete.' );
echo $checks . " offline engine checks passed.\n";
