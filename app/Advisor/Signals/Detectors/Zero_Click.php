<?php
/**
 * Zero-click detector (SRS 04 8.4, GOO-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals\Detectors;

use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Signals\Signal;

defined( 'ABSPATH' ) || exit;

/**
 * Query (pair when pairs exist) with impressions >= 200, clicks = 0 and position <= 10 in W90; lower priority.
 */
final class Zero_Click implements Detector {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'zero_click';
	}

	/**
	 * Data needs.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return array( 'pairs', 'query_totals' );
	}

	/**
	 * Detects.
	 *
	 * @param Detector_Context $ctx Context.
	 * @return Signal[]|\WP_Error
	 */
	public function detect( Detector_Context $ctx ) {
		if ( ! $ctx->windows->has_search_data() ) {
			return Detector_Context::skip( 'no_data' );
		}
		$t    = $ctx->thresholds->get( $this->id() );
		$rows = $ctx->windows->pairs( 'W90', (int) $t['min_impressions'] );
		$lvl  = 'pair';
		if ( array() === $rows && array() === $ctx->windows->pairs( 'W90' ) ) {
			$rows = $ctx->windows->query_totals( 'W90', (int) $t['min_impressions'] );
			$lvl  = 'query';
		}
		$allowed = 'pair' === $lvl ? array_flip( $ctx->allowed( array_column( $rows, 'post_id' ) ) ) : null;
		$out     = array();
		foreach ( $rows as $r ) {
			if ( null !== $allowed && ! isset( $allowed[ $r['post_id'] ] ) ) {
				continue;
			}
			if ( $r['clicks'] > 0 || $r['position'] <= 0 || $r['position'] > (float) $t['max_position'] ) {
				continue;
			}
			$out[] = new Signal(
				$this->id(),
				$r['post_id'],
				$r['query'],
				array(
					'impressions'    => $r['impressions'],
					'clicks'         => 0,
					'position'       => $r['position'],
					'effort_inverse' => 1.0,
				),
				array( Signal::ref( $r['source'], 'W90', $r['post_id'], $r['query_hash'] ) )
			);
		}
		return $out;
	}
}
