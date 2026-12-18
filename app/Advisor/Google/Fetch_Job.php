<?php
/**
 * Resumable, step-sized fetch of finalised weeks (SRS 04 GOO-080..086, SRS 03 DAT-020, NFR-093/097; A-10-3..5).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Analytics\SnapshotWriter;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Storage\Repository\LockRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A unit is one finalised ISO week (Mon..Sun, Pacific Time) of one family and shape. step() processes
 * units until its time budget is spent, persists progress after each unit and never sleeps: backoff
 * delays come back as `wait_until` for the next step call (WP-12 schedules it). Never runs on activation
 * or page load.
 */
final class Fetch_Job {

	public const LAG_DAYS         = 3;
	public const BACKFILL_WEEKS   = 13;
	public const WY_WEEKS         = 4;
	public const MAX_MONTHS       = 16;
	public const DEFAULT_MAX_ROWS = 100000;
	public const DELAYS           = array( 2, 4, 8, 16 );
	public const RETRY_LATER      = 900;
	public const MAX_REQUEUES     = 6;
	public const GA4_MIN_TOKENS   = 2000;
	public const GA4_PAUSE        = 3600;
	public const LOCK             = 'fetch';
	public const TIMEZONE         = 'America/Los_Angeles';

	/**
	 * Source manager.
	 *
	 * @var Source_Manager
	 */
	private Source_Manager $m;

	/**
	 * Writer.
	 *
	 * @var SnapshotWriter
	 */
	private SnapshotWriter $w;

	/**
	 * Mapper.
	 *
	 * @var Page_Mapper
	 */
	private Page_Mapper $mapper;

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
	 * Jitter: returns 0..1 float.
	 *
	 * @var callable
	 */
	private $rand;

	/**
	 * Budget clock (float seconds).
	 *
	 * @var callable
	 */
	private $clock_seconds;

	/**
	 * Lock (CAS, D-098).
	 *
	 * @var Lock
	 */
	private Lock $lock;

	/**
	 * Constructor.
	 *
	 * @param Source_Manager $m             Source manager.
	 * @param SnapshotWriter $w             Writer.
	 * @param Page_Mapper    $mapper        Mapper.
	 * @param Logger|null    $logger        Logger.
	 * @param callable|null  $now           Unix time seam.
	 * @param callable|null  $rand          Jitter seam (0..1).
	 * @param callable|null  $clock_seconds Budget clock seam.
	 */
	public function __construct( Source_Manager $m, SnapshotWriter $w, Page_Mapper $mapper, ?Logger $logger = null, ?callable $now = null, ?callable $rand = null, ?callable $clock_seconds = null ) {
		$this->m             = $m;
		$this->w             = $w;
		$this->mapper        = $mapper;
		$this->logger        = $logger;
		$this->now           = null === $now ? array( Clock::class, 'now' ) : $now;
		$this->rand          = null === $rand ? static function () {
			return wp_rand( 0, 1000 ) / 1000;
		} : $rand;
		$this->clock_seconds = null === $clock_seconds ? static function () {
			return microtime( true );
		} : $clock_seconds;
		$this->lock          = new Lock( new LockRepository(), $this->now );
	}

	/**
	 * Per-week row cap for [page,query] (GOO-081): constant, then filter; >= 1.
	 *
	 * @return int
	 */
	public static function max_rows(): int {
		$v = defined( 'DPWAP_AI_GSC_MAX_ROWS' ) ? (int) constant( 'DPWAP_AI_GSC_MAX_ROWS' ) : self::DEFAULT_MAX_ROWS;
		return max( 1, (int) apply_filters( 'dpwap_ai_gsc_max_rows', $v ) );
	}

	/**
	 * Today in Pacific Time (Y-m-d).
	 *
	 * @return string
	 */
	public function today_pt(): string {
		$d = new \DateTime( '@' . (int) call_user_func( $this->now ) );
		$d->setTimezone( new \DateTimeZone( self::TIMEZONE ) );
		return $d->format( 'Y-m-d' );
	}

	/**
	 * End (Sunday) of the last finalised week: the latest Sunday on or before today - 3 days.
	 *
	 * @param string $today_pt Y-m-d.
	 * @return string
	 */
	public static function last_week_end( string $today_pt ): string {
		$t   = strtotime( $today_pt . ' 00:00:00 UTC' ) - self::LAG_DAYS * DAY_IN_SECONDS;
		$dow = (int) gmdate( 'N', $t );
		return gmdate( 'Y-m-d', 7 === $dow ? $t : $t - $dow * DAY_IN_SECONDS );
	}

	/**
	 * Weeks to hold: 13 finalised weeks (W90) newest first, then the 4 WY weeks inside 16 months.
	 *
	 * @param string $today_pt Y-m-d.
	 * @return array[] {start, end, label}
	 */
	public static function weeks( string $today_pt ): array {
		$end   = strtotime( self::last_week_end( $today_pt ) . ' 00:00:00 UTC' );
		$limit = gmdate( 'Y-m-d', (int) strtotime( $today_pt . ' 00:00:00 UTC -' . self::MAX_MONTHS . ' months' ) );
		$out   = array();
		for ( $i = 0; $i < self::BACKFILL_WEEKS; $i++ ) {
			$e     = $end - $i * WEEK_IN_SECONDS;
			$out[] = array(
				'start' => gmdate( 'Y-m-d', $e - 6 * DAY_IN_SECONDS ),
				'end'   => gmdate( 'Y-m-d', $e ),
				'label' => $i < 4 ? 'W0' : 'W90',
			);
		}
		for ( $i = 0; $i < self::WY_WEEKS; $i++ ) {
			$e = $end - ( 52 + $i ) * WEEK_IN_SECONDS;
			$s = gmdate( 'Y-m-d', $e - 6 * DAY_IN_SECONDS );
			if ( $s < $limit ) {
				continue;
			}
			$out[] = array(
				'start' => $s,
				'end'   => gmdate( 'Y-m-d', $e ),
				'label' => 'WY',
			);
		}
		return $out;
	}

	/**
	 * Units still needed.
	 *
	 * @param string|null $today_pt Y-m-d PT (default now).
	 * @return array[] {source_family, week_start, week_end, shape, key}
	 */
	public function plan( ?string $today_pt = null ): array {
		$today = null === $today_pt ? $this->today_pt() : $today_pt;
		$state = $this->state();
		$fams  = array(
			array( 'gsc', 'page' ),
			array( 'gsc', 'query' ),
		);
		if ( isset( Source_Manager::active_map()['ga4'] ) ) {
			$fams[] = array( 'ga4', 'page' );
		}
		$out = array();
		foreach ( self::weeks( $today ) as $wk ) {
			foreach ( $fams as $f ) {
				$key = self::key( $f[0], $f[1], $wk['start'] );
				if ( isset( $state['weeks'][ $key ] ) ) {
					continue;
				}
				$out[] = array(
					'source_family' => $f[0],
					'week_start'    => $wk['start'],
					'week_end'      => $wk['end'],
					'shape'         => $f[1],
					'key'           => $key,
				);
			}
		}
		return $out;
	}

	/**
	 * State key of a unit.
	 *
	 * @param string $family gsc|ga4.
	 * @param string $shape  page|query.
	 * @param string $start  Week start.
	 * @return string
	 */
	public static function key( string $family, string $shape, string $start ): string {
		return ( 'ga4' === $family ? 'ga4' : $family . '_' . $shape ) . ':' . $start;
	}

	/**
	 * Persisted state with defaults.
	 *
	 * @return array
	 */
	public function state(): array {
		$s = get_option( Options::FETCH_STATE, array() );
		$s = is_array( $s ) ? $s : array();
		return $s + array(
			'weeks'            => array(),
			'last_fetch_gmt'   => '',
			'cursor'           => '',
			'attempts'         => 0,
			'requeues'         => 0,
			'wait_until'       => 0,
			'ga4_paused_until' => 0,
		);
	}

	/**
	 * One step.
	 *
	 * @param float $budget_seconds Time budget.
	 * @return array|\WP_Error
	 */
	public function step( float $budget_seconds ) {
		$handle = $this->lock->try_acquire( self::LOCK, max( 30, (int) ceil( $budget_seconds * 3 ) ) );
		if ( null === $handle ) {
			return Errors::make( 'fetch_locked', 'fetch' );
		}
		try {
			return $this->run_step( $budget_seconds );
		} finally {
			$this->lock->release( $handle );
		}
	}

	/**
	 * Clears state and lock (CLI only).
	 *
	 * @return void
	 */
	public function reset(): void {
		delete_option( Options::FETCH_STATE );
		delete_option( Options::LOCK_FETCH );
	}

	/**
	 * Step body (lock held).
	 *
	 * @param float $budget Seconds.
	 * @return array
	 */
	private function run_step( float $budget ): array {
		$state = $this->state();
		$now   = (int) call_user_func( $this->now );
		$out   = array(
			'state'         => 'running',
			'done_units'    => array(),
			'missing_units' => array(),
			'stats'         => array(
				'rows_written'      => 0,
				'rows_dropped_pii'  => 0,
				'rows_below_min'    => 0,
				'truncated'         => 0,
				'unmapped_material' => 0,
				'ga4_paused'        => false,
				'source_used'       => array(),
			),
		);
		if ( (int) $state['wait_until'] > $now ) {
			$out['state']      = 'waiting';
			$out['wait_until'] = (int) $state['wait_until'];
			return $this->finish( $out, $state );
		}
		$start  = (float) call_user_func( $this->clock_seconds );
		$paused = (int) $state['ga4_paused_until'] > $now;
		$first  = true;
		foreach ( $this->plan() as $u ) {
			if ( 'ga4' === $u['source_family'] && $paused ) {
				continue;
			}
			if ( ! $first && (float) call_user_func( $this->clock_seconds ) - $start >= $budget ) {
				return $this->finish( $out, $state );
			}
			$first           = false;
			$state['cursor'] = $u['key'];
			$r               = $this->run_unit( $u, $state, $out, $now );
			$this->save( $state );
			if ( 'waiting' === $r || 'retry_later' === $r ) {
				$out['state']      = $r;
				$out['wait_until'] = (int) $state['wait_until'];
				return $this->finish( $out, $state );
			}
			$paused = (int) $state['ga4_paused_until'] > $now;
		}
		$left = array_filter(
			$this->plan(),
			static function ( $u ) use ( $paused ) {
				return ! ( 'ga4' === $u['source_family'] && $paused );
			}
		);
		if ( array() !== $left ) {
			return $this->finish( $out, $state );
		}
		if ( $paused && array() !== $this->plan() ) {
			$out['state']               = 'waiting';
			$out['wait_until']          = (int) $state['ga4_paused_until'];
			$out['stats']['ga4_paused'] = true;
			return $this->finish( $out, $state );
		}
		$state['last_fetch_gmt'] = Clock::now_gmt();
		$state['cursor']         = '';
		$this->save( $state );
		$out['state'] = 'done';
		return $this->finish( $out, $state );
	}

	/**
	 * Runs one unit; returns done|missing|waiting|retry_later.
	 *
	 * @param array $u     Unit.
	 * @param array $state State (by reference).
	 * @param array $out   Step result (by reference).
	 * @param int   $now   Unix time.
	 * @return string
	 */
	private function run_unit( array $u, array &$state, array &$out, int $now ): string {
		try {
			$win = new Window( $u['week_start'], $u['week_end'] );
		} catch ( \InvalidArgumentException $e ) {
			return $this->mark( $state, $out, $u['key'], 'missing' );
		}
		$res = $this->walk( $u, $win );
		if ( $res instanceof \WP_Error ) {
			return $this->on_error( $res, $u, $state, $out, $now );
		}
		if ( ! $res instanceof Row_Set ) {
			return $this->mark( $state, $out, $u['key'], 'missing' );
		}
		$state['attempts']                                  = 0;
		$out['stats']['source_used'][ $u['source_family'] ] = $res->source;
		if ( ! empty( $res->meta['skipped'] ) ) {
			return $this->mark( $state, $out, $u['key'], 'missing' );
		}
		if ( 'csv' === $res->source ) {
			// CSV rows already live in snapshots as source=csv (WP-09); nothing to copy.
			return $this->mark( $state, $out, $u['key'], 'done' );
		}
		$fetch_id = bin2hex( random_bytes( 6 ) );
		$urls     = array();
		foreach ( $res->rows as $r ) {
			$urls[] = self::absolute( (string) $r['page_url'] );
		}
		$map  = $this->mapper->resolve_many( $urls );
		$rows = array();
		foreach ( $res->rows as $r ) {
			$m      = $map[ self::absolute( (string) $r['page_url'] ) ] ?? array(
				'page_id' => 0,
				'post_id' => 0,
				'status'  => 'unmapped',
			);
			$rows[] = array(
				'page_id'     => (int) $m['page_id'],
				'post_id'     => (int) $m['post_id'],
				'row_kind'    => 'page' === $u['shape'] ? 'page' : 'query',
				'query'       => (string) $r['query'],
				'clicks'      => (int) $r['clicks'],
				'impressions' => (int) $r['impressions'],
				'position'    => (float) $r['position'],
				'extra'       => (array) $r['extra'],
			);
			if ( 'gsc' === $u['source_family'] && 'page' === $u['shape'] && Page_Mapper::unmapped_material( $m, (int) $r['impressions'] ) ) {
				++$out['stats']['unmapped_material'];
			}
		}
		$out['stats']['rows_dropped_pii'] += (int) ( $res->meta['pii_dropped'] ?? 0 );
		if ( 'ga4' === $u['source_family'] ) {
			$s                             = $this->w->write_ga4_week( $u['week_start'], $u['week_end'], $rows, $fetch_id, $res->meta );
			$out['stats']['rows_written'] += $s['written'];
			$remaining                     = $res->meta['property_quota']['tokensPerHour']['remaining'] ?? null;
			if ( is_numeric( $remaining ) && (int) $remaining < self::GA4_MIN_TOKENS ) {
				$state['ga4_paused_until']  = $now + self::GA4_PAUSE;
				$out['stats']['ga4_paused'] = true;
			}
		} else {
			$s                                 = $this->w->write_week( 'gsc', $u['week_start'], $u['week_end'], $rows, $fetch_id, $u['shape'] );
			$out['stats']['rows_written']     += $s['written'];
			$out['stats']['rows_dropped_pii'] += $s['dropped_pii'];
			$out['stats']['rows_below_min']   += $s['below_min'];
		}
		if ( $res->truncated ) {
			++$out['stats']['truncated'];
			return $this->mark( $state, $out, $u['key'], 'partial' );
		}
		return $this->mark( $state, $out, $u['key'], 'done' );
	}

	/**
	 * Walks chain( family ) in order (GOO-084): a Row_Set, a transient error or `no_data` stops the walk;
	 * other non-transient errors (auth, not supported, ...) move to the next source.
	 *
	 * @param array  $u   Unit.
	 * @param Window $win Window.
	 * @return Row_Set|\WP_Error
	 */
	private function walk( array $u, Window $win ) {
		$last = null;
		foreach ( $this->m->chain( $u['source_family'] ) as $src ) {
			try {
				if ( ! $src->is_available() ) {
					continue;
				}
				$res = 'ga4' === $u['source_family']
					? $src->fetch_ga4_report( $win, new Ga4_Query() )
					: $src->fetch_search_analytics( $win, 'page' === $u['shape'] ? array( 'page' ) : array( 'page', 'query' ), self::max_rows() );
			} catch ( \Throwable $e ) {
				$res = Errors::internal( $src->id() );
			}
			if ( $res instanceof Row_Set ) {
				return $res;
			}
			if ( ! $res instanceof \WP_Error ) {
				$res = Errors::internal( $src->id() );
			}
			$code = Errors::code( $res );
			if ( 'no_data' === $code || in_array( $code, Errors::TRANSIENT, true ) ) {
				return $res;
			}
			$last = $res;
		}
		return null === $last ? Errors::make( 'google_unavailable', 'fetch' ) : $last;
	}

	/**
	 * Error handling: transient -> backoff (GOO-084); no_data -> done empty; other -> missing.
	 *
	 * @param \WP_Error $e     Error.
	 * @param array     $u     Unit.
	 * @param array     $state State (by reference).
	 * @param array     $out   Result (by reference).
	 * @param int       $now   Unix time.
	 * @return string
	 */
	private function on_error( \WP_Error $e, array $u, array &$state, array &$out, int $now ): string {
		$code = Errors::code( $e );
		if ( in_array( $code, Errors::TRANSIENT, true ) ) {
			$state['attempts'] = (int) $state['attempts'] + 1;
			$data              = (array) $e->get_error_data();
			if ( $state['attempts'] <= count( self::DELAYS ) ) {
				$retry               = (int) ( $data['retry_after'] ?? 0 );
				$delay               = $retry > 0 ? $retry : self::DELAYS[ $state['attempts'] - 1 ] + (float) call_user_func( $this->rand );
				$state['wait_until'] = $now + (int) ceil( $delay );
				$this->log(
					'info',
					'Google fetch backoff.',
					array(
						'code'    => $e->get_error_code(),
						'attempt' => $state['attempts'],
					)
				);
				return 'waiting';
			}
			$state['attempts'] = 0;
			$state['requeues'] = (int) $state['requeues'] + 1;
			if ( $state['requeues'] > self::MAX_REQUEUES ) {
				$state['requeues']   = 0;
				$state['wait_until'] = 0;
				$this->log( 'warning', 'Google fetch gave up on a week.', array( 'code' => 'dpwap_ai_retry_later' ) );
				return $this->mark( $state, $out, $u['key'], 'missing' );
			}
			$state['wait_until'] = $now + self::RETRY_LATER;
			$this->log(
				'warning',
				'Google fetch re-queued.',
				array(
					'code'     => 'dpwap_ai_retry_later',
					'requeues' => $state['requeues'],
				)
			);
			return 'retry_later';
		}
		$state['attempts'] = 0;
		if ( 'no_data' === $code ) {
			if ( 'gsc' === $u['source_family'] ) {
				$this->w->write_week( 'gsc', $u['week_start'], $u['week_end'], array(), bin2hex( random_bytes( 6 ) ), $u['shape'] );
			}
			return $this->mark( $state, $out, $u['key'], 'done' );
		}
		$this->log( 'info', 'Google week not available from any source.', array( 'code' => $e->get_error_code() ) );
		return $this->mark( $state, $out, $u['key'], 'missing' );
	}

	/**
	 * Records a unit outcome.
	 *
	 * @param array  $state  State.
	 * @param array  $out    Result.
	 * @param string $key    Unit key.
	 * @param string $status done|partial|missing.
	 * @return string
	 */
	private function mark( array &$state, array &$out, string $key, string $status ): string {
		$state['weeks'][ $key ] = $status;
		$state['requeues']      = 0;
		$state['wait_until']    = 0;
		if ( 'missing' !== $status ) {
			$out['done_units'][] = $key;
		}
		return $status;
	}

	/**
	 * Adds the missing list and returns.
	 *
	 * @param array $out   Result.
	 * @param array $state State.
	 * @return array
	 */
	private function finish( array $out, array $state ): array {
		$missing = array();
		foreach ( (array) $state['weeks'] as $k => $v ) {
			if ( 'missing' === $v ) {
				$missing[] = (string) $k;
			}
		}
		sort( $missing );
		$out['missing_units'] = $missing;
		return $out;
	}

	/**
	 * Saves the state (autoload no).
	 *
	 * @param array $state State.
	 * @return void
	 */
	private function save( array $state ): void {
		update_option( Options::FETCH_STATE, $state, false );
	}

	/**
	 * GA4 page paths become site URLs; full URLs pass through.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	private static function absolute( string $url ): string {
		return 0 === strpos( $url, '/' ) ? home_url( $url ) : $url;
	}

	/**
	 * Logs (channel google; codes and counts only).
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	private function log( string $level, string $message, array $context ): void {
		if ( null !== $this->logger ) {
			$this->logger->log( $level, $message, array( 'channel' => 'google' ) + $context );
		}
	}
}
