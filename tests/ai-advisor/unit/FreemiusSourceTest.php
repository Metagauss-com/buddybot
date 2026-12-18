<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Licensing\FreemiusSource;
use BuddyBot\Advisor\Licensing\SnapshotStore;
use BuddyBot\Advisor\Tests\Doubles\FakeLicenseClient;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * SnapshotStore and FreemiusSource over the fake licence client (AC-11-C part).
 *
 * @covers-req LIC-035
 * @covers-req LIC-039
 * @covers-req LIC-043
 * @covers-req LIC-044
 * @covers-req LIC-051
 * @covers-req AC-11-C
 */
class FreemiusSourceTest extends TestCase {

	const T0 = 1798761600; // 2027-01-01 00:00:00 UTC.

	private $now = self::T0;

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']       = array();
		$GLOBALS['dpwap_test_option_writes'] = array();
	}

	private function source( ?FakeLicenseClient $client, ?NullLogger $log = null ): FreemiusSource {
		return new FreemiusSource( new SnapshotStore(), $client, null, $log, fn() => $this->now );
	}

	private function paid( string $plan, array $extra = array() ): FakeLicenseClient {
		return new FakeLicenseClient(
			$extra + array(
				'plan'                 => $plan,
				'can_use_premium_code' => true,
				'license_id'           => 990001,
				'sites_allowed'        => 5,
			)
		);
	}

	public function test_store_defaults_and_known_keys_only() {
		$store = new SnapshotStore();
		$this->assertSame( SnapshotStore::defaults(), $store->get() );
		$store->put(
			array(
				'plan'         => 'pro',
				'source'       => 'freemius',
				'license_hash' => 'not-a-hash',
				'license_key'  => 'sk_live_should_never_be_kept',
				'license_id'   => 123,
				'bridge'       => array( 'edd' => 'plus' ),
				'resolved_gmt' => '2027-01-01 00:00:00',
			)
		);
		$s = $store->get();
		$this->assertSame( array_keys( SnapshotStore::defaults() ), array_keys( $s ) );
		$this->assertSame( '', $s['license_hash'] );
		$this->assertSame( array(), $s['bridge'] );
		$write = end( $GLOBALS['dpwap_test_option_writes'] );
		$this->assertSame( 'dpwap_ai_plan_snapshot', $write[0] );
		$this->assertFalse( $write[2] );
		$this->assertStringNotContainsString( 'sk_live', serialize( $GLOBALS['dpwap_test_options'] ) );
		$store->clear();
		$this->assertSame( SnapshotStore::defaults(), $store->get() );
	}

	public function test_fresh_stale_grace_boundaries() {
		$store = new SnapshotStore();
		$store->put(
			array(
				'plan'            => 'pro',
				'source'          => 'freemius',
				'resolved_gmt'    => gmdate( 'Y-m-d H:i:s', self::T0 ),
				'grace_until_gmt' => gmdate( 'Y-m-d H:i:s', self::T0 + SnapshotStore::GRACE_SECONDS ),
			)
		);
		$this->assertTrue( $store->is_fresh( self::T0 + SnapshotStore::TTL_SECONDS - 1 ) );
		$this->assertFalse( $store->is_fresh( self::T0 + SnapshotStore::TTL_SECONDS ) );
		$this->assertTrue( $store->in_grace( self::T0 + SnapshotStore::GRACE_SECONDS - 1 ) );
		$this->assertFalse( $store->in_grace( self::T0 + SnapshotStore::GRACE_SECONDS ) );
		$this->assertSame( 43200, SnapshotStore::TTL_SECONDS );
		$this->assertSame( 604800, SnapshotStore::GRACE_SECONDS );
	}

	public function test_refresh_maps_plan_names_and_hashes_licence() {
		foreach ( array( 'plus' => 'plus', 'pro' => 'pro', 'agency' => 'agency', 'BuddyBot Pro' => 'pro', 'buddybot-agency' => 'agency', 'free' => 'free' ) as $name => $key ) {
			$fake = $this->paid( $name );
			$snap = $this->source( $fake )->refresh();
			$this->assertIsArray( $snap, $name );
			$this->assertSame( $key, $snap['plan'], $name );
			$this->assertSame( 'freemius', $snap['source'] );
			$this->assertSame( sha1( '990001' ), $snap['license_hash'] );
			$this->assertSame( 5, $snap['sites_allowed'] );
			$this->assertSame( '2027-01-08 00:00:00', $snap['grace_until_gmt'] );
			$this->assertStringNotContainsString( '990001', serialize( $GLOBALS['dpwap_test_options'] ) );
		}
	}

	public function test_unknown_plan_name_is_free_with_warning() {
		$log  = new NullLogger();
		$snap = $this->source( $this->paid( 'enterprise' ), $log )->refresh();
		$this->assertSame( 'free', $snap['plan'] );
		$this->assertSame( 'warning', $log->lines[0][0] );
	}

	public function test_paid_plan_without_premium_code_is_free() {
		$snap = $this->source( $this->paid( 'pro', array( 'can_use_premium_code' => false ) ) )->refresh();
		$this->assertSame( 'free', $snap['plan'] );
		$r = $this->source( null )->resolve();
		$this->assertSame( 'free', $r['plan'] );
	}

	public function test_trial_active_then_expired_at_read_time() {
		$fake = new FakeLicenseClient(
			array(
				'plan'           => 'pro',
				'is_trial'       => true,
				'trial_ends_gmt' => '2027-01-05 00:00:00',
			)
		);
		$src  = $this->source( $fake );
		$snap = $src->refresh();
		$this->assertSame( 'pro', $snap['plan'] );
		$this->assertTrue( $snap['is_trial'] );
		$r = $src->resolve();
		$this->assertTrue( $r['valid'] );
		$this->assertTrue( $r['is_trial'] );
		$this->assertSame( '2027-01-05 00:00:00', $r['trial_ends_gmt'] );
		$this->now = strtotime( '2027-01-05 00:00:00 UTC' );
		$r         = $src->resolve();
		$this->assertFalse( $r['valid'] );
		$this->assertSame( 'trial_expired', $r['detail'] );
		// Refresh after expiry with no premium code: free.
		$this->assertSame( 'free', $src->refresh()['plan'] );
	}

	public function test_resolve_reads_snapshot_only_and_grace() {
		$fake = $this->paid( 'agency' );
		$src  = $this->source( $fake );
		$this->assertSame( 'no_snapshot', $src->resolve()['detail'] );
		$src->refresh();
		$calls = $fake->calls;
		$r     = $src->resolve();
		$this->assertSame( $calls, $fake->calls, 'resolve() never calls the client' );
		$this->assertSame( array( 'agency', true, 'fresh' ), array( $r['plan'], $r['valid'], $r['detail'] ) );
		$this->now = self::T0 + SnapshotStore::TTL_SECONDS;
		$this->assertSame( 'stale', $src->resolve()['detail'] );
		$this->now = self::T0 + SnapshotStore::GRACE_SECONDS;
		$r         = $src->resolve();
		$this->assertSame( array( 'free', false, 'past_grace' ), array( $r['plan'], $r['valid'], $r['detail'] ) );
	}

	public function test_client_throws_keeps_last_snapshot_and_logs_lic_002() {
		$this->source( $this->paid( 'pro' ) )->refresh();
		$before = $GLOBALS['dpwap_test_options']['dpwap_ai_plan_snapshot'];
		$log    = new NullLogger();
		$res    = $this->source( new FakeLicenseClient( array(), 'throw' ), $log )->refresh();
		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'dpwap_ai_license_unavailable', $res->get_error_code() );
		$this->assertSame( $before, $GLOBALS['dpwap_test_options']['dpwap_ai_plan_snapshot'] );
		$this->assertSame( 'warning', $log->lines[0][0] );
		$this->assertSame( 'AI-LIC-002', $log->lines[0][2]['code'] );
	}

	public function test_null_or_unavailable_client_leaves_snapshot_untouched() {
		$res = $this->source( null )->refresh();
		$this->assertSame( 'dpwap_ai_license_unavailable', $res->get_error_code() );
		$this->assertArrayNotHasKey( 'dpwap_ai_plan_snapshot', $GLOBALS['dpwap_test_options'] );
		$res = $this->source( new FakeLicenseClient( array( 'available' => false ) ) )->refresh();
		$this->assertSame( 'dpwap_ai_license_unavailable', $res->get_error_code() );
		$this->assertArrayNotHasKey( 'dpwap_ai_plan_snapshot', $GLOBALS['dpwap_test_options'] );
	}

	public function test_not_registered_is_free() {
		$snap = $this->source( $this->paid( 'pro', array( 'registered' => false ) ) )->refresh();
		$this->assertSame( 'free', $snap['plan'] );
		$this->assertSame( '', $snap['license_hash'] );
	}
}
