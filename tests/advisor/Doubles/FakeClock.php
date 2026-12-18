<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Support\Clock;

/**
 * Fake clock for runner tests (dev only): one source for the int `now` seam, the float
 * `clock_seconds` seam and Support\Clock::freeze(). Nothing sleeps; tests call advance().
 */
class FakeClock {

	/** @var float */
	public $t;

	public function __construct( $start = 1800000000.0 ) {
		$this->t = (float) $start;
		Clock::freeze( (int) $this->t );
	}

	public function now() {
		return (int) floor( $this->t );
	}

	public function seconds() {
		return $this->t;
	}

	public function advance( $s ) {
		$this->t += (float) $s;
		Clock::freeze( (int) floor( $this->t ) );
	}

	public function now_fn() {
		return array( $this, 'now' );
	}

	public function seconds_fn() {
		return array( $this, 'seconds' );
	}

	public function sleeper() {
		return function ( $us ) {
			$this->advance( $us / 1000000 );
		};
	}
}
