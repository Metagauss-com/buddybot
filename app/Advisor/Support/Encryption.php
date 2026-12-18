<?php
/**
 * Envelope encryption for stored secrets (SRS 05 AIP-070..073, SRS 12 NFR-013).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encrypts and decrypts secret strings.
 *
 * Envelope: `dpwap1:<method>:<base64( payload )>` (AIP-070, A-04-1).
 * - sodium:     payload = nonce(24) || secretbox ciphertext+tag.
 * - openssl:    payload = iv(12) || tag(16) || ciphertext (AES-256-GCM, AIP-072).
 * - opensslcbc: payload = iv(16) || hmac-sha256(32) || ciphertext (AES-256-CBC, encrypt-then-MAC over iv||ciphertext).
 *
 * Key material = wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) . pepper, where pepper is the
 * DPWAP_AI_SECRET_KEY constant (non-empty string) or 'dpwap_ai_v1' (AIP-071). Every key is bound to a
 * per-secret context string `dpwap_ai:v1:<context>` (NFR-013), so an envelope copied into another
 * option does not decrypt. DPWAP_AI_SECRET_KEY_PREVIOUS (A-04-3, D-067) is tried only when the
 * current key fails.
 */
final class Encryption {

	public const PREFIX             = 'dpwap1';
	public const METHOD_SODIUM      = 'sodium';
	public const METHOD_OPENSSL     = 'openssl';
	public const METHOD_OPENSSL_CBC = 'opensslcbc';
	public const DEFAULT_PEPPER     = 'dpwap_ai_v1';

	/**
	 * Method availability override.
	 *
	 * @internal tests only.
	 * @var array<string,bool>|null
	 */
	private static ?array $available_override = null;

	/**
	 * Best available method: sodium, then AES-256-GCM, then AES-256-CBC+HMAC, else '' (AIP-073).
	 *
	 * @return string
	 */
	public static function available_method(): string {
		foreach ( array( self::METHOD_SODIUM, self::METHOD_OPENSSL, self::METHOD_OPENSSL_CBC ) as $method ) {
			if ( self::method_available( $method ) ) {
				return $method;
			}
		}
		return '';
	}

	/**
	 * Whether one method works on this host.
	 *
	 * @param string $method Method name.
	 * @return bool
	 */
	public static function method_available( string $method ): bool {
		if ( null !== self::$available_override ) {
			return ! empty( self::$available_override[ $method ] );
		}
		switch ( $method ) {
			case self::METHOD_SODIUM:
				return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_generichash' );
			case self::METHOD_OPENSSL:
				return self::openssl_has( 'aes-256-gcm' ) && function_exists( 'hash_hkdf' );
			case self::METHOD_OPENSSL_CBC:
				return self::openssl_has( 'aes-256-cbc' ) && function_exists( 'hash_hkdf' );
		}
		return false;
	}

	/**
	 * Encrypts a secret.
	 *
	 * @param string      $plain   Plaintext.
	 * @param string      $context Secret name, e.g. 'provider:anthropic'.
	 * @param string|null $method  Forced method, or null for the best available.
	 * @return string Envelope.
	 * @throws Encryption_Unavailable When no (or the forced) method is available.
	 */
	public static function encrypt( string $plain, string $context, ?string $method = null ): string {
		$method = null === $method ? self::available_method() : $method;
		if ( '' === $method || ! self::method_available( $method ) ) {
			throw new Encryption_Unavailable( 'No encryption method available.' );
		}
		$material = self::material( self::pepper() );
		switch ( $method ) {
			case self::METHOD_SODIUM:
				$key     = self::sodium_key( $material, $context );
				$nonce   = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$payload = $nonce . sodium_crypto_secretbox( $plain, $nonce, $key );
				sodium_memzero( $key );
				break;
			case self::METHOD_OPENSSL:
				$key     = self::hkdf( $material, 'dpwap_ai:v1:' . $context );
				$iv      = random_bytes( 12 );
				$tag     = '';
				$cipher  = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
				$key     = str_repeat( "\0", 32 );
				$payload = false === $cipher ? '' : $iv . $tag . $cipher;
				break;
			default:
				$key     = self::hkdf( $material, 'dpwap_ai:v1:' . $context );
				$mac_key = self::hkdf( $material, 'dpwap_ai:v1:mac:' . $context );
				$iv      = random_bytes( 16 );
				$cipher  = openssl_encrypt( $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
				$payload = false === $cipher ? '' : $iv . hash_hmac( 'sha256', $iv . $cipher, $mac_key, true ) . $cipher;
				$key     = str_repeat( "\0", 32 );
				$mac_key = str_repeat( "\0", 32 );
				break;
		}
		if ( '' === $payload ) {
			throw new Encryption_Unavailable( 'Encryption failed.' );
		}
		return self::PREFIX . ':' . $method . ':' . base64_encode( $payload ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encrypted envelope transport encoding, not code obfuscation.
	}

	/**
	 * Decrypts an envelope. Null on any failure; never throws, never warns.
	 *
	 * @param string $envelope Envelope.
	 * @param string $context  Secret name used at encryption.
	 * @return string|null
	 */
	public static function decrypt( string $envelope, string $context ): ?string {
		return self::decrypt_with_info( $envelope, $context )['plain'];
	}

	/**
	 * Decrypts and tells whether the previous pepper was needed (lazy rotation, A-04-3).
	 *
	 * @param string $envelope Envelope.
	 * @param string $context  Secret name.
	 * @return array{plain:?string,previous:bool}
	 */
	public static function decrypt_with_info( string $envelope, string $context ): array {
		$plain = self::decrypt_with_pepper( $envelope, $context, self::pepper() );
		if ( null !== $plain ) {
			return array(
				'plain'    => $plain,
				'previous' => false,
			);
		}
		$previous = self::previous_pepper();
		if ( null !== $previous ) {
			$plain = self::decrypt_with_pepper( $envelope, $context, $previous );
			if ( null !== $plain ) {
				return array(
					'plain'    => $plain,
					'previous' => true,
				);
			}
		}
		return array(
			'plain'    => null,
			'previous' => false,
		);
	}

	/**
	 * Whether a value looks like an envelope of a known method.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function is_envelope( string $value ): bool {
		return 1 === preg_match( '/^' . self::PREFIX . ':(sodium|openssl|opensslcbc):[A-Za-z0-9+\/]+={0,2}$/', $value );
	}

	/**
	 * Envelope method, or '' when not an envelope.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function method_of( string $value ): string {
		return self::is_envelope( $value ) ? explode( ':', $value, 3 )[1] : '';
	}

	/**
	 * First 8 hex chars of sha256 of the key derived for context 'fingerprint' (never the key).
	 *
	 * @return string
	 */
	public static function key_fingerprint(): string {
		$key = hash_hmac( 'sha256', 'dpwap_ai:v1:fingerprint', self::material( self::pepper() ), true );
		$out = substr( hash( 'sha256', $key ), 0, 8 );
		$key = str_repeat( "\0", 32 );
		return $out;
	}

	/**
	 * Overrides method availability.
	 *
	 * @internal tests only.
	 * @param array<string,bool>|null $available Method => available, or null to reset.
	 * @return void
	 */
	public static function override_available_for_tests( ?array $available ): void {
		self::$available_override = $available;
	}

	/**
	 * Decrypts with one pepper.
	 *
	 * @param string $envelope Envelope.
	 * @param string $context  Context.
	 * @param string $pepper   Pepper.
	 * @return string|null
	 */
	private static function decrypt_with_pepper( string $envelope, string $context, string $pepper ): ?string {
		try {
			if ( ! self::is_envelope( $envelope ) ) {
				return null;
			}
			list( , $method, $b64 ) = explode( ':', $envelope, 3 );
			$payload                = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- encrypted envelope transport encoding, not code obfuscation.
			if ( false === $payload || ! self::method_available( $method ) ) {
				return null;
			}
			$material = self::material( $pepper );
			if ( self::METHOD_SODIUM === $method ) {
				$nonce_len = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
				if ( strlen( $payload ) < $nonce_len + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
					return null;
				}
				$key   = self::sodium_key( $material, $context );
				$plain = sodium_crypto_secretbox_open( substr( $payload, $nonce_len ), substr( $payload, 0, $nonce_len ), $key );
				sodium_memzero( $key );
				return false === $plain ? null : $plain;
			}
			if ( self::METHOD_OPENSSL === $method ) {
				if ( strlen( $payload ) < 28 ) {
					return null;
				}
				$key   = self::hkdf( $material, 'dpwap_ai:v1:' . $context );
				$plain = openssl_decrypt( substr( $payload, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $payload, 0, 12 ), substr( $payload, 12, 16 ) );
				$key   = str_repeat( "\0", 32 );
				return false === $plain ? null : $plain;
			}
			if ( strlen( $payload ) < 64 ) {
				return null;
			}
			$key     = self::hkdf( $material, 'dpwap_ai:v1:' . $context );
			$mac_key = self::hkdf( $material, 'dpwap_ai:v1:mac:' . $context );
			$iv      = substr( $payload, 0, 16 );
			$mac     = substr( $payload, 16, 32 );
			$cipher  = substr( $payload, 48 );
			$plain   = null;
			if ( hash_equals( hash_hmac( 'sha256', $iv . $cipher, $mac_key, true ), $mac ) ) {
				$out   = openssl_decrypt( $cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
				$plain = false === $out ? null : $out;
			}
			$key     = str_repeat( "\0", 32 );
			$mac_key = str_repeat( "\0", 32 );
			return $plain;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Current pepper (AIP-071).
	 *
	 * @return string
	 */
	private static function pepper(): string {
		if ( defined( 'DPWAP_AI_SECRET_KEY' ) && is_string( DPWAP_AI_SECRET_KEY ) && '' !== DPWAP_AI_SECRET_KEY ) {
			return DPWAP_AI_SECRET_KEY;
		}
		return self::DEFAULT_PEPPER;
	}

	/**
	 * Previous pepper for planned rotation, or null.
	 *
	 * @return string|null
	 */
	private static function previous_pepper(): ?string {
		if ( defined( 'DPWAP_AI_SECRET_KEY_PREVIOUS' ) && is_string( DPWAP_AI_SECRET_KEY_PREVIOUS ) && '' !== DPWAP_AI_SECRET_KEY_PREVIOUS ) {
			return DPWAP_AI_SECRET_KEY_PREVIOUS;
		}
		return null;
	}

	/**
	 * Key material.
	 *
	 * @param string $pepper Pepper.
	 * @return string
	 */
	private static function material( string $pepper ): string {
		return wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) . $pepper;
	}

	/**
	 * Sodium key for a context.
	 *
	 * @param string $material Material.
	 * @param string $context  Context.
	 * @return string
	 */
	private static function sodium_key( string $material, string $context ): string {
		return sodium_crypto_generichash( $material . '|dpwap_ai:v1:' . $context, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * HKDF-SHA256 32-byte key.
	 *
	 * @param string $material Material.
	 * @param string $info     Info string.
	 * @return string
	 */
	private static function hkdf( string $material, string $info ): string {
		return hash_hkdf( 'sha256', $material, 32, $info );
	}

	/**
	 * Whether OpenSSL offers a cipher.
	 *
	 * @param string $cipher Cipher name.
	 * @return bool
	 */
	private static function openssl_has( string $cipher ): bool {
		if ( ! function_exists( 'openssl_get_cipher_methods' ) || ! function_exists( 'openssl_encrypt' ) ) {
			return false;
		}
		return in_array( $cipher, array_map( 'strtolower', openssl_get_cipher_methods() ), true );
	}
}
