<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AdminTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeLicenseClient.php';

use BuddyBot\Advisor\Admin\Assets;
use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Licensing\Capability_Registry;
use BuddyBot\Advisor\Licensing\Entitlements;
use BuddyBot\Advisor\Licensing\FreemiusSource;
use BuddyBot\Advisor\Licensing\LimitConfig;
use BuddyBot\Advisor\Licensing\SnapshotStore;
use BuddyBot\Advisor\Licensing\UsageRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Tests\Doubles\FakeLicenseClient;

/**
 * D-127: boot features carry the two premium detector keys, resolved per plan by the entitlements
 * resolver (free, plus, pro, agency).
 *
 * @covers-req UIX-023
 */
class AdminBootFeaturesTest extends AdminTestCase {

	public function tear_down() {
		delete_option( 'bbai_plan_snapshot' );
		remove_all_actions( 'bbai_register_capabilities' );
		Bootstrap::container()->set( 'entitlements', fn( $c ) => new Entitlements( $c->get( 'plan.snapshot' ), $c->get( 'plans' ), $c->get( 'usage' ), $c->get( 'capabilities.registry' ), array( new FreemiusSource( $c->get( 'plan.snapshot' ), $c->get( 'license.client' ), $c->get( 'plans' ), $c->get( 'logger' ) ) ), $c->get( 'logger' ) ) );
		parent::tear_down();
	}

	/**
	 * Premium detector code present (the premium build registers its detectors; WP-20).
	 */
	private function premium_detectors(): void {
		add_action(
			'bbai_register_capabilities',
			function ( $reg ) {
				$reg->register( 'detector.content_decay', fn() => null );
				$reg->register( 'detector.cannibalisation', fn() => null );
			}
		);
	}

	private function boot_for( string $plan ): array {
		$client = new FakeLicenseClient(
			array(
				'plan'                 => $plan,
				'can_use_premium_code' => 'free' !== $plan,
				'license_id'           => 'free' === $plan ? 0 : 990010,
			)
		);
		$store  = new SnapshotStore();
		$cfg    = new LimitConfig();
		if ( 'free' !== $plan ) {
			$this->assertIsArray( ( new FreemiusSource( $store, $client, $cfg ) )->refresh() );
		}
		Bootstrap::container()->set(
			'entitlements',
			fn() => new Entitlements( $store, $cfg, new UsageRepository( new SuggestionRepository(), new RunRepository() ), new Capability_Registry(), array( new FreemiusSource( $store, $client, $cfg ) ), null, null, fn() => array( null, false ) )
		);
		$ent = Bootstrap::container()->get( 'entitlements' );
		$this->assertSame( $plan, $ent->plan_key() );
		wp_set_current_user( $this->admin );
		$boot = Assets::boot( 'overview' );
		foreach ( Assets::FEATURES as $f ) {
			$this->assertSame( (bool) $ent->can( $f ), $boot['features'][ $f ], $plan . ' ' . $f );
		}
		return $boot['features'];
	}

	public function test_paid_plan_without_premium_code_stays_gated() {
		$f = $this->boot_for( 'pro' );
		$this->assertFalse( $f['detector.content_decay'] );
		$this->assertFalse( $f['detector.cannibalisation'] );
	}

	public function test_free() {
		$this->premium_detectors();
		$f = $this->boot_for( 'free' );
		$this->assertFalse( $f['detector.content_decay'] );
		$this->assertFalse( $f['detector.cannibalisation'] );
	}

	public function test_plus() {
		$this->premium_detectors();
		$f = $this->boot_for( 'plus' );
		$this->assertTrue( $f['detector.content_decay'] );
		$this->assertFalse( $f['detector.cannibalisation'] );
	}

	public function test_pro() {
		$this->premium_detectors();
		$f = $this->boot_for( 'pro' );
		$this->assertTrue( $f['detector.content_decay'] );
		$this->assertTrue( $f['detector.cannibalisation'] );
	}

	public function test_agency() {
		$this->premium_detectors();
		$f = $this->boot_for( 'agency' );
		$this->assertTrue( $f['detector.content_decay'] );
		$this->assertTrue( $f['detector.cannibalisation'] );
	}
}
