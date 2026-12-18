<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Storage\Repository\LockRepository;

/**
 * Two OS processes race a lock (JOB-130/131; the A-06-14 scenario).
 *
 * @covers-req JOB-130
 * @covers-req JOB-131
 * @covers-req AIP-112
 */
class LockRaceTest extends RealTablesTestCase {

	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'dpwap\\_ai\\_lock\\_race%'" );
		$wpdb->query( 'COMMIT' );
		parent::tear_down();
	}

	/**
	 * Runs two workers that try the same lock at the same moment.
	 *
	 * @param string $name Lock name.
	 * @return string[] Owners ('' = lost).
	 */
	private function race( $name ) {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$env    = array(
			'WP_PHPUNIT__TESTS_CONFIG' => (string) getenv( 'WP_PHPUNIT__TESTS_CONFIG' ),
			'DPWAP_MODE'               => 'lock',
			'DPWAP_LOCK'               => $name,
			'DPWAP_TTL'                => '60',
			'DPWAP_START'              => (string) ( microtime( true ) + 1.5 ),
			'PATH'                     => (string) getenv( 'PATH' ),
		);
		$script = dirname( __DIR__ ) . '/scripts/lock-worker.php';
		$procs  = array();
		$pipes  = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$procs[ $i ] = proc_open( array( PHP_BINARY, $script ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $i ], null, $env );
		}
		$out = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$o = stream_get_contents( $pipes[ $i ][1] );
			$e = stream_get_contents( $pipes[ $i ][2] );
			proc_close( $procs[ $i ] );
			$this->assertSame( '', $e );
			$d = json_decode( trim( $o ), true );
			$this->assertIsArray( $d, $o );
			$out[] = $d['owner'];
		}
		return $out;
	}

	public function test_free_lock_has_exactly_one_owner() {
		$owners = $this->race( 'race_free' );
		$this->assertCount( 1, array_filter( $owners ) );
		$stored = ( new LockRepository() )->read_fresh( Lock::option( 'race_free' ) );
		$this->assertSame( implode( '', $owners ), Lock::owner_of( $stored ) );
	}

	public function test_expired_lock_taken_over_once_and_old_owner_cannot_release_or_heartbeat() {
		global $wpdb;
		$past = new Lock(
			new LockRepository(),
			function () {
				return time() - 3600;
			}
		);
		$old = $past->try_acquire( 'race_expired', 30 );
		$this->assertNotNull( $old );
		$owners = $this->race( 'race_expired' );
		$this->assertCount( 1, array_filter( $owners ), 'exactly one takeover' );
		$winner = implode( '', $owners );
		$live   = new Lock( new LockRepository() );
		$this->assertFalse( $live->release( $old ), 'loser release does not delete the winner lock' );
		$this->assertFalse( $live->heartbeat( $old, 30 ), 'heartbeat after takeover is false' );
		$wpdb->query( 'COMMIT' );
		$this->assertSame( $winner, Lock::owner_of( ( new LockRepository() )->read_fresh( Lock::option( 'race_expired' ) ) ) );
	}
}
