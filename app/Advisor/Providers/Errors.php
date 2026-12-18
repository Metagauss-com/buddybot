<?php
/**
 * Provider error codes and builders (SRS 05 section 6.1, AIP-002).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Http\ConsentRequired;
use BuddyBot\Advisor\Http\Http_Error;
use BuddyBot\Advisor\Support\ErrorCatalogue;
use BuddyBot\Advisor\Support\Redactor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds WP_Error objects with the 6.1 data array.
 */
final class Errors {

	public const NOT_CONFIGURED    = 'dpwap_ai_not_configured';
	public const AUTH              = 'dpwap_ai_auth';
	public const RATE_LIMIT        = 'dpwap_ai_rate_limit';
	public const SPEND_CAP         = 'dpwap_ai_spend_cap';
	public const OVERLOADED        = 'dpwap_ai_overloaded';
	public const TIMEOUT           = 'dpwap_ai_timeout';
	public const NETWORK           = 'dpwap_ai_network';
	public const BAD_REQUEST       = 'dpwap_ai_bad_request';
	public const CONTEXT_TOO_LONG  = 'dpwap_ai_context_too_long';
	public const MODEL_UNAVAILABLE = 'dpwap_ai_model_unavailable';
	public const MODEL_NOT_ALLOWED = 'dpwap_ai_model_not_allowed';
	public const REFUSAL           = 'dpwap_ai_refusal';
	public const FILTERED          = 'dpwap_ai_filtered';
	public const TRUNCATED         = 'dpwap_ai_truncated';
	public const JSON_INVALID      = 'dpwap_ai_json_invalid';
	public const BLOCKED           = 'dpwap_ai_blocked';
	public const BUDGET_EXCEEDED   = 'dpwap_ai_budget_exceeded';
	public const NOT_SUPPORTED     = 'dpwap_ai_not_supported';
	public const ENCODE_FAILED     = 'dpwap_ai_encode_failed';
	public const INTERNAL          = 'dpwap_ai_internal';
	public const NOT_CONSENTED     = 'dpwap_ai_not_consented';
	public const EXCLUDED          = 'dpwap_ai_excluded';
	public const PRICE_UNKNOWN     = 'dpwap_ai_price_unknown';

	public const ALL = array( self::NOT_CONFIGURED, self::AUTH, self::RATE_LIMIT, self::SPEND_CAP, self::OVERLOADED, self::TIMEOUT, self::NETWORK, self::BAD_REQUEST, self::CONTEXT_TOO_LONG, self::MODEL_UNAVAILABLE, self::MODEL_NOT_ALLOWED, self::REFUSAL, self::FILTERED, self::TRUNCATED, self::JSON_INVALID, self::BLOCKED, self::BUDGET_EXCEEDED, self::NOT_SUPPORTED, self::ENCODE_FAILED, self::INTERNAL, self::NOT_CONSENTED, self::EXCLUDED, self::PRICE_UNKNOWN );

	public const RETRYABLE = array( self::RATE_LIMIT, self::OVERLOADED, self::TIMEOUT, self::NETWORK );

	public const MAX_RAW = 500;

	/**
	 * Builds an error with the 6.1 data array and a catalogue-backed message.
	 *
	 * @param string $code     Code (Errors constant).
	 * @param string $provider Provider id.
	 * @param array  $data     Data overrides (extra keys allowed, e.g. remaining).
	 * @return \WP_Error
	 */
	public static function make( string $code, string $provider, array $data = array() ): \WP_Error {
		$entry = ErrorCatalogue::get( ErrorCatalogue::for_code( $code ) );
		$base  = array(
			'provider'    => $provider,
			'status'      => null,
			'retryable'   => in_array( $code, self::RETRYABLE, true ),
			'retry_after' => null,
			'raw_code'    => '',
			'request_id'  => '',
			'usage'       => null,
		);
		return new \WP_Error( $code, (string) $entry['admin_message'], array_merge( $base, $data ) );
	}

	/**
	 * Generic HTTP status table (adapters may refine in WP-07).
	 *
	 * @param int    $status   HTTP status.
	 * @param string $body     Response body.
	 * @param array  $headers  Response headers.
	 * @param string $provider Provider id.
	 * @return \WP_Error
	 */
	public static function from_http( int $status, string $body, array $headers, string $provider ): \WP_Error {
		$headers     = array_change_key_case( $headers, CASE_LOWER );
		$retry_after = self::retry_after( $headers );
		$lower       = strtolower( $body );
		if ( 401 === $status || 403 === $status ) {
			$code = self::AUTH;
		} elseif ( 402 === $status ) {
			$code = self::SPEND_CAP;
		} elseif ( 429 === $status ) {
			$billing = false !== strpos( $lower, 'insufficient_quota' ) || false !== strpos( $lower, 'billing' ) || false !== strpos( $lower, 'credit' );
			$code    = null === $retry_after && $billing ? self::SPEND_CAP : self::RATE_LIMIT;
		} elseif ( 413 === $status ) {
			$code = self::CONTEXT_TOO_LONG;
		} elseif ( 404 === $status ) {
			$code = self::MODEL_UNAVAILABLE;
		} elseif ( in_array( $status, array( 500, 502, 503, 504, 529 ), true ) ) {
			$code = self::OVERLOADED;
		} else {
			$code = self::BAD_REQUEST;
		}
		return self::make(
			$code,
			$provider,
			array(
				'status'      => $status,
				'retry_after' => $retry_after,
				'raw_code'    => self::raw( $body ),
				'request_id'  => self::request_id( $headers ),
			)
		);
	}

	/**
	 * Converts a throwable (AIP-002).
	 *
	 * @param \Throwable $e        Throwable.
	 * @param string     $provider Provider id.
	 * @return \WP_Error
	 */
	public static function from_throwable( \Throwable $e, string $provider ): \WP_Error {
		if ( $e instanceof ConsentRequired ) {
			return self::make( self::NOT_CONSENTED, $provider, array( 'raw_code' => $e->reason ) );
		}
		if ( $e instanceof Http_Error ) {
			if ( 'transport' === $e->error_code ) {
				$msg  = strtolower( $e->getMessage() );
				$code = ( false !== strpos( $msg, 'timed out' ) || false !== strpos( $msg, 'curl error 28' ) || false !== strpos( $msg, 'timeout' ) ) ? self::TIMEOUT : self::NETWORK;
				return self::make(
					$code,
					$provider,
					array(
						'status'   => 0,
						'raw_code' => self::raw( $e->getMessage() ),
					)
				);
			}
			return self::make( self::INTERNAL, $provider, array( 'raw_code' => $e->error_code ) );
		}
		return self::make( self::INTERNAL, $provider, array( 'raw_code' => 'exception:' . get_class( $e ) ) );
	}

	/**
	 * Whether an error code is retryable at transport level.
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public static function is_retryable( string $code ): bool {
		return in_array( $code, self::RETRYABLE, true );
	}

	/**
	 * Redacted raw text cut to MAX_RAW chars.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function raw( string $text ): string {
		$redacted = ( new Redactor() )->redact_string( $text, 'warning', 'provider' );
		return substr( $redacted, 0, self::MAX_RAW );
	}

	/**
	 * Retry-After seconds (integer form only) or null.
	 *
	 * @param array $headers Lower-cased headers.
	 * @return int|null
	 */
	private static function retry_after( array $headers ): ?int {
		$v = $headers['retry-after'] ?? null;
		if ( is_array( $v ) ) {
			$v = reset( $v );
		}
		return is_numeric( $v ) ? max( 0, (int) $v ) : null;
	}

	/**
	 * Provider request id from headers, cut to 100.
	 *
	 * @param array $headers Lower-cased headers.
	 * @return string
	 */
	private static function request_id( array $headers ): string {
		foreach ( array( 'request-id', 'x-request-id', 'x-goog-request-id' ) as $h ) {
			if ( isset( $headers[ $h ] ) ) {
				$v = is_array( $headers[ $h ] ) ? reset( $headers[ $h ] ) : $headers[ $h ];
				return substr( preg_replace( '/[^A-Za-z0-9._:\-]/', '', (string) $v ), 0, 100 );
			}
		}
		return '';
	}
}
