<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Licensing\Capability_Registry;
use BuddyBot\Advisor\Licensing\Entitlements;
use BuddyBot\Advisor\Licensing\FreemiusSource;
use BuddyBot\Advisor\Licensing\LimitConfig;
use BuddyBot\Advisor\Licensing\SnapshotStore;
use BuddyBot\Advisor\Tests\Doubles\FakeLicenseClient;
use BuddyBot\Advisor\Tests\Doubles\FakeUsageRepository;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Resolver matrix (AC-11-A re-scoped by D-088: Freemius snapshot x DPWAP_AI_FORCE_PLAN), force plan
 * (LIC-053) and the capability registry seam (LIC-036).
 *
 * @covers-req LIC-050
 * @covers-req LIC-052
 * @covers-req LIC-053
 * @covers-req LIC-055
 * @covers-req LIC-036
 * @covers-req LIC-082
 * @covers-req TST-019
 * @covers-req AC-11-A
 */
class EntitlementsResolverTest extends TestCase {

	const T0 = 1798761600; // 2027-01-01 00:00:00 UTC.

	private $now = self::T0;

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_actions']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_filter_returns'] = array();
		parent::tear_down();
	}

	/**
	 * Builds the snapshot for one Freemius case through the fake client (as WP-20's refresh would).
	 */
	private function seed( string $case ): ?FakeLicenseClient {
		$paid = array(
			'can_use_premium_code' => true,
			'license_id'           => 990002,
		);
		switch ( $case ) {
			case 'none':
				return null;
			case 'free':
				$fake = new FakeLicenseClient( array( 'plan' => 'free' ) );
				break;
			case 'plus':
			case 'pro':
			case 'agency':
				$fake = new FakeLicenseClient( array( 'plan' => $case ) + $paid );
				break;
			case 'trial_pro_active':
			case 'trial_pro_expired':
				$fake = new FakeLicenseClient(
					array(
						'plan'           => 'pro',
						'is_trial'       => true,
						'trial_ends_gmt' => '2027-01-03 00:00:00',
					)
				);
				break;
			case 'paid_without_premium_code':
				$fake = new FakeLicenseClient( array( 'plan' => 'agency' ) + array( 'license_id' => 990003 ) );
				break;
			case 'snapshot_past_grace':
				$fake = new FakeLicenseClient( array( 'plan' => 'pro' ) + $paid );
				break;
			default:
				$this->fail( 'unknown case ' . $case );
		}
		( new FreemiusSource( new SnapshotStore(), $fake, null, null, fn() => self::T0 ) )->refresh();
		return $fake;
	}

	private function ent( ?FakeLicenseClient $client = null, ?callable $force = null, ?NullLogger $log = null, ?Capability_Registry $caps = null ): Entitlements {
		$now   = fn() => $this->now;
		$store = new SnapshotStore();
		$cfg   = new LimitConfig();
		return new Entitlements( $store, $cfg, new FakeUsageRepository(), $caps ?? new Capability_Registry(), array( new FreemiusSource( $store, $client, $cfg, $log, $now ) ), $log, $now, $force ?? fn() => array( null, false ) );
	}

	public function test_matrix() {
		$m = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/licensing/matrix.json' ), true );
		$this->assertCount( 27, $m['cases'] );
		foreach ( $m['cases'] as $row ) {
			$GLOBALS['dpwap_test_options'] = array();
			$this->now                     = self::T0;
			$fake                          = $this->seed( $row['freemius'] );
			$calls                         = null === $fake ? 0 : $fake->calls;
			if ( 'trial_pro_expired' === $row['freemius'] ) {
				$this->now = strtotime( '2027-01-03 00:00:00 UTC' );
			} elseif ( 'snapshot_past_grace' === $row['freemius'] ) {
				$this->now = self::T0 + SnapshotStore::GRACE_SECONDS;
			}
			$force = 'unset' === $row['force'] ? array( null, false ) : array( $row['force_plan'], 'allowed' === $row['force'] );
			$e     = $this->ent( $fake, fn() => $force );
			$label = $row['freemius'] . '/' . $row['force'];
			$this->assertSame( $row['expect_plan'], $e->plan_key(), $label );
			$this->assertSame( $row['expect_source'], $e->source()['type'], $label );
			$e->limit( 'suggestions_per_month' );
			$e->can( 'multi_provider' );
			$e->snapshot();
			$e->usage( 'suggestions' );
			$e->reserve( 'suggestions', 2 );
			$this->assertSame( $calls, null === $fake ? 0 : $fake->calls, $label . ': Entitlements read methods never call the client' );
		}
	}

	public function test_trial_flags_and_labels() {
		$fake = $this->seed( 'trial_pro_active' );
		$e    = $this->ent( $fake );
		$this->assertTrue( $e->is_trial() );
		$this->assertSame( '2027-01-03 00:00:00', $e->trial_ends_gmt() );
		$this->assertSame( 'BuddyBot Pro', $e->plan_label() );
		$this->now = strtotime( '2027-01-03 00:00:00 UTC' );
		$e         = $this->ent( $fake );
		$this->assertFalse( $e->is_trial() );
		$this->assertNull( $e->trial_ends_gmt() );
		$this->assertSame( 'BuddyBot Free', $e->plan_label() );
		foreach ( array( 'plus' => 'BuddyBot Plus', 'agency' => 'BuddyBot Agency' ) as $plan => $label ) {
			$this->assertSame( $label, $this->ent( null, fn() => array( $plan, true ) )->plan_label() );
		}
	}

	public function test_highest_wins_never_summed_and_cached() {
		$this->seed( 'plus' );
		$e = $this->ent();
		$this->assertSame( 'plus', $e->plan_key() );
		$this->assertSame( 50, $e->limit( 'suggestions_per_month' ), 'plus value, not free + plus' );
		// Cached per request: a new snapshot is not seen until reset/refresh.
		$this->seed( 'agency' );
		$this->assertSame( 'plus', $e->plan_key() );
		$e->reset_cache();
		$this->assertSame( 'agency', $e->plan_key() );
	}

	public function test_effective_plan_filter_override() {
		$seen = null;
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_effective_plan'] = function ( $plan, $sources ) use ( &$seen ) {
			$seen = array( $plan, $sources );
			return 'pro';
		};
		$e = $this->ent();
		$this->assertSame( 'pro', $e->plan_key() );
		$this->assertSame( 'filtered', $e->source()['detail'] );
		$this->assertSame( 'free', $seen[0] );
		$this->assertSame( 'freemius', $seen[1][0]['source'] );
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_effective_plan'] = 'enterprise';
		$this->assertSame( 'free', $this->ent()->plan_key(), 'unknown keys ignored' );
	}

	public function test_plan_changed_fires_once_on_change() {
		$fake = new FakeLicenseClient(
			array(
				'plan'                 => 'pro',
				'can_use_premium_code' => true,
			)
		);
		$e    = $this->ent( $fake );
		$this->assertSame( 'free', $e->plan_key() );
		$e->refresh();
		$this->assertSame( 'pro', $e->plan_key() );
		$e->refresh();
		$changed = array_values( array_filter( $GLOBALS['dpwap_test_actions'], fn( $a ) => 'dpwap_ai_plan_changed' === $a[0] ) );
		$this->assertSame( array( array( 'dpwap_ai_plan_changed', 'free', 'pro' ) ), $changed );
		// A failing client never throws and keeps the plan.
		$fake->mode = 'throw';
		$e->refresh();
		$this->assertSame( 'pro', $e->plan_key() );
	}

	public function test_force_plan_rules() {
		$log = new NullLogger();
		$e   = $this->ent( null, fn() => array( 'agency', true ), $log );
		$this->assertSame( 'agency', $e->plan_key() );
		$this->assertSame( array( 'type' => 'forced', 'detail' => 'DPWAP_AI_FORCE_PLAN' ), $e->source() );
		$this->assertSame( array(), $log->lines );

		$e = $this->ent( null, fn() => array( 'agency', false ), $log );
		$this->assertSame( 'free', $e->plan_key() );
		$e->reset_cache();
		$e->plan_key();
		$e->refresh();
		$this->assertCount( 1, $log->lines, 'one warning per request' );
		$this->assertSame( 'warning', $log->lines[0][0] );

		$log = new NullLogger();
		$this->assertSame( 'free', $this->ent( null, fn() => array( 'enterprise', true ), $log )->plan_key() );
		$this->assertCount( 1, $log->lines );
	}

	public function test_force_reader_default_ignores_undefined_constant() {
		$store = new SnapshotStore();
		$e     = new Entitlements( $store, new LimitConfig(), new FakeUsageRepository(), new Capability_Registry(), array() );
		$this->assertSame( 'free', $e->plan_key() );
		$this->assertSame( 'default', $e->source()['type'] );
	}

	public function test_can_and_capability_registry() {
		$caps = new Capability_Registry();
		$free = $this->ent( null, null, null, $caps );
		$boots = array_values( array_filter( $GLOBALS['dpwap_test_actions'], fn( $a ) => 'dpwap_ai_register_capabilities' === $a[0] ) );
		$this->assertCount( 1, $boots );
		$caps->boot();
		$boots = array_values( array_filter( $GLOBALS['dpwap_test_actions'], fn( $a ) => 'dpwap_ai_register_capabilities' === $a[0] ) );
		$this->assertCount( 1, $boots, 'boot fires once' );
		$this->assertSame( array(), $caps->ids(), 'nothing registered by default' );

		$this->assertTrue( $free->can( 'detector.striking_distance' ) );
		$this->assertTrue( $free->can( 'detector.download_demand' ) );
		$this->assertTrue( $free->can( 'impact_estimates' ) );
		$this->assertFalse( $free->can( 'detector.content_decay' ) );
		$this->assertFalse( $free->can( 'multi_provider' ) );
		$this->assertFalse( $free->can( 'no_such_feature' ) );
		$this->assertSame( 'basic', $free->limit( 'impact_estimates' ) );
		$this->assertFalse( $free->limit( 'no_such_key' ) );

		$pro = $this->ent( null, fn() => array( 'pro', true ), null, $caps );
		$this->assertFalse( $pro->can( 'multi_provider' ), 'flag ahead of code is harmless' );
		$this->assertFalse( $pro->can( 'detector.content_decay' ) );
		$caps->register( 'multi_provider', fn() => new \stdClass() );
		$caps->register( 'detector.content_decay', fn() => new \stdClass() );
		$this->assertTrue( $pro->can( 'multi_provider' ) );
		$this->assertTrue( $pro->can( 'detector.content_decay' ) );
		$this->assertInstanceOf( \stdClass::class, $caps->get( 'multi_provider' ) );
		$this->assertSame( $caps->get( 'multi_provider' ), $caps->get( 'multi_provider' ) );
		$this->assertNull( $caps->get( 'white_label' ) );
		$this->assertFalse( $free->can( 'multi_provider' ), 'registered but not flagged on free' );
		$plus = $this->ent( null, fn() => array( 'plus', true ), null, $caps );
		$this->assertTrue( $plus->can( 'detector.content_decay' ) );
		$this->assertFalse( $plus->can( 'detector.cannibalisation' ) );
		$this->assertFalse( $pro->can( 'white_label' ) );
	}

	public function test_snapshot_has_no_secrets() {
		$this->seed( 'pro' );
		$s = $this->ent()->snapshot();
		foreach ( array( 'plan', 'label', 'source', 'is_trial', 'trial_ends_gmt', 'refresh_due', 'in_grace', 'limits', 'usage' ) as $k ) {
			$this->assertArrayHasKey( $k, $s );
		}
		$this->assertSame( array( 'suggestions', 'new_posts', 'runs' ), array_keys( $s['usage'] ) );
		$this->assertFalse( $s['refresh_due'] );
		$this->assertTrue( $s['in_grace'] );
		$flat = wp_json_encode( $s );
		$this->assertStringNotContainsString( '990002', $flat );
		$this->assertStringNotContainsString( sha1( '990002' ), $flat );
		$this->assertStringNotContainsString( 'license', $flat );
	}
}
