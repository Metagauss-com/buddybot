<?php
/**
 * Snapshot and page-map pruner (SRS 03 DAT-022..024, DAT-040, SRS 04 GOO-092, TST-057).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage;

use BuddyBot\Advisor\Analytics\SnapshotWriter;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Time-boxed, resumable: tier-2 merge, retention, row cap, page map. Touches only `snapshots` and
 * `page_map`, through repository methods, at most 1,000 rows per statement. The phase is kept in
 * `dpwap_ai_prune_cursor` so an interrupted pass resumes. WP-12 calls prune() from `dpwap_ai_daily`.
 */
final class Pruner {

	public const PHASES      = array( 'merge', 'retention', 'cap', 'page_map' );
	public const BATCH       = 1000;
	public const MERGE_AFTER = 56; // Days: week rows older than 8 weeks become month rows.
	public const MONTH_TOP   = 10;
	public const TIME_BUDGET = 20;

	/**
	 * Snapshots.
	 *
	 * @var SnapshotRepository
	 */
	private SnapshotRepository $snaps;

	/**
	 * Page map.
	 *
	 * @var PageMapRepository
	 */
	private PageMapRepository $map;

	/**
	 * Logger.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Unix clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Budget clock.
	 *
	 * @var callable
	 */
	private $clock_seconds;

	/**
	 * Constructor.
	 *
	 * @param SnapshotRepository $snaps         Snapshots.
	 * @param PageMapRepository  $map           Page map.
	 * @param Logger|null        $logger        Logger.
	 * @param callable|null      $now           Unix time.
	 * @param callable|null      $clock_seconds Float seconds (budget clock).
	 */
	public function __construct( SnapshotRepository $snaps, PageMapRepository $map, ?Logger $logger = null, ?callable $now = null, ?callable $clock_seconds = null ) {
		$this->snaps         = $snaps;
		$this->map           = $map;
		$this->logger        = $logger;
		$this->now           = null === $now ? array( Clock::class, 'now' ) : $now;
		$this->clock_seconds = null === $clock_seconds ? static function () {
			return microtime( true );
		} : $clock_seconds;
	}

	/**
	 * One pass.
	 *
	 * @param float $budget_seconds Time budget.
	 * @return array{merged_weeks:int,deleted_retention:int,deleted_cap:int,page_map_pruned:int,done:bool,cursor:string}
	 */
	public function prune( float $budget_seconds = self::TIME_BUDGET ): array {
		$start  = (float) call_user_func( $this->clock_seconds );
		$stats  = array(
			'merged_weeks'      => 0,
			'deleted_retention' => 0,
			'deleted_cap'       => 0,
			'page_map_pruned'   => 0,
			'done'              => false,
			'cursor'            => '',
		);
		$cursor = get_option( Options::PRUNE_CURSOR, array() );
		$phase  = is_array( $cursor ) && in_array( $cursor['phase'] ?? '', self::PHASES, true ) ? (string) $cursor['phase'] : 'merge';
		$from   = (int) array_search( $phase, self::PHASES, true );
		$today  = gmdate( 'Y-m-d', (int) call_user_func( $this->now ) );
		foreach ( array_slice( self::PHASES, $from ) as $p ) {
			$finished = $this->{'phase_' . $p}( $stats, $today, $start, $budget_seconds );
			if ( ! $finished ) {
				update_option( Options::PRUNE_CURSOR, array( 'phase' => $p ), false );
				$stats['cursor'] = $p;
				return $stats;
			}
		}
		delete_option( Options::PRUNE_CURSOR );
		$stats['done'] = true;
		return $stats;
	}

	/**
	 * Tier-2 merge (DAT-022).
	 *
	 * @param array  $stats  Stats.
	 * @param string $today  Y-m-d.
	 * @param float  $start  Start.
	 * @param float  $budget Budget.
	 * @return bool Finished.
	 */
	private function phase_merge( array &$stats, string $today, float $start, float $budget ): bool {
		$cutoff = gmdate( 'Y-m-d', (int) strtotime( $today . ' 00:00:00 UTC' ) - self::MERGE_AFTER * DAY_IN_SECONDS );
		while ( true ) {
			$g = $this->snaps->oldest_week_group( $cutoff );
			if ( null === $g ) {
				return true;
			}
			$stats['merged_weeks'] += $this->merge_group( (string) $g['source'], (int) $g['page_id'], (string) $g['period_start'], $cutoff );
			if ( $this->over( $start, $budget ) ) {
				return false;
			}
		}
	}

	/**
	 * Merges the old week rows of one source/page/month into month rows. The month rows are written
	 * (with `extra.merged_weeks`) before the week rows are deleted, so a crash leaves week rows that
	 * the next pass recognises and only deletes: never a gap, never a double count.
	 *
	 * @param string $source Source.
	 * @param int    $page   page_map id.
	 * @param string $any    A week start inside the month.
	 * @param string $cutoff Weeks must end before this date.
	 * @return int Week starts merged.
	 */
	public function merge_group( string $source, int $page, string $any, string $cutoff ): int {
		$m_start = substr( $any, 0, 7 ) . '-01';
		$m_end   = gmdate( 'Y-m-t', (int) strtotime( $m_start . ' 00:00:00 UTC' ) );
		$weeks   = array_filter(
			$this->snaps->group_rows( $source, $page, 'week', $m_start, $m_end ),
			static function ( $r ) use ( $cutoff ) {
				return (string) $r['period_end'] < $cutoff;
			}
		);
		if ( array() === $weeks ) {
			return 0;
		}
		$month  = $this->snaps->group_rows( $source, $page, 'month', $m_start, $m_start );
		$merged = array();
		foreach ( $month as $r ) {
			foreach ( (array) ( $r['extra']['merged_weeks'] ?? array() ) as $w ) {
				$merged[ (string) $w ] = true;
			}
		}
		$fresh = array();
		$post  = 0;
		foreach ( $weeks as $r ) {
			if ( ! isset( $merged[ (string) $r['period_start'] ] ) ) {
				$fresh[] = $r;
			}
		}
		$starts = array();
		foreach ( $fresh as $r ) {
			$starts[ (string) $r['period_start'] ] = true;
			$post                                  = (int) $r['post_id'] > 0 ? (int) $r['post_id'] : $post;
		}
		foreach ( $month as $r ) {
			$post = 0 === $post ? (int) $r['post_id'] : $post;
		}
		if ( array() !== $fresh ) {
			$all_merged = array_keys( $merged + $starts );
			sort( $all_merged );
			$input = array_merge( $month, $fresh );
			$pages = array();
			$qs    = array();
			$other = array();
			$text  = array();
			foreach ( $input as $r ) {
				if ( 'page' === $r['row_kind'] ) {
					$pages[] = $r;
				} elseif ( 'other' === $r['row_kind'] || SnapshotWriter::other_hash() === $r['query_hash'] ) {
					$other[] = $r;
				} else {
					$qs[ (string) $r['query_hash'] ][] = $r;
					$text[ (string) $r['query_hash'] ] = (string) $r['query'];
				}
			}
			$aggs = array();
			foreach ( $qs as $h => $list ) {
				$aggs[ $h ] = SnapshotWriter::sum( $list ) + array( 'hash' => $h );
			}
			uasort(
				$aggs,
				static function ( $a, $b ) {
					return array( $b['impressions'], $b['clicks'], $a['hash'] ) <=> array( $a['impressions'], $a['clicks'], $b['hash'] );
				}
			);
			$keep = array_slice( $aggs, 0, self::MONTH_TOP, true );
			foreach ( array_slice( $aggs, self::MONTH_TOP, null, true ) as $a ) {
				$other[] = $a;
			}
			$extra = array( 'merged_weeks' => $all_merged );
			$out   = array();
			if ( array() !== $pages ) {
				$out[] = $this->month_row( $source, $page, $post, $m_start, $m_end, 'page', '', '', SnapshotWriter::sum( $pages ), $extra );
			}
			foreach ( $keep as $h => $a ) {
				$out[] = $this->month_row( $source, $page, $post, $m_start, $m_end, 'query', $text[ $h ], (string) $h, $a, $extra );
			}
			if ( array() !== $other ) {
				$out[] = $this->month_row( $source, $page, $post, $m_start, $m_end, 'other', '', SnapshotWriter::other_hash(), SnapshotWriter::sum( $other ), $extra );
			}
			if ( array() === $out ) {
				$out[] = $this->month_row( $source, $page, $post, $m_start, $m_end, 'other', '', SnapshotWriter::other_hash(), SnapshotWriter::sum( array() ), $extra );
			}
			$this->snaps->upsert_many( $out );
			// Month query rows that fell out of the top 10 are now inside `other`.
			$kept = array_flip( array_column( $out, 'query_hash' ) );
			$drop = array();
			foreach ( $month as $r ) {
				if ( ! isset( $kept[ (string) $r['query_hash'] ] ) ) {
					$drop[] = (int) $r['id'];
				}
			}
			$this->snaps->delete_by_ids( $drop );
		}
		$this->snaps->delete_by_ids( array_map( 'intval', array_column( $weeks, 'id' ) ) );
		return count( $starts );
	}

	/**
	 * Retention (DAT-023, GOO-092).
	 *
	 * @param array  $stats  Stats.
	 * @param string $today  Y-m-d.
	 * @param float  $start  Start.
	 * @param float  $budget Budget.
	 * @return bool
	 */
	private function phase_retention( array &$stats, string $today, float $start, float $budget ): bool {
		$cutoff = gmdate( 'Y-m-d', (int) strtotime( $today . ' 00:00:00 UTC' ) - Settings::retention_days() * DAY_IN_SECONDS );
		while ( true ) {
			$ids = $this->snaps->prune_ids_older_than( $cutoff, self::BATCH );
			if ( array() === $ids ) {
				return true;
			}
			$stats['deleted_retention'] += $this->snaps->delete_by_ids( $ids );
			if ( $this->over( $start, $budget ) ) {
				return false;
			}
		}
	}

	/**
	 * Hard row cap (DAT-024): zero-click query rows first, then month rows; warning once per day.
	 *
	 * @param array  $stats  Stats.
	 * @param string $today  Y-m-d.
	 * @param float  $start  Start.
	 * @param float  $budget Budget.
	 * @return bool
	 */
	private function phase_cap( array &$stats, string $today, float $start, float $budget ): bool {
		unset( $today );
		$excess = $this->snaps->count_rows() - Settings::max_rows();
		if ( $excess <= 0 ) {
			return true;
		}
		if ( false === get_transient( Options::TRANSIENT_SNAPSHOT_WARNED ) ) {
			set_transient( Options::TRANSIENT_SNAPSHOT_WARNED, 1, DAY_IN_SECONDS );
			if ( null !== $this->logger ) {
				$this->logger->warning(
					'Snapshot rows over the cap; oldest rows are being removed.',
					array(
						'channel' => 'storage',
						'excess'  => $excess,
					)
				);
			}
		}
		while ( $excess > 0 ) {
			$take = min( self::BATCH, $excess );
			$ids  = $this->snaps->oldest_zero_click_query_ids( $take );
			if ( array() === $ids ) {
				$ids = $this->snaps->oldest_month_ids( $take );
			}
			if ( array() === $ids ) {
				return true;
			}
			$n                     = $this->snaps->delete_by_ids( $ids );
			$stats['deleted_cap'] += $n;
			$excess               -= max( 1, $n );
			if ( $excess > 0 && $this->over( $start, $budget ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Page map: gone rows after GONE_DAYS and rows not seen for the retention period (DAT-041).
	 *
	 * @param array  $stats  Stats.
	 * @param string $today  Y-m-d.
	 * @param float  $start  Start.
	 * @param float  $budget Budget.
	 * @return bool
	 */
	private function phase_page_map( array &$stats, string $today, float $start, float $budget ): bool {
		$before = gmdate( 'Y-m-d H:i:s', (int) strtotime( $today . ' 00:00:00 UTC' ) - Settings::retention_days() * DAY_IN_SECONDS );
		while ( true ) {
			$ids = $this->map->prune_ids( $before, self::BATCH );
			if ( array() === $ids ) {
				return true;
			}
			$stats['page_map_pruned'] += $this->map->delete_by_ids( $ids );
			if ( $this->over( $start, $budget ) ) {
				return false;
			}
		}
	}

	/**
	 * Month row.
	 *
	 * @param string $source Source.
	 * @param int    $page   page_map id.
	 * @param int    $post   Post id.
	 * @param string $from   Month start.
	 * @param string $to     Month end.
	 * @param string $kind   Row kind.
	 * @param string $query  Query.
	 * @param string $hash   Hash.
	 * @param array  $sum    {clicks, impressions, position}.
	 * @param array  $extra  Extra.
	 * @return array
	 */
	private function month_row( string $source, int $page, int $post, string $from, string $to, string $kind, string $query, string $hash, array $sum, array $extra ): array {
		$imp = (int) $sum['impressions'];
		return array(
			'source'       => $source,
			'period_type'  => 'month',
			'period_start' => $from,
			'period_end'   => $to,
			'page_id'      => $page,
			'post_id'      => $post,
			'query_hash'   => $hash,
			'query'        => $query,
			'row_kind'     => $kind,
			'clicks'       => (int) $sum['clicks'],
			'impressions'  => $imp,
			'ctr'          => $imp > 0 ? (int) $sum['clicks'] / $imp : 0,
			'position'     => round( (float) $sum['position'], 2 ),
			'extra'        => $extra,
			'fetched_gmt'  => Clock::now_gmt(),
		);
	}

	/**
	 * Whether the budget is spent.
	 *
	 * @param float $start  Start.
	 * @param float $budget Budget.
	 * @return bool
	 */
	private function over( float $start, float $budget ): bool {
		return (float) call_user_func( $this->clock_seconds ) - $start >= $budget;
	}
}
