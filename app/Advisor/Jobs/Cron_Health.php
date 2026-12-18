<?php
/**
 * Cron staleness (SRS 08 JOB-155, JOB-162). No HTTP.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stale = pending work and no tick for 15 min, or DISABLE_WP_CRON with no tick in 15 min, or a
 * module event overdue by more than 15 min.
 */
final class Cron_Health {

	public const STALE_AFTER = 900;

	/**
	 * Runs.
	 *
	 * @var RunRepository|null
	 */
	private ?RunRepository $runs;

	/**
	 * Unix clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * DISABLE_WP_CRON reader (seam).
	 *
	 * @var callable
	 */
	private $disabled;

	/**
	 * Constructor.
	 *
	 * @param RunRepository|null $runs     Runs.
	 * @param callable|null      $now      Unix time seam.
	 * @param callable|null      $disabled fn(): bool.
	 */
	public function __construct( ?RunRepository $runs = null, ?callable $now = null, ?callable $disabled = null ) {
		$this->runs     = $runs;
		$this->now      = null === $now ? array( Clock::class, 'now' ) : $now;
		$this->disabled = null === $disabled ? static function () {
			return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		} : $disabled;
	}

	/**
	 * Whether work is pending (an active, not paused run).
	 *
	 * @return bool
	 */
	public function work_pending(): bool {
		$run = null === $this->runs ? null : $this->runs->active();
		return null !== $run && 'paused' !== $run['status'];
	}

	/**
	 * Module events overdue by more than 15 min.
	 *
	 * @param int $now Now.
	 * @return int
	 */
	public static function overdue( int $now ): int {
		$n = 0;
		foreach ( array( CronQueue::DAILY, CronQueue::TICK, CronQueue::DIRTY ) as $hook ) {
			foreach ( CronQueue::events( $hook ) as $e ) {
				if ( $e[0] < $now - self::STALE_AFTER ) {
					++$n;
				}
			}
		}
		return $n;
	}

	/**
	 * Stale.
	 *
	 * @param int|null $now Unix time.
	 * @return bool
	 */
	public function stale( ?int $now = null ): bool {
		$now  = null === $now ? (int) call_user_func( $this->now ) : $now;
		$last = Runner_State::ts( 'last_tick_gmt' );
		$idle = 0 === $last || $now - $last > self::STALE_AFTER;
		if ( self::overdue( $now ) > 0 ) {
			return true;
		}
		if ( ! $this->work_pending() ) {
			return false;
		}
		return $idle;
	}

	/**
	 * Status for CLI and health.
	 *
	 * @return array
	 */
	public function status(): array {
		$now   = (int) call_user_func( $this->now );
		$state = Runner_State::get();
		$next  = wp_next_scheduled( CronQueue::DAILY );
		return array(
			'next_daily'        => false === $next ? '' : gmdate( 'Y-m-d H:i:s', (int) $next ),
			'daily_events'      => count( CronQueue::events( CronQueue::DAILY ) ),
			'last_tick_gmt'     => (string) $state['last_tick_gmt'],
			'last_daily_gmt'    => (string) $state['last_daily_gmt'],
			'disable_wp_cron'   => (bool) call_user_func( $this->disabled ),
			'alternate_wp_cron' => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'overdue_events'    => self::overdue( $now ),
			'stale'             => $this->stale( $now ),
		);
	}
}
