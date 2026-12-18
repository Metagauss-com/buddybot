<?php
/**
 * Detector contract (SRS 06 PIP-223; adapted per A-10-1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Detectors;

defined( 'ABSPATH' ) || exit;

/**
 * One signal detector. `detect()` never throws: a detector that cannot run returns a
 * WP_Error made by Detector_Context::skip() (GOO-093 `skipped:<reason>`).
 */
interface Detector {

	/**
	 * Stable GOO-093 id.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Data needs: pairs|page_totals|query_totals|wp_signals|wp_search|downloads.
	 *
	 * @return string[]
	 */
	public function requires(): array;

	/**
	 * Runs the detector.
	 *
	 * @param Detector_Context $ctx Context.
	 * @return \BuddyBot\Advisor\Signals\Signal[]|\WP_Error
	 */
	public function detect( Detector_Context $ctx );
}
