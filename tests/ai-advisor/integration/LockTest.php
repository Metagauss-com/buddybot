<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Storage\Repository\LockRepository;

/**
 * CAS option locks (JOB-130..133, A-06-14).
 *
 * @covers-req JOB-130
 * @covers-req JOB-131
 * @covers-req JOB-132
 * @covers-req JOB-133
 */
class LockTest extends RealTablesTestCase {

	/** @var int */
	private $now = 1800000000;

	private function lock() {
		return new Lock(
			new LockRepository(),
			function () {
				return $this->now;
			},
			function () {}
		);
	}

	private function raw( $name ) {
		return ( new LockRepository() )->read_fresh( Lock::option( $name ) );
	}

	public function test_acquire_release_and_value_shape() {
		$l = $this->lock();
		$h = $l->try_acquire( 'runner', 80 );
		$this->assertNotNull( $h );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $h->owner() );
		$this->assertSame( $this->now + 80, $h->expires() );
		$v = json_decode( $this->raw( 'runner' ), true );
		$this->assertSame( array( 'owner', 'expires', 'pid', 'host' ), array_keys( $v ) );
		$this->assertNull( $l->try_acquire( 'runner', 80 ), 'held' );
		$this->assertTrue( $l->release( $h ) );
		$this->assertNull( $this->raw( 'runner' ) );
		$this->assertFalse( $l->release( $h ), 'second release is a no-op' );
	}

	public function test_autoload_no_and_no_transient() {
		global $wpdb;
		$this->lock()->try_acquire( 'prune', 30 );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Lock::option( 'prune' ) ) );
		$this->assertContains( $row->autoload, array( 'no', 'off' ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_dpwap\\_ai\\_lock%'" ) );
	}

	public function test_bad_name_refused() {
		$this->assertNull( $this->lock()->try_acquire( 'Bad-Name', 30 ) );
		$this->assertNull( $this->lock()->try_acquire( str_repeat( 'a', 41 ), 30 ) );
	}

	public function test_non_owner_release_is_noop() {
		$l     = $this->lock();
		$h     = $l->try_acquire( 'migrate', 30 );
		$other = new \BuddyBot\Advisor\Jobs\Lock_Handle( 'migrate', str_repeat( 'a', 32 ), '{"owner":"x"}', 0 );
		$this->assertFalse( $l->release( $other ) );
		$this->assertNotNull( $this->raw( 'migrate' ) );
		$this->assertTrue( $l->release( $h ) );
	}

	public function test_expired_lock_taken_over_only_after_grace() {
		$l = $this->lock();
		$a = $l->try_acquire( 'google_refresh', 30 );
		$this->now += 30 + Lock::GRACE;
		$this->assertNull( $l->try_acquire( 'google_refresh', 30 ), 'within grace' );
		$this->now += 1;
		$b = $l->try_acquire( 'google_refresh', 30 );
		$this->assertNotNull( $b );
		$this->assertFalse( $l->release( $a ), 'old owner cannot release the new lock' );
		$this->assertFalse( $l->heartbeat( $a, 30 ), 'old owner heartbeat fails' );
		$this->assertSame( $b->owner(), Lock::owner_of( $this->raw( 'google_refresh' ) ) );
	}

	public function test_heartbeat_extends() {
		$l = $this->lock();
		$h = $l->try_acquire( 'runner', 30 );
		$this->now += 20;
		$h2 = $l->extend( $h, 30 );
		$this->assertNotNull( $h2 );
		$this->assertSame( $this->now + 30, $h2->expires() );
		$this->now += 35;
		$this->assertNull( $l->try_acquire( 'runner', 30 ), 'extended lease still held' );
		$this->assertTrue( $l->release( $h2 ) );
	}

	public function test_old_array_format_counts_as_expired() {
		add_option( Lock::option( 'budget_7' ), array( 'owner' => 'abcd', 'expires' => $this->now + 999 ), '', 'no' );
		$l = $this->lock();
		$this->assertSame( array( 'owner' => '', 'expires' => 0, 'pid' => 0, 'host' => '', 'expired' => true ), $l->holder( 'budget_7' ) );
		$this->assertNotNull( $l->try_acquire( 'budget_7', 30 ) );
	}

	public function test_object_cache_bypass() {
		$l = $this->lock();
		wp_cache_set( Lock::option( 'runner' ), 'stale', 'options' );
		$notoptions = array( Lock::option( 'prune' ) => true );
		wp_cache_set( 'notoptions', $notoptions, 'options' );
		$this->assertNotNull( $l->try_acquire( 'runner', 30 ), 'stale cache does not block the DB insert' );
		$h = $l->try_acquire( 'prune', 30 );
		$this->assertNotNull( $h );
		$this->assertIsString( get_option( Lock::option( 'prune' ) ), 'notoptions entry dropped' );
	}

	public function test_reap_and_list() {
		$l = $this->lock();
		$l->try_acquire( 'runner', 5 );
		$l->try_acquire( 'prune', 500 );
		$this->assertCount( 2, ( new LockRepository() )->list_prefixed( 'dpwap_ai_lock_' ) );
		$this->now += 5 + Lock::GRACE + 1;
		$this->assertTrue( $l->reap( 'runner' ) );
		$this->assertFalse( $l->reap( 'prune' ) );
		$this->assertCount( 1, ( new LockRepository() )->list_prefixed( 'dpwap_ai_lock_' ) );
	}
}
