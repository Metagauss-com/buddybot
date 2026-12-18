<?php
/**
 * Google error builder (SRS 04 section 10).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds `dpwap_ai_<code>` errors with data {source, status, retryable, retry_after, raw_code}. Never a body, token or query.
 */
final class Errors {

	public const TRANSIENT = array( 'google_rate_limit', 'google_server' );

	/**
	 * Error.
	 *
	 * @param string $code        Internal code without prefix.
	 * @param string $source      Source id.
	 * @param int    $status      HTTP status or 0.
	 * @param int    $retry_after Seconds or 0.
	 * @param string $raw_code    Raw reason from Google or ours (sanitised key).
	 * @param array  $extra       Extra safe data (fix hint, meta).
	 * @return \WP_Error
	 */
	public static function make( string $code, string $source, int $status = 0, int $retry_after = 0, string $raw_code = '', array $extra = array() ): \WP_Error {
		$entry = ErrorCatalogue::get( ErrorCatalogue::for_code( $code ) );
		return new \WP_Error(
			'dpwap_ai_' . $code,
			(string) $entry['admin_message'],
			array(
				'source'      => $source,
				'status'      => $status,
				'retryable'   => in_array( $code, self::TRANSIENT, true ),
				'retry_after' => max( 0, $retry_after ),
				'raw_code'    => substr( (string) preg_replace( '/[^A-Za-z0-9_.-]/', '', $raw_code ), 0, 64 ),
			) + $extra
		);
	}

	/**
	 * Internal code (without prefix) of an error.
	 *
	 * @param \WP_Error $e Error.
	 * @return string
	 */
	public static function code( \WP_Error $e ): string {
		$c = (string) $e->get_error_code();
		return 0 === strpos( $c, 'dpwap_ai_' ) ? substr( $c, 9 ) : $c;
	}

	/**
	 * Unsupported-method error (A-09-12).
	 *
	 * @param string $source Source id.
	 * @return \WP_Error
	 */
	public static function not_supported( string $source ): \WP_Error {
		return self::make( 'google_not_supported', $source );
	}

	/**
	 * Caught-throwable error (A-09-12). Never carries the message.
	 *
	 * @param string $source Source id.
	 * @return \WP_Error
	 */
	public static function internal( string $source ): \WP_Error {
		return self::make( 'google_internal', $source, 0, 0, 'exception' );
	}
}
