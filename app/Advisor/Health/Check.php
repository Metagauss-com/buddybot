<?php
/**
 * Health check contract (SRS 10 LOG-080).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One passive check (no network, no secrets).
 */
interface Check {

	/**
	 * Stable id (LOG-080 table).
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Runs the check.
	 *
	 * @return Result
	 */
	public function run(): Result;
}
