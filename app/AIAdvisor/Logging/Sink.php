<?php
/**
 * Log sink contract.
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Logging;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Receives already-redacted records (LOG-023).
 */
interface Sink {

	/**
	 * Writes a batch of records. May throw; the Logger catches.
	 *
	 * @param array[] $records Records (columns of dpwap_ai_log, context as array).
	 * @return void
	 */
	public function write( array $records ): void;
}
