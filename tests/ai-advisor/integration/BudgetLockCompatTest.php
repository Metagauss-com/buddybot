<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Providers\Budget_Lock;
use BuddyBot\Advisor\Storage\Repository\LockRepository;

/**
 * Budget_Lock public API unchanged on the CAS lock (A-06-14, A-12-3).
 *
 * @covers-req AIP-112
 * @covers-req JOB-131
 */
class BudgetLockCompatTest extends RealTablesTestCase {

	public function test_name_and_constants_unchanged() {
		$this->assertSame( 'dpwap_ai_lock_budget_12', Budget_Lock::name( 12 ) );
		$this->assertSame( array( 30, 10, 3000, 50 ), array( Budget_Lock::TTL, Budget_Lock::GRACE, Budget_Lock::WAIT_MS, Budget_Lock::STEP_MS ) );
	}

	public function test_value_is_json_and_release_by_owner_only() {
		$a     = new Budget_Lock();
		$owner = $a->try_acquire( 12 );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $owner );
		$raw = ( new LockRepository() )->read_fresh( Budget_Lock::name( 12 ) );
		$this->assertSame( $owner, Lock::owner_of( $raw ) );
		$b = new Budget_Lock();
		$b->release( 12, 'nope' );
		$this->assertNotNull( ( new LockRepository() )->read_fresh( Budget_Lock::name( 12 ) ) );
		$b->release( 12, $owner );
		$this->assertNull( ( new LockRepository() )->read_fresh( Budget_Lock::name( 12 ) ), 'other object with the right owner releases' );
	}

	public function test_contention_waits_through_sleeper() {
		$slept = 0;
		( new Budget_Lock() )->acquire( 13 );
		$b = new Budget_Lock(
			function ( $us ) use ( &$slept ) {
				$slept += $us;
			}
		);
		$this->assertNull( $b->acquire( 13 ) );
		$this->assertSame( Budget_Lock::WAIT_MS * 1000, $slept );
	}

	public function test_old_array_value_replaced() {
		add_option( Budget_Lock::name( 14 ), array( 'owner' => 'abcdef0123456789', 'expires' => time() + 999 ), '', 'no' );
		$this->assertNotNull( ( new Budget_Lock() )->try_acquire( 14 ) );
	}
}
