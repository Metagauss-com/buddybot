<?php
/**
 * Cannibalisation detector (SRS 04 8.4, GOO-093; premium, WP-20b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Detectors;

use BuddyBot\Advisor\Signals\Signal;

defined( 'ABSPATH' ) || exit;

/**
 * A query with at least 50 impressions in W90 where two or more distinct posts each hold at least 20%
 * of the query's impressions and at least 10 impressions. The signal belongs to the post with the most
 * impressions; the others are listed in `members`. Needs query-by-page pairs (skipped:no_pairs).
 */
final class Cannibalisation implements Detector {

	public const DEFAULTS = array(
		'min_impressions'      => 50,
		'min_share'            => 0.2,
		'min_post_impressions' => 10,
	);

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'cannibalisation';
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
		$pairs = $ctx->windows->pairs( 'W90' );
		if ( array() === $pairs ) {
			return Detector_Context::skip( $ctx->windows->has_search_data() ? 'no_pairs' : 'no_data' );
		}
		$t       = $ctx->thresholds->get( $this->id() ) + self::DEFAULTS;
		$allowed = array_flip( $ctx->allowed( array_column( $pairs, 'post_id' ) ) );
		$by      = array();
		$total   = array();
		foreach ( $pairs as $p ) {
			if ( ! isset( $allowed[ $p['post_id'] ] ) ) {
				continue;
			}
			$h                                        = $p['query_hash'];
			$total[ $h ]                              = ( $total[ $h ] ?? 0.0 ) + (float) $p['impressions'];
			$by[ $h ][ $p['post_id'] ]['impressions'] = ( $by[ $h ][ $p['post_id'] ]['impressions'] ?? 0.0 ) + (float) $p['impressions'];
			$by[ $h ][ $p['post_id'] ]['clicks']      = ( $by[ $h ][ $p['post_id'] ]['clicks'] ?? 0.0 ) + (float) $p['clicks'];
			$by[ $h ][ $p['post_id'] ]['query']       = $p['query'];
			$by[ $h ][ $p['post_id'] ]['source']      = $p['source'];
		}
		ksort( $by );
		$out = array();
		foreach ( $by as $hash => $posts ) {
			if ( $total[ $hash ] < (float) $t['min_impressions'] ) {
				continue;
			}
			$holders = array();
			foreach ( $posts as $post_id => $row ) {
				if ( $row['impressions'] >= (float) $t['min_post_impressions'] && $row['impressions'] / $total[ $hash ] >= (float) $t['min_share'] ) {
					$holders[ $post_id ] = $row;
				}
			}
			if ( count( $holders ) < 2 ) {
				continue;
			}
			uasort(
				$holders,
				static function ( array $a, array $b ): int {
					return $b['impressions'] <=> $a['impressions'];
				}
			);
			$ids   = array_keys( $holders );
			$lead  = (int) $ids[0];
			$row   = $holders[ $lead ];
			$out[] = new Signal(
				$this->id(),
				$lead,
				(string) $row['query'],
				array(
					'impressions'    => (float) $total[ $hash ],
					'clicks'         => (float) $row['clicks'],
					'members'        => array_map( 'intval', array_slice( $ids, 1 ) ),
					'posts'          => count( $ids ),
					'gap'            => 1.0 - $row['impressions'] / $total[ $hash ],
					'effort_inverse' => 0.3,
				),
				array_map(
					static function ( $id ) use ( $holders, $hash ) {
						return Signal::ref( $holders[ $id ]['source'], 'W90', (int) $id, (string) $hash );
					},
					$ids
				)
			);
		}
		return $out;
	}
}
