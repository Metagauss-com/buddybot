<?php
/**
 * Admin piggyback tick (SRS 08 JOB-014, JOB-162; A-12-10): when cron is stale and work is pending,
 * one shutdown tick of 5 s on an admin page load, at most once per 300 s.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Never on AJAX, REST, heartbeat or cron requests. No loopback request.
 */
final class Piggyback {

	public const BUDGET = 5.0;
	public const EVERY  = 300;

	/**
	 * Registers the shutdown tick when the conditions hold.
	 *
	 * @param Cron_Health|null $health Seam.
	 * @param int|null         $now    Seam.
	 * @return bool True when registered.
	 */
	public static function maybe_register( ?Cron_Health $health = null, ?int $now = null ): bool {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return false;
		}
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! is_admin() ) {
			return false;
		}
		if ( ! Capabilities::can( Capabilities::MANAGE ) ) {
			return false;
		}
		$now  = null === $now ? Clock::now() : $now;
		$last = Runner_State::ts( 'last_piggyback_gmt' );
		if ( 0 !== $last && $now - $last < self::EVERY ) {
			return false;
		}
		$health = null === $health ? self::service( 'cron.health' ) : $health;
		if ( ! $health instanceof Cron_Health || ! $health->stale( $now ) || ! $health->work_pending() ) {
			return false;
		}
		Runner_State::update( array( 'last_piggyback_gmt' => gmdate( 'Y-m-d H:i:s', $now ) ) );
		add_action( 'shutdown', array( self::class, 'run' ), 1000 );
		return true;
	}

	/**
	 * Shutdown: finish the response first when possible, then one 5 s tick.
	 *
	 * @return void
	 */
	public static function run(): void {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		$r = self::service( 'runner' );
		if ( $r instanceof Runner ) {
			$r->tick( 'piggyback', self::BUDGET );
		}
	}

	/**
	 * Container service.
	 *
	 * @param string $id Id.
	 * @return mixed
	 */
	private static function service( string $id ) {
		$c = Bootstrap::container();
		return null !== $c && $c->has( $id ) ? $c->get( $id ) : null;
	}
}
