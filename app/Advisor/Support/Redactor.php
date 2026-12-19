<?php
/**
 * Secret and personal-data redaction for logs, bundles, notices and errors (SRS 10 LOG-060..065).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Redacts values by key (LOG-061) and by pattern (LOG-062). Idempotent.
 */
final class Redactor {

	public const KEY_PATTERN = '/(api[_-]?key|authorization|auth|bearer|token|secret|password|passwd|pwd|private[_-]?key|client[_-]?secret|refresh|cookie|nonce|license[_-]?key|x-api-key|set-cookie)/i';
	public const KEY_ALLOW   = array( 'tokens_in', 'tokens_out', 'max_tokens', 'token_count' );
	public const MIN_SECRET  = 8;
	public const MAX_DEPTH   = 32;

	/**
	 * Exact secrets known in this request.
	 *
	 * @var string[]
	 */
	private static array $secrets = array();

	/**
	 * Registers an exact secret string for this request (ignored when shorter than 8 chars).
	 *
	 * @param string $plain Secret.
	 * @return void
	 */
	public static function add_secret( string $plain ): void {
		if ( strlen( $plain ) < self::MIN_SECRET || in_array( $plain, self::$secrets, true ) ) {
			return;
		}
		self::$secrets[] = $plain;
		usort(
			self::$secrets,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
	}

	/**
	 * Clears registered secrets.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function reset_secrets(): void {
		self::$secrets = array();
	}

	/**
	 * Redacts any value: arrays and objects at any depth (objects become arrays), strings incl. JSON.
	 *
	 * @param mixed  $value   Value.
	 * @param string $level   Log level (debug, info, warning, error).
	 * @param string $context Context, e.g. 'gsc_query'.
	 * @return mixed
	 */
	public function redact( $value, string $level = 'info', string $context = '' ) {
		return $this->walk( $value, $level, $context, 0 );
	}

	/**
	 * Redacts a string by pattern (a JSON string is decoded, redacted and re-encoded).
	 *
	 * @param string $s       String.
	 * @param string $level   Level.
	 * @param string $context Context.
	 * @return string
	 */
	public function redact_string( string $s, string $level = 'info', string $context = '' ): string {
		$trim = ltrim( $s );
		if ( '' !== $trim && ( '{' === $trim[0] || '[' === $trim[0] ) ) {
			$decoded = json_decode( $s, true );
			if ( is_array( $decoded ) ) {
				$encoded = wp_json_encode( $this->walk( $decoded, $level, $context, 0 ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				if ( is_string( $encoded ) ) {
					return $encoded;
				}
			}
		}
		return $this->patterns( $s, $level, $context );
	}

	/**
	 * Exception class and redacted message; URLs lose their query strings (LOG-064).
	 *
	 * @param \Throwable $e Throwable.
	 * @return string
	 */
	public function redact_throwable( \Throwable $e ): string {
		$message = (string) preg_replace_callback(
			'#https?://[^\s"\'<>]+#i',
			static function ( $m ) {
				return Redactor::strip_query( $m[0] );
			},
			$e->getMessage()
		);
		return get_class( $e ) . ': ' . $this->redact_string( $message );
	}

	/**
	 * URL without query string and fragment.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function strip_query( string $url ): string {
		$cut = strcspn( $url, '?#' );
		return substr( $url, 0, $cut );
	}

	/**
	 * Recursive walk.
	 *
	 * @param mixed  $value   Value.
	 * @param string $level   Level.
	 * @param string $context Context.
	 * @param int    $depth   Depth.
	 * @return mixed
	 */
	private function walk( $value, string $level, string $context, int $depth ) {
		if ( is_object( $value ) ) {
			$value = $value instanceof \Throwable ? $this->redact_throwable( $value ) : get_object_vars( $value );
		}
		if ( is_string( $value ) ) {
			return $this->redact_string( $value, $level, $context );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( $depth >= self::MAX_DEPTH ) {
			return '[redacted:depth]';
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && ! in_array( strtolower( $key ), self::KEY_ALLOW, true ) && preg_match( self::KEY_PATTERN, $key ) ) {
				$out[ $key ] = '[redacted]';
				continue;
			}
			$out[ $key ] = $this->walk( $item, $level, $context, $depth + 1 );
		}
		return $out;
	}

	/**
	 * Value patterns in LOG-062 order.
	 *
	 * @param string $s       String.
	 * @param string $level   Level.
	 * @param string $context Context.
	 * @return string
	 */
	private function patterns( string $s, string $level, string $context ): string {
		foreach ( self::$secrets as $secret ) {
			$s = str_replace( $secret, '[redacted:secret]', $s );
		}
		$s = (string) preg_replace( '/-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]+?-----END [A-Z ]*PRIVATE KEY-----/', '[redacted:private-key]', $s );
		$s = (string) preg_replace( '/eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/', '[redacted:jwt]', $s );
		$s = (string) preg_replace( array( '/sk-ant-[A-Za-z0-9_-]{20,}/', '/sk-proj-[A-Za-z0-9_-]{20,}/', '/sk-[A-Za-z0-9_-]{20,}/', '/AIza[0-9A-Za-z_-]{30,}/' ), '[redacted:key]', $s );
		$s = (string) preg_replace( array( '/ya29\.[0-9A-Za-z_-]{20,}/', '/1\/\/[0-9A-Za-z_-]{20,}/' ), '[redacted:token]', $s );
		$s = (string) preg_replace( '/Bearer\s+[A-Za-z0-9._~+\/-]+=*/', 'Bearer [redacted]', $s );
		// Freemius licence keys (NFR-036; WP-20a).
		$s = (string) preg_replace( '/\bsk_[^\s"\'<>]{20,}/', '[redacted:license-key]', $s );
		$s = (string) preg_replace( '/"private_key"\s*:\s*"[^"]+"/', '"private_key":"[redacted]"', $s );
		if ( 'debug' === $level && 'gsc_query' === $context ) {
			$s = (string) preg_replace( '/([A-Za-z0-9._%+-]{1,64})@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', '[redacted:email]', $s );
		} else {
			$s = (string) preg_replace_callback(
				'/([A-Za-z0-9._%+-]{1,64})@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/',
				static function ( $m ) {
					return substr( $m[1], 0, 1 ) . '***@' . $m[2];
				},
				$s
			);
		}
		if ( 'gsc_query' === $context ) {
			$s = (string) preg_replace( '/\+?\d[\d\s().-]{8,}\d/', '[redacted:number]', $s );
		}
		$paths = array();
		if ( defined( 'WP_CONTENT_DIR' ) && strlen( (string) WP_CONTENT_DIR ) > 1 ) {
			$paths[ rtrim( (string) WP_CONTENT_DIR, '/\\' ) ] = '{CONTENT}';
		}
		if ( defined( 'ABSPATH' ) && strlen( (string) ABSPATH ) > 1 ) {
			$paths[ rtrim( (string) ABSPATH, '/\\' ) ] = '{ABSPATH}';
		}
		uksort(
			$paths,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( $paths as $path => $token ) {
			$s = str_replace( $path, $token, $s );
		}
		return $s;
	}
}
