<?php
/**
 * WP-Cron implementation of the job queue (SRS 08 JOB-010, JOB-040, JOB-160/161).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\JobQueue;
use BuddyBot\Advisor\Providers\Site_Time;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the cron array; schedules with wp_schedule_*; never spawns cron or makes a loopback request.
 */
final class CronQueue implements JobQueue {

	public const DAILY = 'dpwap_ai_daily';
	public const TICK  = 'dpwap_ai_tick';
	public const DIRTY = 'dpwap_ai_process_dirty';
	public const HOUR  = 3;

	/**
	 * Unix clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param callable|null $now Unix time seam.
	 */
	public function __construct( ?callable $now = null ) {
		$this->now = null === $now ? array( Clock::class, 'now' ) : $now;
	}

	/**
	 * Pending events of a hook: list of [timestamp, args].
	 *
	 * @param string $hook Hook.
	 * @return array[]
	 */
	public static function events( string $hook ): array {
		$out  = array();
		$cron = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		foreach ( (array) $cron as $ts => $hooks ) {
			if ( ! isset( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) {
				continue;
			}
			foreach ( $hooks[ $hook ] as $event ) {
				$out[] = array( (int) $ts, (array) ( $event['args'] ?? array() ) );
			}
		}
		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $run_id   Run id.
	 * @param int $slice_no Slice number.
	 * @param int $delay    Seconds.
	 * @return bool
	 */
	public function schedule_tick( int $run_id, int $slice_no, int $delay = 60 ): bool {
		if ( $this->has_pending_tick( $run_id ) ) {
			return true;
		}
		$r = wp_schedule_single_event( $this->now() + max( 0, $delay ), self::TICK, array( $run_id, $slice_no ) );
		return true === $r || $this->has_pending_tick( $run_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $run_id Run id.
	 * @return bool
	 */
	public function has_pending_tick( int $run_id ): bool {
		foreach ( self::events( self::TICK ) as $e ) {
			if ( (int) ( $e[1][0] ?? 0 ) === $run_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $run_id Run id; 0 = all.
	 * @return int
	 */
	public function cancel_ticks( int $run_id = 0 ): int {
		$n = 0;
		foreach ( self::events( self::TICK ) as $e ) {
			if ( 0 === $run_id || (int) ( $e[1][0] ?? 0 ) === $run_id ) {
				if ( true === wp_unschedule_event( $e[0], self::TICK, $e[1] ) ) {
					++$n;
				}
			}
		}
		return $n;
	}

	/**
	 * Debounce delay: filter dpwap_ai_debounce_seconds, default 600, clamp 300-900.
	 *
	 * @return int
	 */
	public static function debounce(): int {
		return max( 300, min( 900, (int) apply_filters( 'dpwap_ai_debounce_seconds', 600 ) ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $delay Seconds.
	 * @return bool
	 */
	public function schedule_dirty( int $delay ): bool {
		if ( array() !== self::events( self::DIRTY ) ) {
			return true;
		}
		return true === wp_schedule_single_event( $this->now() + max( 0, $delay ), self::DIRTY );
	}

	/**
	 * Daily offset 0-3599 (created once).
	 *
	 * @return int
	 */
	public static function offset(): int {
		$v = get_option( Options::DAILY_OFFSET, null );
		if ( null === $v || false === $v || ! is_numeric( $v ) ) {
			$v = wp_rand( 0, 3599 );
			update_option( Options::DAILY_OFFSET, $v, false );
		}
		return max( 0, min( 3599, (int) $v ) );
	}

	/**
	 * Next 03:00 site time plus the offset, after $now.
	 *
	 * @param int $now    Unix time.
	 * @param int $offset Offset seconds.
	 * @return int
	 */
	public static function first_daily( int $now, int $offset ): int {
		$d  = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( Site_Time::timezone() );
		$at = $d->setTime( self::HOUR, 0, 0 )->getTimestamp() + $offset;
		if ( $at <= $now ) {
			$at = $d->modify( '+1 day' )->setTime( self::HOUR, 0, 0 )->getTimestamp() + $offset;
		}
		return $at;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function ensure_daily(): bool {
		$events = self::events( self::DAILY );
		if ( 1 === count( $events ) ) {
			return true;
		}
		foreach ( array_slice( $events, 1 ) as $e ) {
			wp_unschedule_event( $e[0], self::DAILY, $e[1] );
		}
		if ( array() !== $events ) {
			return true;
		}
		return true === wp_schedule_event( self::first_daily( $this->now(), self::offset() ), 'daily', self::DAILY );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return int
	 */
	public function clear_all(): int {
		$n = 0;
		foreach ( Options::CRON_HOOKS as $hook ) {
			$r  = wp_unschedule_hook( $hook );
			$n += is_int( $r ) ? $r : 0;
		}
		return $n;
	}

	/**
	 * Work events only (ticks and dirty); the daily event stays.
	 *
	 * @return int
	 */
	public function clear_work(): int {
		$n = $this->cancel_ticks( 0 );
		$r = wp_unschedule_hook( self::DIRTY );
		return $n + ( is_int( $r ) ? $r : 0 );
	}

	/**
	 * Now.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) call_user_func( $this->now );
	}
}
