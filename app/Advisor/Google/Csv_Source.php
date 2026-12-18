<?php
/**
 * Rung B: imported Search Console CSV rows (SRS 04 GOO-070..075).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Contracts\GoogleSource;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serves stored `csv` snapshots; aggregate only, no query-page pairs.
 */
final class Csv_Source implements GoogleSource {

	public const ID = 'csv';

	/**
	 * Repository.
	 *
	 * @var SnapshotRepository|null
	 */
	private ?SnapshotRepository $repo;

	/**
	 * Constructor.
	 *
	 * @param SnapshotRepository|null $repo Repository.
	 */
	public function __construct( ?SnapshotRepository $repo = null ) {
		$this->repo = $repo;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * A CSV import exists.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		try {
			return $this->repo()->has_source( 'csv' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Status.
	 *
	 * @return Source_Status
	 */
	public function status(): Source_Status {
		$ok = $this->is_available();
		return new Source_Status(
			self::ID,
			$ok ? 'connected' : 'not_configured',
			array( 'gsc' => $ok ),
			array(
				'query_page_pairs' => false,
				'granularity'      => 'aggregate',
			)
		);
	}

	/**
	 * Stored rows for the window.
	 *
	 * @param Window $w          Window.
	 * @param array  $dimensions page|query.
	 * @param int    $row_limit  Limit.
	 * @return Row_Set|\WP_Error
	 */
	public function fetch_search_analytics( Window $w, array $dimensions, int $row_limit ) {
		try {
			$set  = new Row_Set( self::ID, 'gsc' );
			$dims = array_values( array_intersect( $dimensions, array( 'page', 'query' ) ) );
			if ( count( $dims ) > 1 ) {
				$set->meta['skipped'] = 'no_pair_data';
				return $set;
			}
			$kind = in_array( 'page', $dims, true ) ? 'page' : 'query';
			$rows = $this->repo()->rows_for_source( 'csv', $w->start, $w->end, $kind, max( 1, $row_limit ) + 1 );
			foreach ( array_slice( $rows, 0, max( 1, $row_limit ) ) as $r ) {
				$extra = is_array( $r['extra'] ?? null ) ? $r['extra'] : array();
				if ( 'gsc' !== ( $extra['origin'] ?? 'gsc' ) ) {
					continue;
				}
				$set->add(
					$w,
					array(
						'page_url'    => (string) ( $extra['page_url'] ?? '' ),
						'post_id'     => (int) $r['post_id'],
						'query'       => (string) $r['query'],
						'clicks'      => (int) $r['clicks'],
						'impressions' => (int) $r['impressions'],
						'ctr'         => (float) $r['ctr'],
						'position'    => (float) $r['position'],
						'extra'       => array( 'range' => $extra['range'] ?? array() ),
					)
				);
			}
			$set->truncated = count( $rows ) > $row_limit;
			if ( 0 === count( $set ) ) {
				return Errors::make( 'no_data', self::ID, 0, 0, 'no_rows' );
			}
			return $set;
		} catch ( \Throwable $e ) {
			return Errors::internal( self::ID );
		}
	}

	/**
	 * GA4 CSV import is deferred (GOO-073 SHOULD), so not supported.
	 *
	 * @param Window    $w Window.
	 * @param Ga4_Query $q Query.
	 * @return \WP_Error
	 */
	public function fetch_ga4_report( Window $w, Ga4_Query $q ) {
		unset( $w, $q );
		return Errors::not_supported( self::ID );
	}

	/**
	 * No properties.
	 *
	 * @return array
	 */
	public function list_properties() {
		return array();
	}

	/**
	 * Removes the source from the active map only (snapshots stay).
	 *
	 * @return void
	 */
	public function disconnect(): void {
		Source_Manager::forget( self::ID );
	}

	/**
	 * Repository.
	 *
	 * @return SnapshotRepository
	 */
	private function repo(): SnapshotRepository {
		if ( null === $this->repo ) {
			$this->repo = new SnapshotRepository();
		}
		return $this->repo;
	}
}
