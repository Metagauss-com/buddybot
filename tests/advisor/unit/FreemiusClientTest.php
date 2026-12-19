<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Licensing\Capability_Registry;
use BuddyBot\Advisor\Licensing\Entitlements;
use BuddyBot\Advisor\Licensing\FreemiusSdk;
use BuddyBot\Advisor\Licensing\FreemiusClient;
use BuddyBot\Advisor\Licensing\FreemiusSource;
use BuddyBot\Advisor\Licensing\LimitConfig;
use BuddyBot\Advisor\Licensing\SnapshotStore;
use BuddyBot\Advisor\Tests\Doubles\FakeFreemiusSdk;
use BuddyBot\Advisor\Tests\Doubles\FakeUsageRepository;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once dirname( __DIR__ ) . '/Doubles/FakeFreemiusSdk.php';

/**
 * FreemiusClient over a fake SDK (WP-20a): state -> LicenseClient answers, the WP-11 resolver
 * matrix through the real client (TST-044), and the throw path (AI-LIC-002 once, snapshot kept).
 *
 * @covers-req LIC-032
 * @covers-req LIC-039
 * @covers-req LIC-043
 * @covers-req TST-044
 * @covers-req AC-11-A
 */
class FreemiusClientTest extends TestCase {

	const T0 = 1798761600; // 2027-01-01 00:00:00 UTC.

	private $now = self::T0;

	protected function set_up() {
		parent::set_up();
		$GLOBALS['bbai_test_options']        = array();
		$GLOBALS['bbai_test_actions']        = array();
		$GLOBALS['bbai_test_filter_returns'] = array();
		FreemiusClient::reset_for_tests();
	}

	private function client( ?FakeFreemiusSdk $sdk, ?NullLogger $log = null ): FreemiusClient {
		return new FreemiusClient( $log, fn() => $sdk );
	}

	public function test_public_key_and_config() {
		$this->assertTrue( FreemiusSdk::has_public_key(), 'owner public key in place' );
		$this->assertSame( 1, preg_match( '/^pk_[A-Za-z0-9]{20,}$/', FreemiusSdk::PUBLIC_KEY ) );
		$cfg = FreemiusSdk::config();
		$this->assertSame( '48886', $cfg['id'] );
		$this->assertSame( 'buddybot-ai-custom-ai-assistant-and-chat-agent', $cfg['slug'] );
		$this->assertSame( 'plugin', $cfg['type'] );
		$this->assertFalse( $cfg['is_premium'] );
		$this->assertSame( 'Premium', $cfg['premium_suffix'] );
		$this->assertTrue( $cfg['has_premium_version'] );
		$this->assertFalse( $cfg['has_addons'] );
		$this->assertTrue( $cfg['has_paid_plans'] );
		$this->assertTrue( $cfg['is_org_compliant'] );
		$this->assertSame( 'bbai', $cfg['menu']['slug'] );
		$this->assertTrue( $cfg['menu']['account'] );
		$this->assertFalse( $cfg['menu']['support'] );
		$this->assertFalse( $cfg['menu']['contact'] );
		$this->assertArrayNotHasKey( 'secret_key', $cfg );
		$this->assertFileExists( FreemiusSdk::sdk_file() );
	}

	public function test_states_map_to_answers() {
		$cases = array(
			// state => [registered, premium code, plan, trial, trial end, licence id, sites].
			'anonymous'                 => array( false, false, '', false, null, null, null ),
			'free'                      => array( true, false, 'free', false, null, null, null ),
			'plus'                      => array( true, true, 'plus', false, null, 990010, 1 ),
			'pro'                       => array( true, true, 'pro', false, null, 990010, 1 ),
			'agency'                    => array( true, true, 'agency', false, null, 990010, 25 ),
			'trial_active'              => array( true, true, 'pro', true, '2027-01-03 00:00:00', null, null ),
			'trial_ended'               => array( true, false, 'free', false, '2027-01-03 00:00:00', null, null ),
			'paid_without_premium_code' => array( true, false, 'agency', false, null, 990010, 1 ),
			'throws'                    => array( false, false, '', false, null, null, null ),
		);
		foreach ( $cases as $state => $want ) {
			$c = $this->client( new FakeFreemiusSdk( $state ), new NullLogger() );
			$this->assertTrue( $c->is_available(), $state );
			$got = array( $c->is_registered(), $c->can_use_premium_code(), $c->plan_name(), $c->is_trial(), $c->trial_ends_gmt(), $c->license_id(), $c->sites_allowed() );
			$this->assertSame( $want, $got, $state );
			$this->assertSame( 'paid_without_premium_code' === $state, $c->premium_missing(), $state . ' premium_missing' );
			$this->assertSame( 'throws' === $state, $c->failed(), $state );
		}
		$none = $this->client( null );
		$this->assertFalse( $none->is_available() );
		$this->assertFalse( $none->is_registered() );
		$this->assertSame( '', $none->plan_name() );
		$this->assertFalse( $none->failed() );
	}

	public function test_throw_logs_once_and_keeps_snapshot_until_grace() {
		$store = new SnapshotStore();
		$this->assertIsArray( ( new FreemiusSource( $store, $this->client( new FakeFreemiusSdk( 'pro' ) ), null, null, fn() => self::T0 ) )->refresh() );
		$this->assertSame( 'pro', $store->get()['plan'] );
		$log = new NullLogger();
		$sdk = new FakeFreemiusSdk( 'throws' );
		$src = new FreemiusSource( $store, $this->client( $sdk, $log ), null, $log, fn() => self::T0 + DAY_IN_SECONDS );
		$this->assertInstanceOf( \WP_Error::class, $src->refresh() );
		$this->assertInstanceOf( \WP_Error::class, ( new FreemiusSource( $store, $this->client( $sdk, $log ), null, $log, fn() => self::T0 + DAY_IN_SECONDS ) )->refresh() );
		$this->assertSame( 'pro', $store->get()['plan'], 'last snapshot kept' );
		$this->assertCount( 1, $log->lines, 'AI-LIC-002 once per request' );
		$this->assertSame( 'AI-LIC-002', $log->lines[0][2]['code'] );
		$this->assertSame( 'warning', $log->lines[0][0] );
		$this->assertSame( 'pro', $src->resolve()['plan'] );
		$late = new FreemiusSource( $store, $this->client( $sdk, $log ), null, $log, fn() => self::T0 + SnapshotStore::GRACE_SECONDS );
		$this->assertSame( 'free', $late->resolve()['plan'], 'past grace: free, never disabled' );
		$this->assertSame( 'past_grace', $late->resolve()['detail'] );
	}

	private function seed( string $case ): ?FakeFreemiusSdk {
		$map = array(
			'none'                      => null,
			'free'                      => 'free',
			'plus'                      => 'plus',
			'pro'                       => 'pro',
			'agency'                    => 'agency',
			'trial_pro_active'          => 'trial_active',
			'trial_pro_expired'         => 'trial_active',
			'paid_without_premium_code' => 'paid_without_premium_code',
			'snapshot_past_grace'       => 'pro',
		);
		$this->assertArrayHasKey( $case, $map );
		if ( null === $map[ $case ] ) {
			return null;
		}
		$sdk = new FakeFreemiusSdk( $map[ $case ] );
		$this->assertIsArray( ( new FreemiusSource( new SnapshotStore(), $this->client( $sdk ), null, null, fn() => self::T0 ) )->refresh(), $case );
		return $sdk;
	}

	public function test_matrix_through_real_client() {
		$m = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/licensing/matrix.json' ), true );
		$this->assertCount( 27, $m['cases'] );
		foreach ( $m['cases'] as $row ) {
			$GLOBALS['bbai_test_options'] = array();
			$this->now                     = self::T0;
			$sdk                           = $this->seed( $row['freemius'] );
			$calls                         = null === $sdk ? 0 : $sdk->calls;
			if ( 'trial_pro_expired' === $row['freemius'] ) {
				$this->now = strtotime( '2027-01-03 00:00:00 UTC' );
			} elseif ( 'snapshot_past_grace' === $row['freemius'] ) {
				$this->now = self::T0 + SnapshotStore::GRACE_SECONDS;
			}
			$force = 'unset' === $row['force'] ? array( null, false ) : array( $row['force_plan'], 'allowed' === $row['force'] );
			$store = new SnapshotStore();
			$cfg   = new LimitConfig();
			$now   = fn() => $this->now;
			$e     = new Entitlements( $store, $cfg, new FakeUsageRepository(), new Capability_Registry(), array( new FreemiusSource( $store, null === $sdk ? null : $this->client( $sdk ), $cfg, null, $now ) ), null, $now, fn() => $force );
			$label = $row['freemius'] . '/' . $row['force'];
			$this->assertSame( $row['expect_plan'], $e->plan_key(), $label );
			$this->assertSame( $row['expect_source'], $e->source()['type'], $label );
			$e->limit( 'suggestions_per_month' );
			$e->snapshot();
			$this->assertSame( $calls, null === $sdk ? 0 : $sdk->calls, $label . ': read paths never call the SDK' );
		}
	}
}
