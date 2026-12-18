<?php
/**
 * Striking distance detector (SRS 04 8.4, GOO-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals\Detectors;

use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Signals\Signal;

defined( 'ABSPATH' ) || exit;

/**
 * Pair in W90 at position 5.0..20.0 with impressions >= 100, and the query not ranked top-3 by another post.
 */
final class Striking_Distance implements Detector {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'striking_distance';
	}

	/**
	 * Data needs.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return array( 'pairs' );
	}

	/**
	 * Detects.
	 *
	 * @param Detector_Context $ctx Context.
	 * @return Signal[]|\WP_Error
	 */
	public function detect( Detector_Context $ctx ) {
		$t     = $ctx->thresholds->get( $this->id() );
		$pairs = $ctx->windows->pairs( 'W90' );
		if ( array() === $pairs ) {
			return Detector_Context::skip( $ctx->windows->has_search_data() ? 'no_pairs' : 'no_data' );
		}
		$top = array();
		foreach ( $pairs as $p ) {
			if ( $p['position'] > 0 && $p['position'] <= (float) $t['top_rank'] ) {
				$top[ $p['query_hash'] ][ $p['post_id'] ] = true;
			}
		}
		$allowed = array_flip( $ctx->allowed( array_column( $pairs, 'post_id' ) ) );
		$out     = array();
		foreach ( $pairs as $p ) {
			if ( ! isset( $allowed[ $p['post_id'] ] ) || $p['impressions'] < (float) $t['min_impressions'] ) {
				continue;
			}
			if ( $p['position'] < (float) $t['position_min'] || $p['position'] > (float) $t['position_max'] ) {
				continue;
			}
			$others = array_diff_key( $top[ $p['query_hash'] ] ?? array(), array( $p['post_id'] => true ) );
			if ( array() !== $others ) {
				continue;
			}
			$out[] = new Signal(
				$this->id(),
				$p['post_id'],
				$p['query'],
				array(
					'impressions'    => $p['impressions'],
					'clicks'         => $p['clicks'],
					'ctr'            => $p['ctr'],
					'position'       => $p['position'],
					'position_gap'   => max( 0.0, (float) $t['position_max'] - $p['position'] ),
					'effort_inverse' => 0.6,
				),
				array( Signal::ref( $p['source'], 'W90', $p['post_id'], $p['query_hash'] ) )
			);
		}
		return $out;
	}
}
