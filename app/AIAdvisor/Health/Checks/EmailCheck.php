<?php
/**
 * Health check: email (test path arrives in WP-17).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Health\Checks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DPWAP\AIAdvisor\Health\Check;
use DPWAP\AIAdvisor\Health\Result;

/**
 * Always skip until WP-17 adds the test-email path.
 */
final class EmailCheck implements Check {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'email';
	}

	/**
	 * Runs.
	 *
	 * @return Result
	 */
	public function run(): Result {
		return new Result( 'email', 'skip' );
	}
}
