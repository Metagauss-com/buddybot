<?php
/**
 * Result of a Secret_Store write.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Outcome of Secret_Store::set(). The message is translated and never contains the value.
 */
final class Secret_Result {

	/**
	 * Whether the secret was stored.
	 *
	 * @var bool
	 */
	public bool $ok;

	/**
	 * Status: stored | empty | too_long | constant | cannot_encrypt | unknown_id | write_failed.
	 *
	 * @var string
	 */
	public string $status;

	/**
	 * Translated message.
	 *
	 * @var string
	 */
	public string $message;

	/**
	 * Constructor.
	 *
	 * @param bool   $ok      Stored.
	 * @param string $status  Status.
	 * @param string $message Message.
	 */
	public function __construct( bool $ok, string $status, string $message = '' ) {
		$this->ok      = $ok;
		$this->status  = $status;
		$this->message = $message;
	}
}
