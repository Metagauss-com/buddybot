<?php
/**
 * Health check `loopback`: infers loopback/cron trouble from staleness; makes no HTTP request (A-12-10).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs\Health;

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Jobs\Cron_Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Warn AI-SYS-004 when cron looks stale.
 */
final class Loopback_Check implements Check {

	/**
	 * Cron health.
	 *
	 * @var Cron_Health
	 */
	private Cron_Health $health;

	/**
	 * Constructor.
	 *
	 * @param Cron_Health|null $health Cron health.
	 */
	public function __construct( ?Cron_Health $health = null ) {
		$this->health = null === $health ? new Cron_Health() : $health;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'loopback';
	}

	/**
	 * Runs (no HTTP).
	 *
	 * @return Result
	 */
	public function run(): Result {
		$s = $this->health->status();
		$d = array(
			'disable_wp_cron' => $s['disable_wp_cron'],
			'overdue_events'  => $s['overdue_events'],
			'last_tick_gmt'   => $s['last_tick_gmt'],
		);
		return $s['stale'] ? new Result( 'loopback', 'warn', 'AI-SYS-004', $d ) : new Result( 'loopback', 'ok', '', $d );
	}
}
