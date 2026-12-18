<?php
/**
 * Health check `google` (WP-09; passive: never makes a call).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Health\Checks;

use BuddyBot\Advisor\Google\Source_Manager;
use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the active-source map and the cached connection test. Skip when only rung B is in use.
 */
final class GoogleCheck implements Check {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'google';
	}

	/**
	 * Runs.
	 *
	 * @return Result
	 */
	public function run(): Result {
		$map     = Source_Manager::active_map();
		$methods = array_values( array_unique( array_intersect( $map, array( 'sitekit', 'service_account' ) ) ) );
		if ( array() === $methods ) {
			return new Result( 'google', 'skip', '', array( 'active' => $map ) );
		}
		$out  = 'ok';
		$code = '';
		foreach ( $methods as $m ) {
			$cached = get_transient( Options::TRANSIENT_GOOGLE_TEST_PREFIX . $m );
			if ( ! is_array( $cached ) || ! is_array( $cached['checks'] ?? null ) ) {
				if ( 'ok' === $out ) {
					$out = 'warn';
				}
				continue;
			}
			foreach ( $cached['checks'] as $c ) {
				$st = is_array( $c ) ? (string) ( $c['status'] ?? '' ) : '';
				if ( 'fail' === $st ) {
					return new Result(
						'google',
						'fail',
						ErrorCatalogue::for_code( (string) ( $c['code'] ?? '' ) ),
						array(
							'method' => $m,
							'check'  => (string) ( $c['id'] ?? '' ),
						)
					);
				}
				if ( 'warn' === $st && 'ok' === $out ) {
					$out  = 'warn';
					$code = ErrorCatalogue::for_code( (string) ( $c['code'] ?? '' ) );
				}
			}
		}
		return new Result( 'google', $out, $code, array( 'active' => $map ) );
	}
}
