<?php
/**
 * CTR gap detector (SRS 04 8.4, GOO-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals\Detectors;

use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Signals\Signal;

defined( 'ABSPATH' ) || exit;

/**
 * Pair (or page when no pairs) in W90 with ctr < ratio x expected ctr and impressions >= 200. Expected ctr = site median of
 * the rounded position bucket when that bucket has >= 30 rows, else the fixed curve (A-10-11).
 */
final class Ctr_Gap implements Detector {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'ctr_gap';
	}

	/**
	 * Data needs.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return array( 'pairs', 'page_totals' );
	}

	/**
	 * Detects.
	 *
	 * @param Detector_Context $ctx Context.
	 * @return Signal[]|\WP_Error
	 */
	public function detect( Detector_Context $ctx ) {
		$t     = $ctx->thresholds->get( $this->id() );
		$rows  = $ctx->windows->pairs( 'W90' );
		$level = 'pair';
		if ( array() === $rows ) {
			$rows  = array_values( $ctx->windows->page_totals( 'W90' ) );
			$level = 'page';
		}
		if ( array() === $rows ) {
			return Detector_Context::skip( 'no_data' );
		}
		$buckets = array();
		foreach ( $rows as $r ) {
			if ( $r['impressions'] > 0 && $r['position'] > 0 ) {
				$buckets[ (int) round( $r['position'] ) ][] = $r['ctr'];
			}
		}
		$expected = array();
		foreach ( $buckets as $b => $ctrs ) {
			$expected[ $b ] = count( $ctrs ) >= (int) $t['min_bucket_rows'] ? self::median( $ctrs ) : $ctx->thresholds->expected_ctr( $b );
		}
		$allowed = array_flip( $ctx->allowed( array_column( $rows, 'post_id' ) ) );
		$out     = array();
		foreach ( $rows as $r ) {
			if ( ! isset( $allowed[ $r['post_id'] ] ) || $r['impressions'] < (float) $t['min_impressions'] || $r['position'] <= 0 ) {
				continue;
			}
			$b   = (int) round( $r['position'] );
			$exp = $expected[ $b ] ?? $ctx->thresholds->expected_ctr( $b );
			if ( $exp <= 0 || $r['ctr'] >= (float) $t['ratio'] * $exp ) {
				continue;
			}
			$out[] = new Signal(
				$this->id(),
				$r['post_id'],
				'pair' === $level ? $r['query'] : '',
				array(
					'impressions'    => $r['impressions'],
					'clicks'         => $r['clicks'],
					'ctr'            => $r['ctr'],
					'position'       => $r['position'],
					'expected_ctr'   => round( $exp, 6 ),
					'gap'            => round( ( $exp - $r['ctr'] ) / $exp, 6 ),
					'effort_inverse' => 1.0,
				),
				array( Signal::ref( $r['source'], 'W90', $r['post_id'], 'pair' === $level ? $r['query_hash'] : '' ) )
			);
		}
		return $out;
	}

	/**
	 * Median.
	 *
	 * @param float[] $v Values.
	 * @return float
	 */
	private static function median( array $v ): float {
		sort( $v );
		$n = count( $v );
		$m = intdiv( $n, 2 );
		return 0 === $n % 2 ? ( $v[ $m - 1 ] + $v[ $m ] ) / 2 : (float) $v[ $m ];
	}
}
