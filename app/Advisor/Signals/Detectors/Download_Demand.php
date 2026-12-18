<?php
/**
 * Download demand detector (SRS 04 8.4, GOO-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals\Detectors;

use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Signals\Signal;

defined( 'ABSPATH' ) || exit;

/**
 * Per-item download counts do not exist (D-080): always `skipped:no_item_counts`; business_boost stays 0.
 */
final class Download_Demand implements Detector {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'download_demand';
	}

	/**
	 * Data needs.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return array( 'downloads' );
	}

	/**
	 * Detects.
	 *
	 * @param Detector_Context $ctx Context.
	 * @return Signal[]|\WP_Error
	 */
	public function detect( Detector_Context $ctx ) {
		return Detector_Context::skip( 'no_item_counts' );
	}
}
