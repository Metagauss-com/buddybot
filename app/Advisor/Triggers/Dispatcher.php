<?php
/**
 * Thin trigger entry points (SRS 08 JOB-001..023).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Triggers;

use BuddyBot\Advisor\Jobs\Daily_Dispatcher;
use BuddyBot\Advisor\Jobs\Run_Factory;
use BuddyBot\Advisor\Providers\Site_Time;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily, scheduled, manual and publish triggers. All run creation goes through Run_Factory.
 */
final class Dispatcher {

	public const CADENCES = array( 'off', 'daily', 'every_3_days', 'weekly', 'biweekly', 'monthly' );

	/**
	 * Run factory.
	 *
	 * @var Run_Factory
	 */
	private Run_Factory $factory;

	/**
	 * Daily dispatcher factory: fn(): Daily_Dispatcher (lazy).
	 *
	 * @var callable|null
	 */
	private $daily;

	/**
	 * Constructor.
	 *
	 * @param Run_Factory   $factory Factory.
	 * @param callable|null $daily   fn(): Daily_Dispatcher.
	 */
	public function __construct( Run_Factory $factory, ?callable $daily = null ) {
		$this->factory = $factory;
		$this->daily   = $daily;
	}

	/**
	 * Runs the daily dispatcher.
	 *
	 * @return array
	 */
	public function daily(): array {
		if ( null === $this->daily ) {
			return array();
		}
		$d = call_user_func( $this->daily );
		return $d instanceof Daily_Dispatcher ? $d->run() : array();
	}

	/**
	 * Schedule settings; a missing cadence means off (A-12-8).
	 *
	 * @return array{cadence:string,weekday:int,hour:int}
	 */
	public static function schedule(): array {
		$s       = Settings::get( 'schedule', array() );
		$s       = is_array( $s ) ? $s : array();
		$cadence = isset( $s['cadence'] ) && in_array( $s['cadence'], self::CADENCES, true ) ? (string) $s['cadence'] : 'off';
		return array(
			'cadence' => $cadence,
			'weekday' => max( 1, min( 7, (int) ( $s['weekday'] ?? 1 ) ) ),
			'hour'    => max( 0, min( 23, (int) ( $s['hour'] ?? 3 ) ) ),
		);
	}

	/**
	 * Cadence key when a scheduled analysis is due, else null. One key per period (JOB-021).
	 *
	 * @param int|null $now Unix time.
	 * @return string|null
	 */
	public static function scheduled_due( ?int $now = null ): ?string {
		$now = null === $now ? Clock::now() : $now;
		$s   = self::schedule();
		$day = (int) Site_Time::format( 'N', $now );
		switch ( $s['cadence'] ) {
			case 'daily':
				return 'schedule:analysis:' . Site_Time::format( 'Y-m-d', $now );
			case 'every_3_days':
				return 'schedule:analysis:d3-' . intdiv( (int) floor( $now / 86400 ), 3 );
			case 'weekly':
				return $day >= $s['weekday'] ? 'schedule:analysis:' . Site_Time::format( 'o-\WW', $now ) : null;
			case 'biweekly':
				$week = (int) Site_Time::format( 'W', $now );
				return ( 0 === $week % 2 && $day >= $s['weekday'] ) ? 'schedule:analysis:' . Site_Time::format( 'o-\WW', $now ) : null;
			case 'monthly':
				return 'schedule:analysis:' . Site_Time::format( 'Y-m', $now );
			default:
				return null;
		}
	}

	/**
	 * Manual run (REST, WP-17).
	 *
	 * @param array $request mode, scope.
	 * @return array|\WP_Error
	 */
	public function manual( array $request ) {
		$mode = isset( $request['mode'] ) ? (string) $request['mode'] : 'analysis';
		return $this->factory->create( 'manual', $mode, isset( $request['scope'] ) && is_array( $request['scope'] ) ? $request['scope'] : array() );
	}

	/**
	 * Publish trigger: a single-post run (JOB-041).
	 *
	 * @param int    $post_id Post id.
	 * @param string $reason  Reason.
	 * @return array|\WP_Error
	 */
	public function publish( int $post_id, string $reason ) {
		return $this->factory->create(
			'publish',
			'post',
			array(
				'post_id' => $post_id,
				'reason'  => $reason,
				'key'     => 'publish:' . $post_id . ':' . gmdate( 'Y-m-d', Clock::now() ),
			)
		);
	}
}
