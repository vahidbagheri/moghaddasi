<?php
/** Native Memcached transport. This class never flushes a shared daemon. */
defined( 'ABSPATH' ) || exit;

abstract class Avan_Cache_Backend {

	protected bool $available = true;
	protected string $error = '';
	protected $on_failure;
	protected static string $connection_error = '';
	protected string $probe_stage = '';
	protected ?int $result_code = null;
	protected string $result_symbol = '';
	protected string $result_message = '';

	public static function connect( array $config ): ?Avan_Cache_Backend {
		self::$connection_error = '';
		if ( ! in_array( $config['backend'] ?? 'auto', array( 'auto', 'memcached' ), true ) ) {
			self::$connection_error = 'Only the PHP Memcached extension is supported.';
			return null;
		}
		if ( ! class_exists( 'Memcached', false ) || ! defined( 'Memcached::GET_EXTENDED' ) ) {
			self::$connection_error = 'The PHP Memcached extension version 3 or newer is required. Memcache is a different extension.';
			return null;
		}
		try {
			return new Avan_Memcached_Backend( $config );
		} catch ( Throwable $error ) {
			self::$connection_error = 'Memcached client initialization failed.';
			if ( isset( $config['on_failure'] ) && is_callable( $config['on_failure'] ) ) { try { call_user_func( $config['on_failure'], self::$connection_error ); } catch ( Throwable $ignored ) {} }
			return null;
		}
	}

	public static function connection_error(): string { return self::$connection_error; }
	public function is_available(): bool { return $this->available; }
	public function last_error(): string { return $this->error; }
	public function probe_diagnostics(): array { return array( 'stage' => $this->probe_stage, 'code' => $this->result_code, 'symbol' => $this->result_symbol, 'message' => $this->result_message ); }
	public function name(): string { return 'Memcached'; }
	public function invalidate( string $reason ): void { $this->failed( $reason ); }

	protected function failed( string $reason ): void {
		if ( ! $this->available ) { return; }
		$this->available = false;
		$this->error = $reason;
		if ( is_callable( $this->on_failure ) ) {
			try { call_user_func( $this->on_failure, $reason ); } catch ( Throwable $ignored ) { /* Cache failures must not take WordPress down. */ }
		}
	}

	abstract public function get( string $key, &$found );
	abstract public function get_with_cas( string $key, &$found, &$cas );
	abstract public function set( string $key, $value, int $expire = 0 ): bool;
	abstract public function add( string $key, $value, int $expire = 0 ): bool;
	abstract public function replace( string $key, $value, int $expire = 0 ): bool;
	abstract public function delete( string $key ): bool;
	abstract public function compare_and_swap( string $key, $cas, $value, int $expire = 0 ): bool;
	public function get_multiple( array $keys ): array {
		$result = array();
		foreach ( $keys as $key ) { $found = false; $value = $this->get( $key, $found ); if ( $found ) { $result[ $key ] = $value; } }
		return $result;
	}

	/** A full read/write test, used explicitly from the settings page. */
	public function probe(): bool {
		if ( ! $this->available ) { return false; }
		$this->probe_stage = 'random';
		try { $token = bin2hex( random_bytes( 16 ) ); } catch ( Throwable $error ) { return false; }
		$key = 'aoc:probe:' . $token;
		$value = array( 'probe' => $token, 'false' => false, 'null' => null );
		try {
			$this->probe_stage = 'write';
			if ( ! $this->set( $key, $value, 30 ) ) { return false; }
			$found = false;
			$this->probe_stage = 'read';
			if ( $this->get( $key, $found ) !== $value || ! $found ) { return false; }
			$this->probe_stage = 'add_collision';
			if ( $this->add( $key, 'collision', 30 ) ) { return false; }
			$this->probe_stage = 'replace';
			if ( ! $this->replace( $key, $token, 30 ) || $this->get( $key, $found ) !== $token || ! $found ) { return false; }
			$cas = null;
			$this->probe_stage = 'cas_read';
			if ( $this->get_with_cas( $key, $found, $cas ) !== $token || ! $found || $cas === null ) { return false; }
			$updated = array( 'cas_probe' => $token );
			$this->probe_stage = 'cas_write';
			if ( ! $this->compare_and_swap( $key, $cas, $updated, 30 ) ) { return false; }
			$this->probe_stage = 'cas_collision';
			if ( $this->compare_and_swap( $key, $cas, 'stale token', 30 ) ) { return false; }
			$this->probe_stage = 'cas_verify';
			if ( $this->get( $key, $found ) !== $updated || ! $found ) { return false; }
			$this->probe_stage = 'delete';
			if ( ! $this->delete( $key ) ) { return false; }
			$this->probe_stage = 'delete_verify';
			$this->get( $key, $found );
			if ( $found || ! $this->available ) { return false; }
			$this->probe_stage = 'complete';
			return true;
		} finally {
			if ( $this->available ) { $this->delete( $key ); }
		}
	}
}

final class Avan_Memcached_Backend extends Avan_Cache_Backend {
	private $client;

	public function __construct( array $config ) {
		$this->on_failure = $config['on_failure'] ?? null;
		$this->client = new Memcached(); // A request-owned client avoids persistent pool/configuration leakage.
		$timeout = max( 50, min( 2000, (int) ( $config['timeout_ms'] ?? 250 ) ) );
		$options = array(
			'OPT_CONNECT_TIMEOUT' => $timeout,
			'OPT_POLL_TIMEOUT' => $timeout,
			'OPT_RECV_TIMEOUT' => $timeout * 1000,
			'OPT_SEND_TIMEOUT' => $timeout * 1000,
			'OPT_TCP_NODELAY' => true,
			'OPT_COMPRESSION' => false,
		);
		foreach ( $options as $constant => $value ) {
			if ( defined( 'Memcached::' . $constant ) && ! $this->client->setOption( constant( 'Memcached::' . $constant ), $value ) ) { throw new RuntimeException( 'Memcached option rejected.' ); }
		}
		$username = (string) ( $config['username'] ?? '' );
		$password = (string) ( $config['password'] ?? '' );
		if ( $username !== '' || $password !== '' ) {
			if ( $username === '' || $password === '' || ! method_exists( $this->client, 'setSaslAuthData' ) || ! defined( 'Memcached::OPT_BINARY_PROTOCOL' ) ) { throw new RuntimeException( 'SASL support is unavailable or incomplete.' ); }
			if ( ! $this->client->setOption( Memcached::OPT_BINARY_PROTOCOL, true ) || ! $this->client->setSaslAuthData( $username, $password ) ) { throw new RuntimeException( 'SASL configuration failed.' ); }
		}
		$host = (string) ( $config['host'] ?? '127.0.0.1' );
		$port = (int) ( $config['port'] ?? 11211 );
		if ( ! $this->client->addServer( $host, $port ) ) { throw new RuntimeException( 'Memcached server configuration failed.' ); }
	}

	private function code_is( int $code, array $names ): bool {
		foreach ( $names as $name ) { if ( defined( 'Memcached::' . $name ) && $code === constant( 'Memcached::' . $name ) ) { return true; } }
		return false;
	}

	private function transport_error(): void {
		$this->result_code = (int) $this->client->getResultCode();
		foreach ( array( 'RES_CONNECTION_FAILURE', 'RES_HOST_LOOKUP_FAILURE', 'RES_TIMEOUT', 'RES_AUTH_FAILURE', 'RES_AUTH_PROBLEM', 'RES_AUTH_CONTINUE', 'RES_NO_SERVERS', 'RES_SERVER_MARKED_DEAD', 'RES_SERVER_TEMPORARILY_DISABLED', 'RES_ERRNO', 'RES_PROTOCOL_ERROR', 'RES_WRITE_FAILURE', 'RES_READ_FAILURE', 'RES_E2BIG', 'RES_PAYLOAD_FAILURE', 'RES_BAD_KEY_PROVIDED' ) as $symbol ) {
			if ( defined( 'Memcached::' . $symbol ) && constant( 'Memcached::' . $symbol ) === $this->result_code ) { $this->result_symbol = $symbol; break; }
		}
		if ( method_exists( $this->client, 'getResultMessage' ) ) {
			$this->result_message = substr( preg_replace( '/[\x00-\x1f\x7f]/', ' ', strip_tags( (string) $this->client->getResultMessage() ) ), 0, 180 );
		}
		$this->failed( 'Memcached operation failed (code ' . $this->result_code . ').' );
	}

	/** Memcached treats TTLs over thirty days as Unix timestamps. */
	private function expiration( int $expire ): int {
		if ( $expire < 0 ) { return max( 1, time() - 1 ); }
		if ( $expire > 2592000 ) { return (int) min( PHP_INT_MAX, time() + (float) $expire ); }
		return $expire;
	}

	public function get( string $key, &$found ) {
		$cas = null;
		return $this->get_with_cas( $key, $found, $cas );
	}

	public function get_with_cas( string $key, &$found, &$cas ) {
		$found = false;
		$cas = null;
		if ( ! $this->available ) { return false; }
		try {
			$result = @$this->client->get( $key, null, Memcached::GET_EXTENDED );
			$code = (int) $this->client->getResultCode();
			if ( $this->code_is( $code, array( 'RES_NOTFOUND' ) ) ) { return false; }
			if ( ! $this->code_is( $code, array( 'RES_SUCCESS' ) ) || ! is_array( $result ) || ! array_key_exists( 'value', $result ) || ! isset( $result['cas'] ) ) { $this->transport_error(); return false; }
			$found = true;
			$cas = $result['cas'];
			return $result['value'];
		} catch ( Throwable $error ) { $this->failed( 'Memcached read failed.' ); return false; }
	}

	/** One native network request for WordPress bulk priming operations. */
	public function get_multiple( array $keys ): array {
		if ( ! $keys || ! $this->available ) { return array(); }
		try {
			$result = @$this->client->getMulti( array_values( array_unique( $keys ) ) );
			if ( ! is_array( $result ) || ! $this->code_is( (int) $this->client->getResultCode(), array( 'RES_SUCCESS', 'RES_NOTFOUND' ) ) ) { $this->transport_error(); return array(); }
			return $result;
		} catch ( Throwable $error ) { $this->failed( 'Memcached bulk read failed.' ); return array(); }
	}

	private function write( string $method, string $key, $value, int $expire, $cas = null ): bool {
		if ( ! $this->available ) { return false; }
		try {
			$ttl = $this->expiration( $expire );
			$ok = $method === 'cas' ? @$this->client->cas( $cas, $key, $value, $ttl ) : @$this->client->$method( $key, $value, $ttl );
			if ( $ok ) { return true; }
			$code = (int) $this->client->getResultCode();
			$expected = $method === 'add' ? array( 'RES_NOTSTORED', 'RES_DATA_EXISTS' ) : ( $method === 'set' ? array() : array( 'RES_NOTFOUND', 'RES_NOTSTORED', 'RES_DATA_EXISTS' ) );
			if ( $this->code_is( $code, $expected ) ) { return false; }
			// An oversized/rejected replacement can leave the OLD value behind. Evict it before proceeding.
			if ( $this->code_is( $code, array( 'RES_E2BIG', 'RES_PAYLOAD_FAILURE', 'RES_BAD_KEY_PROVIDED' ) ) ) {
				$this->error = 'Memcached rejected a cache item (code ' . $code . ').';
				$deleted = @$this->client->delete( $key );
				if ( $deleted || $this->code_is( (int) $this->client->getResultCode(), array( 'RES_NOTFOUND' ) ) ) { return false; }
			}
			$this->transport_error();
			return false;
		} catch ( Throwable $error ) { $this->failed( 'Memcached write failed.' ); return false; }
	}

	public function set( string $key, $value, int $expire = 0 ): bool { return $this->write( 'set', $key, $value, $expire ); }
	public function add( string $key, $value, int $expire = 0 ): bool { return $this->write( 'add', $key, $value, $expire ); }
	public function replace( string $key, $value, int $expire = 0 ): bool { return $this->write( 'replace', $key, $value, $expire ); }
	public function compare_and_swap( string $key, $cas, $value, int $expire = 0 ): bool { return $this->write( 'cas', $key, $value, $expire, $cas ); }

	public function delete( string $key ): bool {
		if ( ! $this->available ) { return false; }
		try {
			$ok = @$this->client->delete( $key );
			if ( ! $ok && ! $this->code_is( (int) $this->client->getResultCode(), array( 'RES_NOTFOUND' ) ) ) { $this->transport_error(); }
			return (bool) $ok;
		} catch ( Throwable $error ) { $this->failed( 'Memcached delete failed.' ); return false; }
	}
}
