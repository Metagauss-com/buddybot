<?php
/**
 * Outcome measurement after apply (SRS 07 SUG-170, 08 JOB-011 step 9). No AI call, no causal claim.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Outcomes;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compares the 28 days before and after an apply from weekly snapshot rows (D-046) and stores the
 * numbers and a verdict in `outcome_json`. The verdict compares the page's click change with the
 * site trend over the same windows; it never says the change caused the difference.
 */
final class OutcomeMeasurer {

	public const WINDOW_DAYS  = 28;
	public const LAG_DAYS     = 3;
	public const NEW_POST_MAX = 90;
	public const BATCH        = 50;
	public const BUDGET       = 5.0;
	public const MAX_QUERIES  = 10;
	public const CONFOUNDERS  = array( 'seasonality_unknown', 'algorithm_update_unknown' );

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $repo;

	/**
	 * Snapshots.
	 *
	 * @var SnapshotRepository
	 */
	private SnapshotRepository $snapshots;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Float seconds clock.
	 *
	 * @var callable
	 */
	private $seconds;

	/**
	 * Window cache (from|to => page totals by post id).
	 *
	 * @var array
	 */
	private array $windows = array();

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository $repo      Suggestions.
	 * @param SnapshotRepository   $snapshots Snapshots.
	 * @param Logger               $logger    Logger.
	 * @param callable|null        $seconds   Float clock seam.
	 */
	public function __construct( SuggestionRepository $repo, SnapshotRepository $snapshots, Logger $logger, ?callable $seconds = null ) {
		$this->repo      = $repo;
		$this->snapshots = $snapshots;
		$this->logger    = $logger;
		$this->seconds   = null === $seconds ? static function () {
			return microtime( true );
		} : $seconds;
	}

	/**
	 * Filter bbai_daily_tasks: adds `measure_outcomes` (service resolved lazily).
	 *
	 * @param mixed $tasks Tasks.
	 * @return mixed
	 */
	public static function add_task( $tasks ) {
		if ( ! is_array( $tasks ) || ! Migrator::is_installed() ) {
			return $tasks;
		}
		$tasks['measure_outcomes'] = array( self::class, 'run_task' );
		return $tasks;
	}

	/**
	 * Task callable.
	 *
	 * @return array|string
	 */
	public static function run_task() {
		$c = Bootstrap::container();
		return null === $c ? 'skipped' : $c->get( 'outcomes.measurer' )->run();
	}

	/**
	 * Measures due rows in batches of 50 until the time budget ends; the rest waits for the next
	 * tick (rows stay due until `outcome_json` is written).
	 *
	 * @param float|null $budget Seconds.
	 * @return array{measured:int, waiting:int, done:bool}
	 */
	public function run( ?float $budget = null ): array {
		$budget   = null === $budget ? self::BUDGET : max( 0.0, $budget );
		$t0       = $this->seconds();
		$after    = 0;
		$measured = 0;
		$waiting  = 0;
		$now      = Clock::now();
		$due      = gmdate( 'Y-m-d H:i:s', $now );
		$task_due = gmdate( 'Y-m-d H:i:s', $now - ( self::WINDOW_DAYS + self::LAG_DAYS ) * DAY_IN_SECONDS );
		while ( true ) {
			if ( $this->seconds() - $t0 >= $budget ) {
				return array(
					'measured' => $measured,
					'waiting'  => $waiting,
					'done'     => false,
				);
			}
			$rows = $this->repo->outcome_due( $due, $task_due, $after, self::BATCH );
			if ( array() === $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$after   = (int) $row['id'];
				$outcome = $this->measure( $row, $now );
				if ( null === $outcome ) {
					++$waiting;
					continue;
				}
				$this->repo->set_outcome( (int) $row['id'], $outcome );
				++$measured;
			}
		}
		if ( $measured > 0 ) {
			$this->logger->info(
				'Results measured for applied suggestions.',
				array(
					'channel' => 'runner',
					'count'   => $measured,
				)
			);
		}
		return array(
			'measured' => $measured,
			'waiting'  => $waiting,
			'done'     => true,
		);
	}

	/**
	 * Outcome record for one row, or null when a new post still waits for its first indexed week.
	 *
	 * @param array $row Suggestion row.
	 * @param int   $now Unix time.
	 * @return array|null
	 */
	public function measure( array $row, int $now ): ?array {
		$anchor_gmt = (string) ( $row['applied_gmt'] ?? '' );
		if ( '' === $anchor_gmt ) {
			$anchor_gmt = (string) ( $row['decided_gmt'] ?? '' ); // Manual task: the "Done" time (SUG-173).
		}
		$anchor = '' === $anchor_gmt ? false : strtotime( $anchor_gmt . ' UTC' );
		$new    = 'new_post' === (string) $row['type'];
		$pid    = $new ? (int) ( $row['created_post_id'] ?? 0 ) : (int) $row['post_id'];
		$kind   = self::change_kind( $row );
		if ( false === $anchor || $pid <= 0 ) {
			return $this->record( $kind, null, null, array(), 0.0, array(), 'insufficient_data', $now );
		}
		$day = DAY_IN_SECONDS;
		$w   = self::WINDOW_DAYS * $day;
		if ( $new ) {
			$first = $this->first_indexed_week( $pid, $anchor, $anchor + self::NEW_POST_MAX * $day );
			if ( null === $first ) {
				if ( $now < $anchor + self::NEW_POST_MAX * $day ) {
					return null;
				}
				return $this->record( $kind, null, null, array(), 0.0, array(), 'insufficient_data', $now );
			}
			if ( $now < $first + 2 * $w + self::LAG_DAYS * $day ) {
				return null;
			}
			$before = array( $first, $first + $w - $day );
			$after  = array( $first + $w, $first + 2 * $w - $day );
		} else {
			$before = array( $anchor - $w, $anchor - $day );
			$after  = array( $anchor, $anchor + $w - $day );
		}
		$b    = $this->page( $pid, $before );
		$a    = $this->page( $pid, $after );
		$site = self::pct( $this->site( $before ), $this->site( $after ) );
		$conf = self::CONFOUNDERS;
		$post = get_post( $pid );
		if ( ! $new && $post instanceof \WP_Post && (string) $post->post_modified_gmt > $anchor_gmt ) {
			array_unshift( $conf, 'post_edited_again' );
		}
		if ( null === $b || null === $a ) {
			return $this->record( $kind, $b, $a, array(), $site, $conf, 'insufficient_data', $now );
		}
		$diff  = self::pct( (float) $b['clicks'], (float) $a['clicks'] ) - $site;
		$th    = self::thresholds();
		$v     = $diff > $th['improved'] ? 'improved' : ( $diff < $th['declined'] ? 'declined' : 'flat' );
		$query = $this->queries( $pid, $before, $after );
		return $this->record( $kind, $b, $a, $query, $site, $conf, $v, $now );
	}

	/**
	 * Verdict thresholds in percentage points against the site trend (A-16c-1), filterable.
	 *
	 * @return array{improved:float, declined:float}
	 */
	public static function thresholds(): array {
		$def = array(
			'improved' => 10.0,
			'declined' => -10.0,
		);
		$f   = apply_filters( 'bbai_outcome_thresholds', $def );
		if ( ! is_array( $f ) || ! isset( $f['improved'], $f['declined'] ) || ! is_numeric( $f['improved'] ) || ! is_numeric( $f['declined'] ) || (float) $f['declined'] > (float) $f['improved'] ) {
			return $def;
		}
		return array(
			'improved' => (float) $f['improved'],
			'declined' => (float) $f['declined'],
		);
	}

	/**
	 * Change kind used for the plan summary: payload `change_kind`, then `mode`, then the type.
	 *
	 * @param array $row Row.
	 * @return string
	 */
	public static function change_kind( array $row ): string {
		$p = is_array( $row['payload'] ?? null ) ? $row['payload'] : array();
		foreach ( array( 'change_kind', 'mode' ) as $k ) {
			$v = sanitize_key( (string) ( $p[ $k ] ?? '' ) );
			if ( '' !== $v ) {
				return $v;
			}
		}
		return sanitize_key( (string) ( $row['type'] ?? 'other' ) );
	}

	/**
	 * Percentage change; 0 -> 0 is 0, 0 -> more is +100.
	 *
	 * @param float $before Before.
	 * @param float $after  After.
	 * @return float
	 */
	public static function pct( float $before, float $after ): float {
		if ( $before <= 0.0 ) {
			return $after > 0.0 ? 100.0 : 0.0;
		}
		return round( ( $after - $before ) / $before * 100, 2 );
	}

	/**
	 * Outcome array.
	 *
	 * @param string     $kind    Change kind.
	 * @param array|null $before  Before metrics.
	 * @param array|null $after   After metrics.
	 * @param array      $queries Query metrics.
	 * @param float      $site    Site trend percent.
	 * @param string[]   $conf    Confounders.
	 * @param string     $verdict Verdict.
	 * @param int        $now     Unix time.
	 * @return array
	 */
	private function record( string $kind, ?array $before, ?array $after, array $queries, float $site, array $conf, string $verdict, int $now ): array {
		return array(
			'window_days'    => self::WINDOW_DAYS,
			'change_kind'    => $kind,
			'before'         => null === $before ? self::metrics( 0, 0, 0 ) : $before,
			'after'          => null === $after ? self::metrics( 0, 0, 0 ) : $after,
			'queries'        => $queries,
			'site_trend_pct' => $site,
			'confounders'    => array() === $conf ? self::CONFOUNDERS : $conf,
			'verdict'        => $verdict,
			'measured_gmt'   => gmdate( 'Y-m-d H:i:s', $now ),
		);
	}

	/**
	 * Metrics shape.
	 *
	 * @param float $clicks      Clicks.
	 * @param float $impressions Impressions.
	 * @param float $position    Impression-weighted position.
	 * @return array
	 */
	private static function metrics( float $clicks, float $impressions, float $position ): array {
		return array(
			'clicks'      => round( $clicks, 2 ),
			'impressions' => round( $impressions, 2 ),
			'ctr'         => $impressions > 0 ? round( $clicks / $impressions, 4 ) : 0.0,
			'position'    => round( $position, 2 ),
		);
	}

	/**
	 * Page totals of a window, keyed by post id (cached per run).
	 *
	 * @param array $win [from, to] unix.
	 * @return array
	 */
	private function totals( array $win ): array {
		$from = gmdate( 'Y-m-d', $win[0] );
		$to   = gmdate( 'Y-m-d', $win[1] );
		$key  = $from . '|' . $to;
		if ( ! isset( $this->windows[ $key ] ) ) {
			$this->windows[ $key ] = array_column( $this->snapshots->window_page_totals( $from, $to ), null, 'post_id' );
		}
		return $this->windows[ $key ];
	}

	/**
	 * Page metrics, or null when the window has no rows for the post.
	 *
	 * @param int   $pid Post.
	 * @param array $win Window.
	 * @return array|null
	 */
	private function page( int $pid, array $win ): ?array {
		$t = $this->totals( $win );
		if ( ! isset( $t[ $pid ] ) ) {
			return null;
		}
		return self::metrics( (float) $t[ $pid ]['clicks'], (float) $t[ $pid ]['impressions'], (float) $t[ $pid ]['position'] );
	}

	/**
	 * Site clicks of a window: the sum of page rows (A-16c-2; no site-level row kind exists).
	 *
	 * @param array $win Window.
	 * @return float
	 */
	private function site( array $win ): float {
		return (float) array_sum( array_column( $this->totals( $win ), 'clicks' ) );
	}

	/**
	 * Top queries of the page (by before-window impressions, at most 10) with both windows. The
	 * stored evidence block carries no query ids, so the page's own query rows are used.
	 *
	 * @param int   $pid    Post.
	 * @param array $before Window.
	 * @param array $after  Window.
	 * @return array[]
	 */
	private function queries( int $pid, array $before, array $after ): array {
		$pick = function ( array $win ) use ( $pid ): array {
			$out = array();
			foreach ( $this->snapshots->window_pairs( gmdate( 'Y-m-d', $win[0] ), gmdate( 'Y-m-d', $win[1] ), 1 ) as $r ) {
				if ( (int) $r['post_id'] === $pid ) {
					$out[ (string) $r['query_hash'] ] = $r;
				}
			}
			return $out;
		};
		$b    = $pick( $before );
		$a    = $pick( $after );
		$out  = array();
		foreach ( array_slice( array() !== $b ? $b : $a, 0, self::MAX_QUERIES, true ) as $hash => $r ) {
			$x     = $a[ $hash ] ?? null;
			$y     = $b[ $hash ] ?? null;
			$out[] = array(
				'query_hash' => (string) $hash,
				'query'      => (string) $r['query'],
				'before'     => null === $y ? self::metrics( 0, 0, 0 ) : self::metrics( (float) $y['clicks'], (float) $y['impressions'], (float) $y['position'] ),
				'after'      => null === $x ? self::metrics( 0, 0, 0 ) : self::metrics( (float) $x['clicks'], (float) $x['impressions'], (float) $x['position'] ),
			);
		}
		return $out;
	}

	/**
	 * Start (unix) of the first weekly row with impressions > 0 in a range, or null.
	 *
	 * @param int $pid  Post.
	 * @param int $from Unix.
	 * @param int $to   Unix.
	 * @return int|null
	 */
	private function first_indexed_week( int $pid, int $from, int $to ): ?int {
		foreach ( $this->snapshots->rows_for_post( $pid, gmdate( 'Y-m-d', $from - 7 * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $to ) ) as $r ) {
			if ( 'page' === (string) $r['row_kind'] && 'week' === (string) $r['period_type'] && (int) $r['impressions'] > 0 ) {
				$t = strtotime( (string) $r['period_start'] . ' 00:00:00 UTC' );
				return false === $t ? null : $t;
			}
		}
		return null;
	}

	/**
	 * Seconds.
	 *
	 * @return float
	 */
	private function seconds(): float {
		return (float) call_user_func( $this->seconds );
	}
}
