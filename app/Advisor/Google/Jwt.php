<?php
/**
 * RS256 JWT for the service-account token call (SRS 04 GOO-022). No library (AIP-003 spirit).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds and signs a compact JWT with openssl_sign. Key material lives in local variables only.
 */
final class Jwt {

	/**
	 * Test seam: replaces the openssl availability check.
	 *
	 * @var callable|null
	 */
	private static $openssl_check = null;

	/**
	 * Signs claims.
	 *
	 * @param array  $claims          Claims.
	 * @param string $private_key_pem PEM private key.
	 * @return string|\WP_Error
	 */
	public static function sign( array $claims, string $private_key_pem ) {
		if ( ! self::openssl_available() ) {
			return Errors::make( 'openssl_missing', 'service_account', 0, 0, 'openssl_missing' );
		}
		$header  = self::b64(
			(string) wp_json_encode(
				array(
					'alg' => 'RS256',
					'typ' => 'JWT',
				)
			)
		);
		$payload = self::b64( (string) wp_json_encode( $claims ) );
		$input   = $header . '.' . $payload;
		$sig     = '';
		$ok      = false;
		try {
			$ok = openssl_sign( $input, $sig, $private_key_pem, OPENSSL_ALGO_SHA256 );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		unset( $private_key_pem );
		if ( ! $ok || '' === $sig ) {
			return Errors::make( 'sa_invalid', 'service_account', 0, 0, 'sign_failed' );
		}
		return $input . '.' . self::b64( $sig );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $s Bytes.
	 * @return string
	 */
	public static function b64( string $s ): string {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT encoding (RFC 7515), not obfuscation
	}

	/**
	 * Whether openssl signing is available.
	 *
	 * @return bool
	 */
	public static function openssl_available(): bool {
		if ( null !== self::$openssl_check ) {
			return (bool) call_user_func( self::$openssl_check );
		}
		return extension_loaded( 'openssl' ) && function_exists( 'openssl_sign' );
	}

	/**
	 * Overrides the openssl check.
	 *
	 * @internal tests only.
	 * @param callable|null $check Check or null.
	 * @return void
	 */
	public static function override_openssl_check_for_tests( ?callable $check ): void {
		self::$openssl_check = $check;
	}
}
