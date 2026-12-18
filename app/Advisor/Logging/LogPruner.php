<?php
/**
 * Log retention and row cap (SRS 10 LOG-040/042, AC-10-N).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Logging;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Batched, time-boxed and resumable pruning. Scheduling belongs to WP-12 (dpwap_ai_daily).
 */
final class LogPruner {

	public const DEFAULT_DAYS = array(
		'debug'   => 1,
		'info'    => 14,
		'warning' => 30,
		'error'   => 30,
	);
	public const BOUNDS       = array(
		'debug'   => array( 1, 7 ),
		'info'    => array( 1, 30 ),
		'warning' => array( 7, 90 ),
		'error'   => array( 7, 90 ),
	);
	public const ROW_CAP      = 10000;
	public const BATCH        = 500;
	public const TIME_BUDGET  = 10;

	/**
	 * Repository.
	 *
	 * @var LogRepository
	 */
	private LogRepository $repo;

	/**
	 * Unix time source.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Elapsed-time source (float seconds).
	 *
	 * @var callable
	 */
	private $clock_seconds;

	/**
	 * Constructor.
	 *
	 * @param LogRepository $repo          Repository.
	 * @param callable|null $now           Returns a unix timestamp.
	 * @param callable|null $clock_seconds Returns float seconds (budget clock).
	 */
	public function __construct( LogRepository $repo, ?callable $now = null, ?callable $clock_seconds = null ) {
		$this->repo          = $repo;
		$this->now           = null === $now ? array( Clock::class, 'now' ) : $now;
		$this->clock_seconds = null === $clock_seconds ? static function () {
			return microtime( true );
		} : $clock_seconds;
	}

	/**
	 * Retention days per level: option override clamped to BOUNDS (A-05-4).
	 *
	 * @return array<string,int>
	 */
	public static function retention_days(): array {
		$opt = get_option( Options::LOG_RETENTION, array() );
		$opt = is_array( $opt ) ? $opt : array();
		$out = array();
		foreach ( self::DEFAULT_DAYS as $level => $days ) {
			$v             = isset( $opt[ $level ] ) && is_numeric( $opt[ $level ] ) ? (int) $opt[ $level ] : $days;
			$out[ $level ] = max( self::BOUNDS[ $level ][0], min( self::BOUNDS[ $level ][1], $v ) );
		}
		return $out;
	}

	/**
	 * Cutoff GMT per level name; rows older are pruned and never shown (LOG-042, WP-17 viewer).
	 *
	 * @return array<string,string>
	 */
	public function cutoffs(): array {
		$now = (int) call_user_func( $this->now );
		$out = array();
		foreach ( self::retention_days() as $level => $days ) {
			$out[ $level ] = gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
		}
		$out['critical'] = $out['error'];
		return $out;
	}

	/**
	 * Retention, then row cap, then file-sink cleanup.
	 *
	 * @return array{deleted:int,done:bool}
	 */
	public function prune(): array {
		$start   = (float) call_user_func( $this->clock_seconds );
		$deleted = 0;
		$by_num  = array();
		foreach ( $this->cutoffs() as $level => $cutoff ) {
			$by_num[ LogRepository::LEVELS[ $level ] ] = $cutoff;
		}
		while ( true ) {
			$ids = $this->repo->prune_ids( $by_num, self::BATCH );
			if ( array() === $ids ) {
				break;
			}
			$deleted += $this->repo->delete_by_ids( $ids );
			if ( $this->over_budget( $start ) ) {
				return array(
					'deleted' => $deleted,
					'done'    => false,
				);
			}
		}
		$excess = $this->repo->count_rows() - self::ROW_CAP;
		while ( $excess > 0 ) {
			$take = min( self::BATCH, $excess );
			$ids  = $this->repo->oldest_ids( LogRepository::LEVELS['warning'], $take );
			if ( array() === $ids ) {
				$ids = $this->repo->oldest_ids( LogRepository::LEVELS['critical'], $take );
			}
			if ( array() === $ids ) {
				break;
			}
			$n        = $this->repo->delete_by_ids( $ids );
			$deleted += $n;
			$excess  -= max( 1, $n );
			if ( $excess > 0 && $this->over_budget( $start ) ) {
				return array(
					'deleted' => $deleted,
					'done'    => false,
				);
			}
		}
		$this->prune_files();
		return array(
			'deleted' => $deleted,
			'done'    => true,
		);
	}

	/**
	 * "Clear all logs": writes the clear event first, then deletes every other row (LOG-040).
	 *
	 * @param int $user_id User who cleared.
	 * @return int Rows deleted.
	 */
	public function clear_all( int $user_id ): int {
		$keep = $this->repo->insert(
			array(
				'created_gmt' => gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->now ) ),
				'level'       => LogRepository::LEVELS['info'],
				'channel'     => 'runner',
				'code'        => '',
				'message'     => 'Logs cleared',
				'context'     => array( 'user_id' => $user_id ),
				'request_id'  => '',
			)
		);
		if ( $keep < 1 ) {
			return 0;
		}
		return $this->repo->delete_all_except( $keep );
	}

	/**
	 * Whether the time budget is used up.
	 *
	 * @param float $start Start seconds.
	 * @return bool
	 */
	private function over_budget( float $start ): bool {
		return ( (float) call_user_func( $this->clock_seconds ) - $start ) >= self::TIME_BUDGET;
	}

	/**
	 * Deletes file-sink files past debug retention; removes the folder 24 h after the sink went quiet.
	 *
	 * @return void
	 */
	private function prune_files(): void {
		$dir = FileSink::dir();
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$now    = (int) call_user_func( $this->now );
		$cutoff = $now - self::retention_days()['debug'] * DAY_IN_SECONDS;
		$files  = FileSink::files( $dir );
		foreach ( $files as $i => $file ) {
			if ( (int) filemtime( $file ) < $cutoff ) {
				wp_delete_file( $file );
				unset( $files[ $i ] );
			}
		}
		if ( array() !== $files || FileSink::enabled() ) {
			return;
		}
		$until = DebugWindow::until();
		if ( 0 !== $until && $now < $until + DAY_IN_SECONDS ) {
			return;
		}
		foreach ( array_keys( FileSink::GUARDS ) as $name ) {
			wp_delete_file( $dir . $name );
		}
		$left = scandir( $dir );
		if ( is_array( $left ) && 2 === count( $left ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removes our own empty log folder under uploads; WP_Filesystem not loaded in cron
		}
	}
}
