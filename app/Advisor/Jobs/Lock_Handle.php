<?php
/**
 * Held lock (SRS 08 JOB-130).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable: name, owner (32 hex), exact stored JSON value and expiry.
 */
final class Lock_Handle {

	/**
	 * Lock name.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Owner token.
	 *
	 * @var string
	 */
	private string $owner;

	/**
	 * Exact stored value.
	 *
	 * @var string
	 */
	private string $value;

	/**
	 * Expiry (unix).
	 *
	 * @var int
	 */
	private int $expires;

	/**
	 * Constructor.
	 *
	 * @param string $name    Lock name.
	 * @param string $owner   Owner token.
	 * @param string $value   Stored JSON.
	 * @param int    $expires Expiry.
	 */
	public function __construct( string $name, string $owner, string $value, int $expires ) {
		$this->name    = $name;
		$this->owner   = $owner;
		$this->value   = $value;
		$this->expires = $expires;
	}

	/**
	 * Lock name.
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Owner token.
	 *
	 * @return string
	 */
	public function owner(): string {
		return $this->owner;
	}

	/**
	 * Exact stored JSON.
	 *
	 * @return string
	 */
	public function value(): string {
		return $this->value;
	}

	/**
	 * Expiry.
	 *
	 * @return int
	 */
	public function expires(): int {
		return $this->expires;
	}

	/**
	 * Copy with a new expiry and value.
	 *
	 * @param int    $expires Expiry.
	 * @param string $value   Stored JSON.
	 * @return self
	 */
	public function with_expires( int $expires, string $value = '' ): self {
		return new self( $this->name, $this->owner, '' === $value ? $this->value : $value, $expires );
	}

	/**
	 * Array view (no secrets: the owner token only authorises releasing this lock).
	 *
	 * @return array
	 */
	public function to_array(): array {
		return array(
			'name'    => $this->name,
			'owner'   => $this->owner,
			'expires' => $this->expires,
		);
	}
}
