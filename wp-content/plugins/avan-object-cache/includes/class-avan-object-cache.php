<?php
/** WordPress Object Cache implementation backed by isolated Memcached keys. */
defined( 'ABSPATH' ) || exit;

final class Avan_Object_Cache {
	public int $cache_hits = 0;
	public int $cache_misses = 0;
	public array $global_groups = array();
	public array $non_persistent_groups = array();
	private array $cache = array();
	private ?Avan_Cache_Backend $backend;
	private string $prefix;
	private string $epoch = '';
	private array $group_epochs = array();
	private bool $multisite;
	private int $blog_id;
	private int $remote_hits = 0;
	private int $remote_misses = 0;
	private bool $failed = false;

	public function __construct( array $config, ?Avan_Cache_Backend $backend = null ) {
		$this->backend = $backend;
		$identity = array( (string) ( $config['namespace'] ?? '' ), defined( 'DB_NAME' ) ? DB_NAME : '', (string) ( $GLOBALS['table_prefix'] ?? '' ), defined( 'WP_CACHE_KEY_SALT' ) ? WP_CACHE_KEY_SALT : '' );
		$this->prefix = 'aoc:' . hash( 'sha256', implode( '|', $identity ) ) . ':';
		$this->multisite = function_exists( 'is_multisite' ) ? is_multisite() : ( defined( 'MULTISITE' ) && MULTISITE );
		$this->blog_id = max( 1, (int) ( $GLOBALS['blog_id'] ?? 1 ) );
		if ( $this->backend && $this->backend->is_available() ) { $this->epoch = $this->read_epoch( $this->prefix . 'epoch' ); }
	}

	private function random_token(): string { return bin2hex( random_bytes( 16 ) ); }
	public function is_persistent(): bool { return $this->backend !== null && $this->backend->is_available() && $this->epoch !== ''; }

	private function available(): bool {
		if ( $this->backend && ! $this->backend->is_available() && ! $this->failed ) {
			$this->cache = array();
			$this->group_epochs = array();
			$this->failed = true;
		}
		return $this->is_persistent();
	}

	private function read_epoch( string $key ): string {
		if ( ! $this->backend || ! $this->backend->is_available() ) { return ''; }
		for ( $attempt = 0; $attempt < 4; $attempt++ ) {
			$found = false;
			$token = $this->backend->get( $key, $found );
			if ( $found && is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/D', $token ) ) { return $token; }
			if ( ! $this->backend->is_available() ) { return ''; }
			$new = $this->random_token();
			if ( $found ? $this->backend->set( $key, $new ) : $this->backend->add( $key, $new ) ) { return $new; }
		}
		$this->backend->invalidate( 'Memcached cache generation could not be resolved.' );
		return '';
	}

	private function valid_key( $key ): bool {
		if ( is_int( $key ) || ( is_string( $key ) && trim( $key ) !== '' ) ) { return true; }
		if ( function_exists( '_doing_it_wrong' ) && function_exists( '__' ) ) { _doing_it_wrong( 'Avan_Object_Cache', 'Cache key must be an integer or a non-empty string.', '1.0.0' ); }
		return false;
	}

	private function group( $group ): string { return empty( $group ) ? 'default' : (string) $group; }
	private function scope( string $group ): string { return isset( $this->global_groups[ $group ] ) ? 'global' : 'blog:' . ( $this->multisite ? $this->blog_id : 1 ); }
	private function bucket( string $group ): string { return $this->scope( $group ) . ':' . hash( 'sha256', $group ); }
	private function persistent_group( string $group ): bool { return ! isset( $this->non_persistent_groups[ $group ] ); }
	private function copy( $value ) { return is_object( $value ) ? clone $value : $value; }

	private function remote_key( $key, string $group, bool $refresh = false ): string {
		if ( ! $this->available() || ! $this->persistent_group( $group ) ) { return ''; }
		if ( $refresh ) {
			$epoch = $this->read_epoch( $this->prefix . 'epoch' );
			if ( $epoch === '' ) { $this->available(); return ''; }
			if ( $epoch !== $this->epoch ) { $this->cache = array(); $this->group_epochs = array(); $this->epoch = $epoch; }
		}
		$bucket = $this->bucket( $group );
		if ( $refresh || ! isset( $this->group_epochs[ $bucket ] ) ) {
			$token = $this->read_epoch( $this->prefix . $this->epoch . ':group:' . hash( 'sha256', $bucket ) );
			if ( $token === '' ) { $this->available(); return ''; }
			if ( isset( $this->group_epochs[ $bucket ] ) && $this->group_epochs[ $bucket ] !== $token ) { unset( $this->cache[ $bucket ] ); }
			$this->group_epochs[ $bucket ] = $token;
		}
		return $this->prefix . $this->epoch . ':' . $this->group_epochs[ $bucket ] . ':' . hash( 'sha256', $bucket . ':' . (string) $key );
	}

	private function envelope( $value, int $expire ): array {
		return array( 'avan' => 1, 'expires' => $expire === 0 ? 0 : (int) min( PHP_INT_MAX, time() + (float) $expire ), 'value' => $this->copy( $value ) );
	}

	private function unpack( $entry, &$found ) {
		$found = is_array( $entry ) && ( $entry['avan'] ?? null ) === 1 && isset( $entry['expires'] ) && is_int( $entry['expires'] ) && array_key_exists( 'value', $entry ) && ( $entry['expires'] === 0 || $entry['expires'] > time() );
		return $found ? $this->copy( $entry['value'] ) : false;
	}

	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$found = false;
		if ( ! $this->valid_key( $key ) ) { return false; }
		$group = $this->group( $group );
		$this->available();
		$remote = $this->remote_key( $key, $group, (bool) $force );
		$bucket = $this->bucket( $group );
		if ( ! $force && isset( $this->cache[ $bucket ] ) && array_key_exists( $key, $this->cache[ $bucket ] ) ) {
			$value = $this->unpack( $this->cache[ $bucket ][ $key ], $found );
			if ( $found ) { $this->cache_hits++; return $value; }
			unset( $this->cache[ $bucket ][ $key ] );
		}
		if ( $remote !== '' ) {
			$exists = false;
			$entry = $this->backend->get( $remote, $exists );
			$this->available();
			$value = $exists ? $this->unpack( $entry, $found ) : false;
			if ( $found ) { $this->cache[ $bucket ][ $key ] = $entry; $this->cache_hits++; $this->remote_hits++; return $value; }
			$this->remote_misses++;
		}
		// Non-persistent groups and outage fallback still keep their per-request values on a forced read.
		if ( $remote === '' && isset( $this->cache[ $bucket ] ) && array_key_exists( $key, $this->cache[ $bucket ] ) ) {
			$value = $this->unpack( $this->cache[ $bucket ][ $key ], $found );
			if ( $found ) { $this->cache_hits++; return $value; }
		}
		unset( $this->cache[ $bucket ][ $key ] );
		$this->cache_misses++;
		return false;
	}

	private function store( string $method, $key, $value, $group, int $expire ): bool {
		if ( ! $this->valid_key( $key ) ) { return false; }
		$group = $this->group( $group );
		$remote = $this->remote_key( $key, $group, true );
		$bucket = $this->bucket( $group );
		$entry = $this->envelope( $value, $expire );
		if ( $remote !== '' ) {
			$ok = $this->backend->$method( $remote, $entry, $expire );
			$this->available();
			unset( $this->cache[ $bucket ][ $key ] );
			if ( $ok && ( $entry['expires'] === 0 || $entry['expires'] > time() ) ) { $this->cache[ $bucket ][ $key ] = $entry; }
			return $ok;
		}
		$found = false;
		if ( isset( $this->cache[ $bucket ] ) && array_key_exists( $key, $this->cache[ $bucket ] ) ) { $this->unpack( $this->cache[ $bucket ][ $key ], $found ); }
		if ( ( $method === 'add' && $found ) || ( $method === 'replace' && ! $found ) ) { return false; }
		$this->cache[ $bucket ][ $key ] = $entry;
		return true;
	}

	public function set( $key, $data, $group = 'default', $expire = 0 ) { return $this->store( 'set', $key, $data, $group, (int) $expire ); }
	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		if ( function_exists( 'wp_suspend_cache_addition' ) && wp_suspend_cache_addition() ) { return false; }
		return $this->store( 'add', $key, $data, $group, (int) $expire );
	}
	public function replace( $key, $data, $group = 'default', $expire = 0 ) { return $this->store( 'replace', $key, $data, $group, (int) $expire ); }

	public function delete( $key, $group = 'default', $deprecated = false ) {
		if ( ! $this->valid_key( $key ) ) { return false; }
		$group = $this->group( $group );
		$remote = $this->remote_key( $key, $group, true );
		$bucket = $this->bucket( $group );
		$exists = isset( $this->cache[ $bucket ] ) && array_key_exists( $key, $this->cache[ $bucket ] );
		unset( $this->cache[ $bucket ][ $key ] );
		if ( $remote === '' ) { return $exists; }
		$result = $this->backend->delete( $remote );
		$this->available();
		return $result;
	}

	private function counter( $key, $offset, $group, bool $decrement ) {
		if ( ! $this->valid_key( $key ) ) { return false; }
		$group = $this->group( $group );
		$remote = $this->remote_key( $key, $group, true );
		$bucket = $this->bucket( $group );
		$offset = (int) $offset;
		if ( $remote === '' ) {
			$found = false;
			$value = $this->get( $key, $group, false, $found );
			if ( ! $found ) { return false; }
			$value = is_numeric( $value ) ? $value + 0 : 0;
			$value = max( 0, $decrement ? $value - $offset : $value + $offset );
			$entry = $this->cache[ $bucket ][ $key ];
			$entry['value'] = $value;
			$this->cache[ $bucket ][ $key ] = $entry;
			return $value;
		}
		unset( $this->cache[ $bucket ][ $key ] );
		for ( $attempt = 0; $attempt < 8; $attempt++ ) {
			$found = false; $cas = null;
			$entry = $this->backend->get_with_cas( $remote, $found, $cas );
			$this->available();
			if ( ! $found || ! $this->available() ) { return false; }
			$value = $this->unpack( $entry, $found );
			if ( ! $found ) { return false; }
			$value = is_numeric( $value ) ? $value + 0 : 0;
			$value = max( 0, $decrement ? $value - $offset : $value + $offset );
			$entry['value'] = $value;
			$remaining = $entry['expires'] === 0 ? 0 : $entry['expires'] - time();
			if ( $entry['expires'] !== 0 && $remaining <= 0 ) { return false; }
			if ( $this->backend->compare_and_swap( $remote, $cas, $entry, $remaining ) ) { $this->cache[ $bucket ][ $key ] = $entry; return $value; }
			if ( ! $this->available() ) { return false; }
		}
		return false; // Contention is a failed mutation, never a fabricated success.
	}

	public function incr( $key, $offset = 1, $group = 'default' ) { return $this->counter( $key, $offset, $group, false ); }
	public function decr( $key, $offset = 1, $group = 'default' ) { return $this->counter( $key, $offset, $group, true ); }

	public function flush() {
		$this->cache = array(); $this->group_epochs = array();
		if ( ! $this->available() ) { return true; }
		$new = $this->random_token();
		if ( ! $this->backend->set( $this->prefix . 'epoch', $new ) ) { $this->available(); return false; }
		$this->epoch = $new;
		return true;
	}

	public function flush_group( $group ) {
		$group = $this->group( $group );
		$bucket = $this->bucket( $group );
		unset( $this->cache[ $bucket ] );
		if ( ! $this->persistent_group( $group ) || ! $this->available() ) { return true; }
		// Refresh the installation generation before invalidating this group's generation.
		$this->remote_key( '__group_flush__', $group, true );
		if ( ! $this->available() ) { return false; }
		$new = $this->random_token();
		$key = $this->prefix . $this->epoch . ':group:' . hash( 'sha256', $bucket );
		if ( ! $this->backend->set( $key, $new ) ) { $this->available(); return false; }
		$this->group_epochs[ $bucket ] = $new;
		return true;
	}

	public function flush_runtime() { $this->cache = array(); return true; }
	public function add_global_groups( $groups ) { foreach ( (array) $groups as $group ) { $this->global_groups[ (string) $group ] = true; } }
	public function add_non_persistent_groups( $groups ) { foreach ( (array) $groups as $group ) { $this->non_persistent_groups[ (string) $group ] = true; } }
	public function switch_to_blog( $blog_id ) { $this->blog_id = (int) $blog_id; }
	public function reset() {
		foreach ( array_keys( $this->cache ) as $bucket ) { if ( strpos( $bucket, 'global:' ) !== 0 ) { unset( $this->cache[ $bucket ] ); } }
	}

	public function get_multiple( $keys, $group = 'default', $force = false ) {
		$group = $this->group( $group );
		if ( ! $this->available() || ! $this->persistent_group( $group ) ) {
			$result = array(); foreach ( $keys as $key ) { $result[ $key ] = $this->get( $key, $group, $force ); } return $result;
		}
		$result = array(); $pending = array(); $resolved = false;
		$bucket = $this->bucket( $group );
		foreach ( $keys as $key ) {
			if ( ! $this->valid_key( $key ) ) { continue; }
			$result[ $key ] = false;
			$remote = $this->remote_key( $key, $group, ! $resolved && (bool) $force );
			$resolved = true;
			$found = false;
			if ( ! $force && isset( $this->cache[ $bucket ] ) && array_key_exists( $key, $this->cache[ $bucket ] ) ) { $result[ $key ] = $this->unpack( $this->cache[ $bucket ][ $key ], $found ); }
			if ( ! $found && $remote !== '' ) { $pending[ $remote ] = $key; }
		}
		$entries = $pending && $this->available() ? $this->backend->get_multiple( array_keys( $pending ) ) : array();
		if ( ! $this->available() ) {
			foreach ( $result as $key => $unused ) { $result[ $key ] = false; $this->cache_misses++; }
			return $result;
		}
		foreach ( $pending as $remote => $key ) {
			$found = false;
			if ( array_key_exists( $remote, $entries ) ) { $result[ $key ] = $this->unpack( $entries[ $remote ], $found ); }
			if ( $found ) { $this->cache[ $bucket ][ $key ] = $entries[ $remote ]; $this->remote_hits++; }
			else { unset( $this->cache[ $bucket ][ $key ] ); $this->remote_misses++; }
		}
		foreach ( $result as $key => $value ) {
			$found = false;
			if ( isset( $this->cache[ $bucket ] ) && array_key_exists( $key, $this->cache[ $bucket ] ) ) { $this->unpack( $this->cache[ $bucket ][ $key ], $found ); }
			if ( $found ) { $this->cache_hits++; } else { $this->cache_misses++; }
		}
		return $result;
	}
	public function set_multiple( array $data, $group = 'default', $expire = 0 ) { $result = array(); foreach ( $data as $key => $value ) { $result[ $key ] = $this->set( $key, $value, $group, $expire ); } return $result; }
	public function add_multiple( array $data, $group = 'default', $expire = 0 ) { $result = array(); foreach ( $data as $key => $value ) { $result[ $key ] = $this->add( $key, $value, $group, $expire ); } return $result; }
	public function delete_multiple( array $keys, $group = 'default' ) { $result = array(); foreach ( $keys as $key ) { $result[ $key ] = $this->delete( $key, $group ); } return $result; }

	public function diagnostics(): array {
		return array( 'backend' => $this->backend ? $this->backend->name() : 'none', 'connected' => $this->is_persistent(), 'hits' => $this->cache_hits, 'misses' => $this->cache_misses, 'cache_hits' => $this->cache_hits, 'cache_misses' => $this->cache_misses, 'remote_hits' => $this->remote_hits, 'remote_misses' => $this->remote_misses, 'last_error' => $this->backend ? $this->backend->last_error() : Avan_Cache_Backend::connection_error(), 'namespace' => substr( $this->prefix, 4, 12 ) );
	}
	public function stats(): array { return $this->diagnostics(); }
}
