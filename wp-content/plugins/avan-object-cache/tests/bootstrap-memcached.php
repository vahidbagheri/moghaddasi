<?php
/** Test double only: a native-compatible Memcached API over a locked fixture file. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
if (extension_loaded('memcached')) { throw new RuntimeException('The bootstrap fixture must run under PHP -n.'); }

class Memcached {
    public const GET_EXTENDED = 2;
    public const GET_PRESERVE_ORDER = 1;
    public const RES_SUCCESS = 0;
    public const RES_NOTFOUND = 16;
    public const RES_NOTSTORED = 14;
    public const RES_DATA_EXISTS = 12;
    public const RES_CONNECTION_FAILURE = 3;
    public const RES_E2BIG = 37;
    public const RES_PAYLOAD_FAILURE = -1001;
    public const RES_BAD_KEY_PROVIDED = 33;
    public const OPT_CONNECT_TIMEOUT = 14;
    public const OPT_POLL_TIMEOUT = 8;
    public const OPT_RECV_TIMEOUT = 5;
    public const OPT_SEND_TIMEOUT = 4;
    public const OPT_TCP_NODELAY = 1;
    public const OPT_COMPRESSION = -1001;
    public const OPT_BINARY_PROTOCOL = 18;
    public static bool $transportDown = false;
    public static int $casFailuresRemaining = 0;
    private int $code = 0;

    public function setOption($key, $value): bool { return true; }
    public function addServer($host, $port, $weight = 0): bool { return true; }
    public function setSaslAuthData($username, $password): bool { return true; }
    public function getResultCode(): int { return $this->code; }
    public function getResultMessage(): string { return $this->code === self::RES_CONNECTION_FAILURE ? 'CONNECTION FAILURE' : ( $this->code === self::RES_SUCCESS ? 'SUCCESS' : 'CACHE RESULT' ); }
    private function transact(callable $callback) {
        if (self::$transportDown) { $this->code = self::RES_CONNECTION_FAILURE; return false; }
        $file = $GLOBALS['avan_bootstrap_transport_file'];
        $handle = fopen($file, 'c+b');
        if (!$handle || !flock($handle, LOCK_EX)) { throw new RuntimeException('Fixture transport lock unavailable.'); }
        try {
            $bytes = stream_get_contents($handle);
            $state = $bytes === '' ? ['serial' => 0, 'entries' => []] : unserialize($bytes);
            foreach ($state['entries'] as $key => $entry) { if ($entry['expires'] > 0 && $entry['expires'] <= time()) { unset($state['entries'][$key]); } }
            $result = $callback($state);
            rewind($handle); ftruncate($handle, 0); fwrite($handle, serialize($state)); fflush($handle);
            return $result;
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }
    public function get($key, $callback = null, $flags = 0) {
        return $this->transact(function (&$state) use ($key, $flags) {
            if (!isset($state['entries'][$key])) { $this->code = self::RES_NOTFOUND; return false; }
            $entry = $state['entries'][$key]; $this->code = self::RES_SUCCESS;
            $value = unserialize($entry['value']);
            return ($flags & self::GET_EXTENDED) ? ['value' => $value, 'cas' => $entry['cas'], 'flags' => 0] : $value;
        });
    }
    public function getMulti(array $keys, $flags = 0) {
        return $this->transact(function (&$state) use ($keys, $flags) {
            $result = [];
            foreach ($keys as $key) {
                if (!isset($state['entries'][$key])) { if ($flags & self::GET_PRESERVE_ORDER) { $result[$key] = null; } continue; }
                $entry = $state['entries'][$key]; $value = unserialize($entry['value']);
                $result[$key] = ($flags & self::GET_EXTENDED) ? ['value' => $value, 'cas' => $entry['cas'], 'flags' => 0] : $value;
            }
            $this->code = self::RES_SUCCESS; return $result;
        });
    }
    private function write(string $method, $key, $value, $expire, $cas = null): bool {
        return (bool)$this->transact(function (&$state) use ($method, $key, $value, $expire, $cas) {
            $exists = isset($state['entries'][$key]);
            if ($method === 'cas' && self::$casFailuresRemaining > 0) { self::$casFailuresRemaining--; $this->code = self::RES_DATA_EXISTS; return false; }
            if ($method === 'add' && $exists) { $this->code = self::RES_NOTSTORED; return false; }
            if (($method === 'replace' || $method === 'cas') && !$exists) { $this->code = self::RES_NOTFOUND; return false; }
            if ($method === 'cas' && $state['entries'][$key]['cas'] !== $cas) { $this->code = self::RES_DATA_EXISTS; return false; }
            $state['entries'][$key] = ['value' => serialize($value), 'expires' => $expire === 0 ? 0 : ($expire > 2592000 ? $expire : time() + $expire), 'cas' => ++$state['serial']];
            $this->code = self::RES_SUCCESS; return true;
        });
    }
    public function set($key, $value, $expire = 0): bool { return $this->write('set', $key, $value, $expire); }
    public function add($key, $value, $expire = 0): bool { return $this->write('add', $key, $value, $expire); }
    public function replace($key, $value, $expire = 0): bool { return $this->write('replace', $key, $value, $expire); }
    public function cas($cas, $key, $value, $expire = 0): bool { return $this->write('cas', $key, $value, $expire, $cas); }
    public function delete($key, $delay = 0): bool {
        return (bool)$this->transact(function (&$state) use ($key) {
            if (!isset($state['entries'][$key])) { $this->code = self::RES_NOTFOUND; return false; }
            unset($state['entries'][$key]); $this->code = self::RES_SUCCESS; return true;
        });
    }
    public static function fixtureRemoveGenerations(): void {
        $client = new self();
        $client->transact(static function (&$state): void {
            foreach (array_keys($state['entries']) as $key) { if (substr($key, -6) === ':epoch' || strpos($key, ':group:') !== false) { unset($state['entries'][$key]); } }
        });
    }
    public function flush(): bool { throw new RuntimeException('Production code must never flush the entire daemon.'); }
}
