<?php
/**
 * Stored plan reader (SRS 06 PIP-074, PIP-077; the WP-14 entry point).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Repository\RunRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads runs.stats_json.plan.items: actionable items by priority, then ignored items.
 */
final class Plan_Items {

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Constructor.
	 *
	 * @param RunRepository|null $runs Runs.
	 */
	public function __construct( ?RunRepository $runs = null ) {
		$this->runs = null === $runs ? new RunRepository() : $runs;
	}

	/**
	 * Items of a run ordered by priority (ignore items last, PIP-077).
	 *
	 * @param int $run_id Run.
	 * @return array[]
	 */
	public function for_run( int $run_id ): array {
		$run   = $this->runs->find( $run_id );
		$items = is_array( $run['stats_json']['plan']['items'] ?? null ) ? $run['stats_json']['plan']['items'] : array();
		usort(
			$items,
			static function ( $a, $b ) {
				$x = ( 'ignore' === ( $a['action'] ?? '' ) ? 1 : 0 ) <=> ( 'ignore' === ( $b['action'] ?? '' ) ? 1 : 0 );
				return 0 !== $x ? $x : (int) ( $a['priority'] ?? 0 ) <=> (int) ( $b['priority'] ?? 0 );
			}
		);
		return $items;
	}

	/**
	 * One item.
	 *
	 * @param int    $run_id       Run.
	 * @param string $candidate_id Candidate id.
	 * @return array|null
	 */
	public function item( int $run_id, string $candidate_id ): ?array {
		foreach ( $this->for_run( $run_id ) as $it ) {
			if ( (string) ( $it['candidate_id'] ?? '' ) === $candidate_id ) {
				return $it;
			}
		}
		return null;
	}
}
