<?php
/**
 * WP-Cron handlers and scheduling upkeep (SRS 08 JOB-010, JOB-024, JOB-160..162; A-12-6).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Triggers\Dispatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registering is cheap: nothing is constructed until an event fires. With the module off the
 * Bootstrap never loads, so leftover events fire as no-ops (A-12-6).
 */
final class Cron {

	public const MODES = array( 'cron', 'admin', 'both' );

	/**
	 * Adds the three handlers (bbai_notify_digest belongs to WP-17).
	 *
	 * @return void
	 */
	public static function register_handlers(): void {
		add_action( CronQueue::TICK, array( self::class, 'on_tick' ), 10, 2 );
		add_action( CronQueue::DAILY, array( self::class, 'on_daily' ) );
		add_action( CronQueue::DIRTY, array( self::class, 'on_dirty' ) );
	}

	/**
	 * Runner mode (filter bbai_runner_mode): cron|admin|both; admin disables the cron side.
	 *
	 * @return string
	 */
	public static function mode(): string {
		$m = (string) apply_filters( 'bbai_runner_mode', 'both' );
		return in_array( $m, self::MODES, true ) ? $m : 'both';
	}

	/**
	 * One slice.
	 *
	 * @param mixed $run_id   Run id (unused: the runner takes the active run).
	 * @param mixed $slice_no Slice number.
	 * @return void
	 */
	public static function on_tick( $run_id = 0, $slice_no = 0 ): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		unset( $run_id, $slice_no );
		if ( 'admin' === self::mode() ) {
			return;
		}
		$r = self::service( 'runner' );
		if ( $r instanceof Runner ) {
			$r->tick( 'cron' );
		}
	}

	/**
	 * Daily dispatcher.
	 *
	 * @return void
	 */
	public static function on_daily(): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::ensure_scheduled();
		if ( 'admin' === self::mode() ) {
			return;
		}
		$d = self::service( 'daily' );
		if ( $d instanceof Daily_Dispatcher ) {
			$d->run();
		}
	}

	/**
	 * Dirty processor seam (bbai_dirty_processor; none until WP-13).
	 *
	 * @return void
	 */
	public static function on_dirty(): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		$p = apply_filters( 'bbai_dirty_processor', null );
		if ( is_callable( $p ) ) {
			call_user_func( $p, 5.0 );
		}
	}

	/**
	 * Exactly one bbai_daily (admin, cron and CLI only).
	 *
	 * @return bool
	 */
	public static function ensure_scheduled(): bool {
		if ( ! in_array( Bootstrap::context(), array( 'admin', 'cron', 'cli' ), true ) && ! wp_doing_cron() ) {
			return false;
		}
		$q = self::service( 'jobs.queue' );
		return $q instanceof CronQueue && $q->ensure_daily();
	}

	/**
	 * Clears ticks and the dirty event; the daily event stays.
	 *
	 * @return int
	 */
	public static function unschedule_work(): int {
		$q = self::service( 'jobs.queue' );
		return $q instanceof CronQueue ? $q->clear_work() : 0;
	}

	/**
	 * Admin upkeep (admin_init): restore the daily event; consent revoked -> work cleared and
	 * the active run paused consent_revoked; cadence off -> work events cleared when idle.
	 *
	 * @return void
	 */
	public static function admin_upkeep(): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		self::ensure_scheduled();
		if ( ! ConsentGate::is_valid() ) {
			self::unschedule_work();
			$runs = self::service( 'repo.runs' );
			$run  = null === $runs ? null : $runs->active();
			$r    = self::service( 'runner' );
			if ( null !== $run && 'refresh' !== $run['mode'] && $r instanceof Runner ) {
				$r->pause( (int) $run['id'], 'consent_revoked' );
			}
			return;
		}
		if ( 'off' === Dispatcher::schedule()['cadence'] ) {
			$runs = self::service( 'repo.runs' );
			if ( null !== $runs && null === $runs->active() ) {
				self::unschedule_work();
			}
		}
	}

	/**
	 * Container service or null.
	 *
	 * @param string $id Id.
	 * @return mixed
	 */
	private static function service( string $id ) {
		$c = Bootstrap::container();
		return null !== $c && $c->has( $id ) ? $c->get( $id ) : null;
	}
}
