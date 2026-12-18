<?php
/**
 * Stage 0 post enumeration and bookkeeping (SRS 06 PIP-030, PIP-031; DAT-036).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pages of 200 published posts of the supported types in id order; each is checked with
 * Eligibility, builder-detected, and gets a `dirty`/`new` digest row when it has none (eligible)
 * or an `excluded` row (ineligible). The Google fetch stays in WP-12's Collect_Handler.
 */
final class Collector {

	public const PAGE = 200;

	/**
	 * Digests.
	 *
	 * @var DigestRepository
	 */
	private DigestRepository $digests;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Constructor.
	 *
	 * @param DigestRepository $digests Digests.
	 * @param RunRepository    $runs    Runs.
	 */
	public function __construct( DigestRepository $digests, RunRepository $runs ) {
		$this->digests = $digests;
		$this->runs    = $runs;
	}

	/**
	 * One page of candidates.
	 *
	 * @param array $run      Run row.
	 * @param int   $after_id Last id of the previous page.
	 * @param int   $limit    Page size (max 200).
	 * @return array{ids:int[],eligible:int[],next:int} next = 0 when this was the last page.
	 */
	public function enumerate( array $run, int $after_id, int $limit ): array {
		$limit = max( 1, min( self::PAGE, $limit ) );
		if ( 'post' === ( $run['mode'] ?? '' ) ) {
			$id  = (int) ( $run['scope_json']['post_id'] ?? 0 );
			$ids = 0 === $after_id && $id > 0 ? array( $id ) : array();
			return array(
				'ids'      => $ids,
				'eligible' => array_values( array_filter( $ids, array( Eligibility::class, 'allowed' ) ) ),
				'next'     => 0,
			);
		}
		$ids = $this->digests->post_ids_after( Eligibility::post_types(), $after_id, $limit );
		return array(
			'ids'      => $ids,
			'eligible' => array_values( array_filter( $ids, array( Eligibility::class, 'allowed' ) ) ),
			'next'     => count( $ids ) >= $limit ? (int) end( $ids ) : 0,
		);
	}

	/**
	 * Builder detection and digest row bookkeeping for one post.
	 *
	 * @param int   $post_id Post id.
	 * @param array $run     Run row.
	 * @return string eligible|excluded|missing
	 */
	public function record( int $post_id, array $run ): string {
		unset( $run );
		$p = get_post( $post_id );
		if ( ! $p instanceof \WP_Post ) {
			return 'missing';
		}
		if ( ! Eligibility::allowed( $post_id ) ) {
			$this->digests->set_excluded( $post_id );
			return 'excluded';
		}
		Builder_Detector::detect( $p );
		if ( null === $this->digests->find( $post_id ) ) {
			$this->digests->mark_dirty( $post_id, 'new' );
		}
		return 'eligible';
	}

	/**
	 * Adds page counts to runs.stats_json (PIP-031 keys this stage owns).
	 *
	 * @param array $run    Run row.
	 * @param array $counts eligible, excluded.
	 * @return array Stats after the merge.
	 */
	public function stats( array $run, array $counts = array() ): array {
		$fresh = $this->runs->find( (int) ( $run['id'] ?? 0 ) );
		$cur   = is_array( $fresh['stats_json'] ?? null ) ? $fresh['stats_json'] : array();
		$new   = array(
			'eligible' => (int) ( $cur['eligible'] ?? 0 ) + (int) ( $counts['eligible'] ?? 0 ),
			'excluded' => (int) ( $cur['excluded'] ?? 0 ) + (int) ( $counts['excluded'] ?? 0 ),
		);
		if ( null !== $fresh ) {
			$this->runs->merge_stats( (int) $fresh['id'], $new );
		}
		return array_merge( $cur, $new );
	}
}
