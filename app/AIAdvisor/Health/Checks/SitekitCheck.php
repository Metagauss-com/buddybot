<?php
/**
 * Health check `site_kit` (WP-09): detection and the incompatibility cooldown. No dispatch, no call.
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Health\Checks;

use DPWAP\AIAdvisor\Google\Sitekit_Source;
use DPWAP\AIAdvisor\Health\Check;
use DPWAP\AIAdvisor\Health\Result;
use DPWAP\AIAdvisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Skip when Site Kit is absent; warn while the 24 h incompatibility cooldown runs.
 */
final class SitekitCheck implements Check {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'site_kit';
	}

	/**
	 * Runs.
	 *
	 * @return Result
	 */
	public function run(): Result {
		if ( ! Sitekit_Source::installed() ) {
			return new Result( 'site_kit', 'skip' );
		}
		$inc = get_transient( Options::TRANSIENT_SITEKIT_INCOMPATIBLE );
		if ( is_array( $inc ) ) {
			return new Result( 'site_kit', 'warn', 'AI-GOO-011', array( 'version' => (string) ( $inc['version'] ?? '' ) ) );
		}
		return new Result( 'site_kit', 'ok', '', array( 'version' => Sitekit_Source::version() ) );
	}
}
