<?php
/** Persistent stop latch: an outage must not revive pre-outage cached data. */
defined( 'ABSPATH' ) || exit;

final class Avan_Cache_Guard {

    public const MARKER = 'AVAN_OBJECT_CACHE_LATCH_V1';

    public static function path(): string {
        return WP_CONTENT_DIR . '/avan-object-cache-disabled.php';
    }

    public static function is_tripped(): bool {
        clearstatcache( true, self::path() );
        return file_exists( self::path() ) || is_link( self::path() );
    }

    public static function trip( string $reason = 'backend' ): bool {
        if ( self::is_tripped() ) {
            return self::is_owned();
        }
        $reason = substr( preg_replace( '/[^a-z0-9_-]/i', '', $reason ), 0, 64 );
        $body = "<?php\n/* " . self::MARKER . " */\nif ( ! defined( 'ABSPATH' ) ) { exit; }\nreturn " . var_export( array( 'time' => time(), 'reason' => $reason ), true ) . ";\n";
        // Exclusive creation cannot replace an administrator's file or another request's latch.
        $handle = @fopen( self::path(), 'x' );
        if ( ! $handle ) {
            return self::is_tripped() && self::is_owned();
        }
        $written = @fwrite( $handle, $body );
        @fflush( $handle );
        @fclose( $handle );
        @chmod( self::path(), 0644 );
        clearstatcache( true, self::path() );
        // A partial marker remains a stop latch, never an instruction to resume persistence.
        return $written === strlen( $body );
    }

    private static function is_owned(): bool {
        if ( is_link( self::path() ) || ! is_file( self::path() ) ) {
            return false;
        }
        $head = @file_get_contents( self::path(), false, null, 0, 128 );
        return is_string( $head ) && strpos( $head, '<?php' . "\n/* " . self::MARKER . ' */' ) === 0;
    }

    public static function clear(): bool {
        if ( ! self::is_tripped() ) {
            return true;
        }
        if ( ! self::is_owned() ) {
            return false;
        }
        $removed = @unlink( self::path() );
        clearstatcache( true, self::path() );
        return $removed && ! self::is_tripped();
    }

    public static function status(): array {
        return array(
            'tripped' => self::is_tripped(),
            'owned' => self::is_tripped() && self::is_owned(),
            'time' => is_file( self::path() ) ? (int) @filemtime( self::path() ) : 0,
        );
    }
}
