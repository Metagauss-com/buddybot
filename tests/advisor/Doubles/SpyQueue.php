<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Contracts\JobQueue;

/**
 * Records scheduling calls (dev only).
 */
class SpyQueue implements JobQueue {

	public $ticks  = array();
	public $dirty  = array();
	public $daily  = 0;
	public $cancel = array();

	public function schedule_tick( int $run_id, int $slice_no, int $delay = 60 ): bool {
		$this->ticks[] = array( $run_id, $slice_no, $delay );
		return true;
	}

	public function has_pending_tick( int $run_id ): bool {
		foreach ( $this->ticks as $t ) {
			if ( $t[0] === $run_id ) {
				return true;
			}
		}
		return false;
	}

	public function cancel_ticks( int $run_id = 0 ): int {
		$this->cancel[] = $run_id;
		$n              = count( $this->ticks );
		$this->ticks    = array();
		return $n;
	}

	public function schedule_dirty( int $delay ): bool {
		$this->dirty[] = $delay;
		return true;
	}

	public function ensure_daily(): bool {
		++$this->daily;
		return true;
	}

	public function clear_all(): int {
		$this->ticks = array();
		$this->dirty = array();
		return 0;
	}
}
