<?php
/**
 * Weekly snapshot writer with tier-1 compaction (SRS 03 DAT-020..027, SRS 04 GOO-083/085/086; A-10-6, A-10-7).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Analytics;

use BuddyBot\Advisor\Google\Query_Filter;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes one finalised week of one source and shape as a unit: new rows carry `extra.fetch_id`,
 * rows of the same source/week/shape with another fetch id are deleted after the write.
 * No AI, no network, no option writes.
 */
final class SnapshotWriter {

	public const OTHER_HASH_KEY = '_other';
	public const CLICK_EXTRA    = 10;

	/**
	 * Repository.
	 *
	 * @var SnapshotRepository
	 */
	private SnapshotRepository $repo;

	/**
	 * Privacy filter.
	 *
	 * @var Query_Filter
	 */
	private Query_Filter $filter;

	/**
	 * Constructor.
	 *
	 * @param SnapshotRepository $repo   Repository.
	 * @param Query_Filter|null  $filter Filter.
	 */
	public function __construct( SnapshotRepository $repo, ?Query_Filter $filter = null ) {
		$this->repo   = $repo;
		$this->filter = null === $filter ? new Query_Filter() : $filter;
	}

	/**
	 * Hash of the per-page `other` row.
	 *
	 * @return string
	 */
	public static function other_hash(): string {
		return Hasher::sha1( self::OTHER_HASH_KEY );
	}

	/**
	 * Lower-case, trimmed, collapsed whitespace, max 255 characters (GOO-085).
	 *
	 * @param string $q Query.
	 * @return string
	 */
	public static function normalise_query( string $q ): string {
		$q = function_exists( 'mb_strtolower' ) ? mb_strtolower( $q, 'UTF-8' ) : strtolower( $q );
		$q = trim( (string) preg_replace( '/\s+/u', ' ', $q ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $q, 0, 255, 'UTF-8' ) : substr( $q, 0, 255 );
	}

	/**
	 * Writes a GSC/CSV week. Rows: {page_id, post_id, row_kind page|query, query, clicks, impressions, position}.
	 * All rows of one call must be one shape (page rows, or query rows).
	 *
	 * @param string $source     gsc|csv.
	 * @param string $week_start Y-m-d (Monday).
	 * @param string $week_end   Y-m-d (Sunday).
	 * @param array  $rows       Mapped rows.
	 * @param string $fetch_id   Fetch id.
	 * @param string $shape      page|query (which rows a re-fetch replaces); '' = derived from the rows.
	 * @return array{written:int,dropped_pii:int,below_min:int,compacted:int,other_rows:int}
	 */
	public function write_week( string $source, string $week_start, string $week_end, array $rows, string $fetch_id, string $shape = '' ): array {
		$stats = array(
			'written'     => 0,
			'dropped_pii' => 0,
			'below_min'   => 0,
			'compacted'   => 0,
			'other_rows'  => 0,
		);
		$page  = array();
		$query = array();
		foreach ( $rows as $r ) {
			if ( 'page' === ( $r['row_kind'] ?? 'query' ) ) {
				$page[] = $r;
			} else {
				$query[] = $r;
			}
		}
		$out = array();
		// Page totals: never compacted; URL variants mapped to one page_map row are summed.
		foreach ( self::merge( $page, false ) as $agg ) {
			$out[] = $this->row( $source, $week_start, $week_end, $agg, 'page', '', '', $fetch_id );
		}
		// Query rows: privacy filter, normalisation, minimum impressions, compaction.
		$f                    = $this->filter->filter_rows( $query, 'store' );
		$stats['dropped_pii'] = array_sum( $f['dropped'] );
		$norm                 = array();
		foreach ( $f['rows'] as $r ) {
			$r['query'] = self::normalise_query( (string) $r['query'] );
			if ( '' === $r['query'] ) {
				continue;
			}
			$norm[] = $r;
		}
		$min   = Settings::min_impressions();
		$top_n = Settings::top_n();
		$byp   = array();
		foreach ( self::merge( $norm, true ) as $agg ) {
			$byp[ (int) $agg['page_id'] ][] = $agg;
		}
		foreach ( $byp as $pid => $list ) {
			usort(
				$list,
				static function ( $a, $b ) {
					return array( $b['impressions'], $b['clicks'], $a['query'] ) <=> array( $a['impressions'], $a['clicks'], $b['query'] );
				}
			);
			$keep  = array();
			$other = array();
			foreach ( $list as $agg ) {
				if ( $agg['impressions'] < $min ) {
					++$stats['below_min'];
					$other[] = $agg;
					continue;
				}
				if ( count( $keep ) < $top_n ) {
					$keep[] = $agg;
					continue;
				}
				if ( $agg['clicks'] > 0 && count( $keep ) < $top_n + self::CLICK_EXTRA ) {
					$keep[] = $agg;
					continue;
				}
				++$stats['compacted'];
				$other[] = $agg;
			}
			foreach ( $keep as $agg ) {
				$out[] = $this->row( $source, $week_start, $week_end, $agg, 'query', $agg['query'], Hasher::sha1( $agg['query'] ), $fetch_id );
			}
			if ( array() !== $other ) {
				$sum            = self::sum( $other );
				$sum['page_id'] = $pid;
				$sum['post_id'] = (int) $other[0]['post_id'];
				$out[]          = $this->row( $source, $week_start, $week_end, $sum, 'other', '', self::other_hash(), $fetch_id );
				++$stats['other_rows'];
			}
		}
		if ( array() !== $out ) {
			$stats['written'] = $this->repo->upsert_many( $out );
		}
		if ( '' === $shape && array() !== $rows ) {
			$shape = array() !== $page ? 'page' : 'query';
		}
		if ( '' !== $shape ) {
			$this->repo->delete_stale_week( $source, 'week', $week_start, $fetch_id, 'page' === $shape ? array( 'page' ) : array( 'query', 'other' ) );
		}
		return $stats;
	}

	/**
	 * Writes a GA4 week (GOO-083, A-10-7): page rows, clicks/impressions 0, metrics and flags in extra.
	 * Rows: {page_id, post_id, extra{screenPageViews, engagedSessions, userEngagementDuration, sessions}}.
	 *
	 * @param string $week_start Y-m-d.
	 * @param string $week_end   Y-m-d.
	 * @param array  $rows       Mapped rows.
	 * @param string $fetch_id   Fetch id.
	 * @param array  $meta       Row_Set meta (subject_to_thresholding, sampling, data_loss_other_row).
	 * @return array{written:int}
	 */
	public function write_ga4_week( string $week_start, string $week_end, array $rows, string $fetch_id, array $meta = array() ): array {
		$metrics = array( 'screenPageViews', 'engagedSessions', 'userEngagementDuration', 'sessions' );
		$by      = array();
		foreach ( $rows as $r ) {
			$pid = (int) ( $r['page_id'] ?? 0 );
			if ( ! isset( $by[ $pid ] ) ) {
				$by[ $pid ] = array(
					'page_id' => $pid,
					'post_id' => (int) ( $r['post_id'] ?? 0 ),
					'm'       => array_fill_keys( $metrics, 0 ),
				);
			}
			foreach ( $metrics as $m ) {
				$by[ $pid ]['m'][ $m ] += 0 + (float) ( $r['extra'][ $m ] ?? 0 );
			}
		}
		$out = array();
		foreach ( $by as $agg ) {
			$out[] = array(
				'source'       => 'ga4',
				'period_type'  => 'week',
				'period_start' => $week_start,
				'period_end'   => $week_end,
				'page_id'      => $agg['page_id'],
				'post_id'      => $agg['post_id'],
				'query_hash'   => '',
				'query'        => '',
				'row_kind'     => 'page',
				'clicks'       => 0,
				'impressions'  => 0,
				'ctr'          => 0,
				'position'     => 0,
				'extra'        => $agg['m'] + array(
					'thresholded'         => ! empty( $meta['subject_to_thresholding'] ),
					'sampled'             => ! empty( $meta['sampling'] ),
					'data_loss_other_row' => ! empty( $meta['data_loss_other_row'] ),
					'fetch_id'            => $fetch_id,
				),
				'fetched_gmt'  => Clock::now_gmt(),
			);
		}
		$written = array() === $out ? 0 : $this->repo->upsert_many( $out );
		$this->repo->delete_stale_week( 'ga4', 'week', $week_start, $fetch_id, array( 'page' ) );
		return array( 'written' => $written );
	}

	/**
	 * Merges rows per page (and query): sums, impression-weighted position.
	 *
	 * @param array $rows       Rows.
	 * @param bool  $with_query Key also by query.
	 * @return array[]
	 */
	public static function merge( array $rows, bool $with_query ): array {
		$by = array();
		foreach ( $rows as $r ) {
			$k = (int) ( $r['page_id'] ?? 0 ) . ( $with_query ? "\0" . (string) ( $r['query'] ?? '' ) : '' );
			if ( ! isset( $by[ $k ] ) ) {
				$by[ $k ] = array();
			}
			$by[ $k ][] = $r;
		}
		$out = array();
		foreach ( $by as $list ) {
			$s            = self::sum( $list );
			$s['page_id'] = (int) ( $list[0]['page_id'] ?? 0 );
			$s['post_id'] = (int) ( $list[0]['post_id'] ?? 0 );
			$s['query']   = (string) ( $list[0]['query'] ?? '' );
			$out[]        = $s;
		}
		return $out;
	}

	/**
	 * Sum of clicks/impressions; position impression-weighted (plain mean when no impressions).
	 *
	 * @param array $rows Rows.
	 * @return array{clicks:int,impressions:int,position:float}
	 */
	public static function sum( array $rows ): array {
		$c = 0;
		$i = 0;
		$w = 0.0;
		$p = 0.0;
		foreach ( $rows as $r ) {
			$ri = (int) ( $r['impressions'] ?? 0 );
			$c += (int) ( $r['clicks'] ?? 0 );
			$i += $ri;
			$w += (float) ( $r['position'] ?? 0 ) * $ri;
			$p += (float) ( $r['position'] ?? 0 );
		}
		$n = count( $rows );
		return array(
			'clicks'      => $c,
			'impressions' => $i,
			'position'    => $i > 0 ? round( $w / $i, 2 ) : ( $n > 0 ? round( $p / $n, 2 ) : 0.0 ),
		);
	}

	/**
	 * Snapshot row.
	 *
	 * @param string $source   Source.
	 * @param string $start    Start.
	 * @param string $end      End.
	 * @param array  $agg      Aggregate {page_id, post_id, clicks, impressions, position}.
	 * @param string $kind     Row kind.
	 * @param string $query    Query text.
	 * @param string $hash     Query hash.
	 * @param string $fetch_id Fetch id.
	 * @return array
	 */
	private function row( string $source, string $start, string $end, array $agg, string $kind, string $query, string $hash, string $fetch_id ): array {
		$imp = (int) $agg['impressions'];
		return array(
			'source'       => $source,
			'period_type'  => 'week',
			'period_start' => $start,
			'period_end'   => $end,
			'page_id'      => (int) $agg['page_id'],
			'post_id'      => (int) $agg['post_id'],
			'query_hash'   => $hash,
			'query'        => $query,
			'row_kind'     => $kind,
			'clicks'       => (int) $agg['clicks'],
			'impressions'  => $imp,
			'ctr'          => $imp > 0 ? (int) $agg['clicks'] / $imp : 0,
			'position'     => round( (float) $agg['position'], 2 ),
			'extra'        => array( 'fetch_id' => $fetch_id ),
			'fetched_gmt'  => Clock::now_gmt(),
		);
	}
}
