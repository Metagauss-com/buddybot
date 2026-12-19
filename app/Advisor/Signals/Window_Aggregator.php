<?php
/**
 * Window totals from week and month snapshot rows (SRS 04 GOO-080, D-046, DAT-027; A-10-3).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals;

use BuddyBot\Advisor\Google\Fetch_Job;
use BuddyBot\Advisor\Google\Window;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * W0/W1/W90/WY windows and SQL-aggregated reads (NFR-096: never all rows in PHP). Results are
 * memoised per instance.
 */
final class Window_Aggregator {

	public const MAX_MONTHS = 16;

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
	 * Today in Pacific Time (Y-m-d) or null for the clock.
	 *
	 * @var string|null
	 */
	private ?string $today_pt;

	/**
	 * Memo.
	 *
	 * @var array
	 */
	private array $memo = array();

	/**
	 * Constructor.
	 *
	 * @param SnapshotRepository|null $snaps    Snapshots.
	 * @param PageMapRepository|null  $map      Page map.
	 * @param string|null             $today_pt Today PT.
	 */
	public function __construct( ?SnapshotRepository $snaps = null, ?PageMapRepository $map = null, ?string $today_pt = null ) {
		$this->snaps    = null === $snaps ? new SnapshotRepository() : $snaps;
		$this->map      = null === $map ? new PageMapRepository() : $map;
		$this->today_pt = $today_pt;
	}

	/**
	 * The four windows; WY only when inside 16 months (else absent, not an error).
	 *
	 * @param string|null $today_pt Y-m-d PT.
	 * @return Window[] label => Window
	 */
	public function windows( ?string $today_pt = null ): array {
		$today = null !== $today_pt ? $today_pt : $this->today();
		$end   = strtotime( Fetch_Job::last_week_end( $today ) . ' 00:00:00 UTC' );
		$d     = static function ( int $t ): string {
			return gmdate( 'Y-m-d', $t );
		};
		$out   = array(
			'W0'  => new Window( $d( $end - 27 * DAY_IN_SECONDS ), $d( $end ), 'W0' ),
			'W1'  => new Window( $d( $end - 55 * DAY_IN_SECONDS ), $d( $end - 28 * DAY_IN_SECONDS ), 'W1' ),
			'W90' => new Window( $d( $end - 90 * DAY_IN_SECONDS ), $d( $end ), 'W90' ),
		);
		$ys    = $d( $end - ( 52 * 7 + 27 ) * DAY_IN_SECONDS );
		$limit = $d( (int) strtotime( $today . ' 00:00:00 UTC -' . self::MAX_MONTHS . ' months' ) );
		if ( $ys >= $limit ) {
			$out['WY'] = new Window( $ys, $d( $end - 52 * 7 * DAY_IN_SECONDS ), 'WY' );
		}
		return $out;
	}

	/**
	 * One window or null when absent.
	 *
	 * @param string $label Label.
	 * @return Window|null
	 */
	public function window( string $label ): ?Window {
		return $this->windows()[ $label ] ?? null;
	}

	/**
	 * Page totals per post.
	 *
	 * @param string $label Window label.
	 * @return array[] post_id => {post_id, source, clicks, impressions, ctr, position}
	 */
	public function page_totals( string $label ): array {
		$out = array();
		foreach ( $this->read( 'page', $label, 0 ) as $r ) {
			$out[ $r['post_id'] ] = $r;
		}
		return $out;
	}

	/**
	 * Weekly click and impression series for the Overview sparklines: up to `$weeks` integers each,
	 * oldest first, from the stored week rows (one grouped query; no daily data exists).
	 *
	 * @param int $weeks Max weeks.
	 * @return array{clicks:int[],impressions:int[]}
	 */
	public function weekly_series( int $weeks = 12 ): array {
		$rows = $this->snaps->weekly_page_totals( $weeks );
		return array(
			'clicks'      => array_column( $rows, 'clicks' ),
			'impressions' => array_column( $rows, 'impressions' ),
		);
	}

	/**
	 * Post + query pairs.
	 *
	 * @param string $label           Window label.
	 * @param int    $min_impressions Minimum impressions.
	 * @return array[]
	 */
	public function pairs( string $label, int $min_impressions = 1 ): array {
		return $this->read( 'pairs', $label, $min_impressions );
	}

	/**
	 * Query totals.
	 *
	 * @param string $label           Window label.
	 * @param int    $min_impressions Minimum impressions.
	 * @return array[]
	 */
	public function query_totals( string $label, int $min_impressions = 1 ): array {
		return $this->read( 'queries', $label, $min_impressions );
	}

	/**
	 * Site search terms (prefix removed) => count.
	 *
	 * @param string $label     Window label.
	 * @param int    $min_count Minimum count.
	 * @return array term => count
	 */
	public function search_terms( string $label, int $min_count = 1 ): array {
		$w = $this->window( $label );
		if ( null === $w ) {
			return array();
		}
		$out = array();
		foreach ( $this->snaps->window_search_terms( $w->start, $w->end, $min_count ) as $r ) {
			$out[ substr( (string) $r['query'], strlen( '_search:' ) ) ] = (int) $r['impressions'];
		}
		return $out;
	}

	/**
	 * Whether GSC or CSV rows exist.
	 *
	 * @return bool
	 */
	public function has_search_data(): bool {
		if ( ! isset( $this->memo['has'] ) ) {
			$this->memo['has'] = $this->snaps->has_source( 'gsc' ) || $this->snaps->has_source( 'csv' );
		}
		return $this->memo['has'];
	}

	/**
	 * Whether the site search log has rows.
	 *
	 * @return bool
	 */
	public function has_search_log(): bool {
		if ( ! isset( $this->memo['wp'] ) ) {
			$this->memo['wp'] = $this->snaps->has_source( 'wp' );
		}
		return $this->memo['wp'];
	}

	/**
	 * Languages per post.
	 *
	 * @param int[] $post_ids Ids.
	 * @return array post_id => lang
	 */
	public function langs_for_posts( array $post_ids ): array {
		return $this->map->langs_for_posts( $post_ids );
	}

	/**
	 * Memoised aggregate read with ctr recomputed.
	 *
	 * @param string $what  page|pairs|queries.
	 * @param string $label Window label.
	 * @param int    $min   Minimum impressions.
	 * @return array[]
	 */
	private function read( string $what, string $label, int $min ): array {
		$key = $what . ':' . $label . ':' . $min;
		if ( isset( $this->memo[ $key ] ) ) {
			return $this->memo[ $key ];
		}
		$w = $this->window( $label );
		if ( null === $w ) {
			$this->memo[ $key ] = array();
			return array();
		}
		if ( 'page' === $what ) {
			$rows = $this->snaps->window_page_totals( $w->start, $w->end );
		} elseif ( 'pairs' === $what ) {
			$rows = $this->snaps->window_pairs( $w->start, $w->end, $min );
		} else {
			$rows = $this->snaps->window_query_totals( $w->start, $w->end, $min );
		}
		foreach ( $rows as $i => $r ) {
			$rows[ $i ]['ctr'] = $r['impressions'] > 0 ? round( $r['clicks'] / $r['impressions'], 6 ) : 0.0;
		}
		$this->memo[ $key ] = $rows;
		return $rows;
	}

	/**
	 * Today in Pacific Time.
	 *
	 * @return string
	 */
	private function today(): string {
		if ( null !== $this->today_pt ) {
			return $this->today_pt;
		}
		$d = new \DateTime( '@' . Clock::now() );
		$d->setTimezone( new \DateTimeZone( Fetch_Job::TIMEZONE ) );
		return $d->format( 'Y-m-d' );
	}
}
