<?php
/**
 * New-query cluster detector (SRS 04 8.4, GOO-093).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals\Detectors;

use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Support\Tokenizer;

defined( 'ABSPATH' ) || exit;

/**
 * W0 queries (impressions >= 30) whose best token overlap with any post title + H2/H3 is < 0.4, clustered greedily
 * (highest impressions first) by token Jaccard >= 0.5; clusters with impressions >= 100 become new-post candidates.
 */
final class New_Query_Cluster implements Detector {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'new_query_cluster';
	}

	/**
	 * Data needs.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return array( 'query_totals' );
	}

	/**
	 * Detects.
	 *
	 * @param Detector_Context $ctx Context.
	 * @return Signal[]|\WP_Error
	 */
	public function detect( Detector_Context $ctx ) {
		$t       = $ctx->thresholds->get( $this->id() );
		$queries = $ctx->windows->query_totals( 'W0', (int) $t['min_query_impressions'] );
		if ( array() === $queries ) {
			return $ctx->windows->has_search_data() ? array() : Detector_Context::skip( 'no_data' );
		}
		$allowed  = $ctx->allowed( $ctx->index->post_ids() );
		$clusters = array();
		foreach ( $queries as $q ) {
			$tok = Tokenizer::tokens( $q['query'], '' === $ctx->lang ? 'en' : $ctx->lang );
			if ( array() === $tok || $ctx->index->best_overlap( $tok, $allowed ) >= (float) $t['max_overlap'] ) {
				continue;
			}
			$placed = false;
			foreach ( $clusters as $i => $c ) {
				if ( Tokenizer::jaccard( $tok, $c['tokens'] ) >= (float) $t['jaccard'] ) {
					$clusters[ $i ]['impressions'] += $q['impressions'];
					$clusters[ $i ]['members'][]    = $q;
					$placed                         = true;
					break;
				}
			}
			if ( ! $placed ) {
				$clusters[] = array(
					'tokens'      => $tok,
					'impressions' => $q['impressions'],
					'members'     => array( $q ),
				);
			}
		}
		$out = array();
		foreach ( $clusters as $c ) {
			if ( $c['impressions'] < (float) $t['min_cluster_impressions'] ) {
				continue;
			}
			$refs = array();
			foreach ( $c['members'] as $m ) {
				$refs[] = Signal::ref( $m['source'], 'W0', 0, $m['query_hash'] );
			}
			$out[] = new Signal(
				$this->id(),
				0,
				$c['members'][0]['query'],
				array(
					'impressions'    => round( $c['impressions'], 4 ),
					'queries'        => count( $c['members'] ),
					'effort_inverse' => 0.3,
				),
				$refs
			);
		}
		return $out;
	}
}
