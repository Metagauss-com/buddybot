<?php
/**
 * Orphan / thin detector (SRS 04 8.4, GOO-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals\Detectors;

use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Signals\Signal;

defined( 'ABSPATH' ) || exit;

/**
 * Inbound internal links = 0 or words < 300; impressions > 0 required when any GSC/CSV data exists, else WordPress-only
 * with `metrics.impressions = null` (A-10-13).
 */
final class Orphan_Thin implements Detector {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'orphan_thin';
	}

	/**
	 * Data needs.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return array( 'wp_signals', 'page_totals' );
	}

	/**
	 * Detects.
	 *
	 * @param Detector_Context $ctx Context.
	 * @return Signal[]|\WP_Error
	 */
	public function detect( Detector_Context $ctx ) {
		$t   = $ctx->thresholds->get( $this->id() );
		$has = $ctx->windows->has_search_data();
		$tot = $has ? $ctx->windows->page_totals( 'W90' ) : array();
		if ( null !== $ctx->scope() ) {
			$ids = $ctx->scope();
		} elseif ( $has ) {
			$ids = array_keys( $tot );
		} else {
			$ids = array_slice( $ctx->index->post_ids(), 0, 500 );
		}
		$ids = $ctx->allowed( $ids );
		if ( array() === $ids ) {
			return array();
		}
		$sig = $ctx->internal->collect( $ids );
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $sig[ $id ] ) ) {
				continue;
			}
			$impr = $has ? (float) ( $tot[ $id ]['impressions'] ?? 0 ) : null;
			if ( $has && $impr <= 0 ) {
				continue;
			}
			$orphan = 0 === (int) $sig[ $id ]['inbound_links'] && empty( $sig['_partial'] );
			$thin   = (int) $sig[ $id ]['words'] < (int) $t['min_words'];
			if ( ! $orphan && ! $thin ) {
				continue;
			}
			$out[] = new Signal(
				$this->id(),
				$id,
				'',
				array(
					'impressions'    => $impr,
					'inbound_links'  => (int) $sig[ $id ]['inbound_links'],
					'words'          => (int) $sig[ $id ]['words'],
					'orphan'         => $orphan,
					'thin'           => $thin,
					'effort_inverse' => $thin ? 0.3 : 0.8,
				),
				array( Signal::ref( $has ? (string) ( $tot[ $id ]['source'] ?? 'wp' ) : 'wp', 'W90', $id ) )
			);
		}
		return $out;
	}
}
