<?php
/**
 * Outbound HTTP failure raised by Http\Client (message already redacted).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Internal codes: bad_method, bad_url, insecure_url, forbidden_tools, transport (WP-05 catalogue maps them).
 */
final class Http_Error extends \RuntimeException {

	/**
	 * Internal error code.
	 *
	 * @var string
	 */
	public string $error_code;

	/**
	 * HTTP status, 0 when no response.
	 *
	 * @var int
	 */
	public int $status;

	/**
	 * Constructor.
	 *
	 * @param string $error_code Internal code.
	 * @param int    $status     HTTP status.
	 * @param string $message    Redacted message.
	 */
	public function __construct( string $error_code, int $status = 0, string $message = '' ) {
		$this->error_code = $error_code;
		$this->status     = $status;
		parent::__construct( '' === $message ? $error_code : $message, $status );
	}
}
