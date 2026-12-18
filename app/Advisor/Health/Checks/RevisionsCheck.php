<?php
/**
 * Health check: post revisions.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Health\Checks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;

/**
 * Warn (AI-APL-011 family) when WP_POST_REVISIONS is false or 0.
 */
final class RevisionsCheck implements Check {

	/**
	 * Setting override (tests); null reads WP_POST_REVISIONS.
	 *
	 * @var mixed
	 */
	private $setting;

	/**
	 * Constructor.
	 *
	 * @param mixed $setting Override.
	 */
	public function __construct( $setting = null ) {
		$this->setting = $setting;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'revisions';
	}

	/**
	 * Runs.
	 *
	 * @return Result
	 */
	public function run(): Result {
		$v = $this->setting;
		if ( null === $v ) {
			$v = defined( 'WP_POST_REVISIONS' ) ? WP_POST_REVISIONS : true;
		}
		if ( false === $v || 0 === $v || '0' === $v ) {
			return new Result( 'revisions', 'warn', 'AI-APL-011' );
		}
		return new Result( 'revisions', 'ok' );
	}
}
