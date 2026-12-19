<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RealTablesTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeLicenseClient.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeFreemiusSdk.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Licensing\Capability_Registry;
use BuddyBot\Advisor\Licensing\Entitlements;
use BuddyBot\Advisor\Licensing\FreemiusSource;
use BuddyBot\Advisor\Licensing\LimitConfig;
use BuddyBot\Advisor\Licensing\Premium_Gate;
use BuddyBot\Advisor\Licensing\SnapshotStore;
use BuddyBot\Advisor\Licensing\UsageRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Tests\Doubles\FakeFreemiusSdk;
use BuddyBot\Advisor\Tests\Doubles\FakeLicenseClient;

/**
 * Premium fixture trait (WP-20b): the fake SDK says whether the premium code may run, the fake licence
 * client sets the plan, and the container's entitlements resolve both. Nothing touches the network.
 */
trait PremiumFixtures {

	/** @var mixed */
	private $saved_fs;

	protected function premium_set_up(): void {
		require_once dirname( __DIR__, 3 ) . '/app/Advisor/Premium/Loader__premium_only.php'; // Class definitions only; hooks are added by Premium_Gate::load().
		if ( ! function_exists( 'bbai_fs' ) ) {
			require_once dirname( __DIR__, 3 ) . '/app/Advisor/Licensing/Freemius.php';
		}
		global $bbai_fs;
		$this->saved_fs = $bbai_fs;
		$this->unload_premium();
	}

	protected function premium_tear_down(): void {
		global $bbai_fs;
		$this->unload_premium();
		$bbai_fs = $this->saved_fs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test restores the accessor global.
		delete_option( 'bbai_plan_snapshot' );
		Bootstrap::container()->set( 'entitlements', fn( $c ) => new Entitlements( $c->get( 'plan.snapshot' ), $c->get( 'plans' ), $c->get( 'usage' ), $c->get( 'capabilities.registry' ), array( new FreemiusSource( $c->get( 'plan.snapshot' ), $c->get( 'license.client' ), $c->get( 'plans' ), $c->get( 'logger' ) ) ), $c->get( 'logger' ) ) );
		Bootstrap::container()->set( 'capabilities.registry', fn() => new Capability_Registry() );
	}

	/**
	 * Removes every premium hook so the next load starts clean.
	 */
	protected function unload_premium(): void {
		remove_all_actions( 'bbai_register_capabilities' );
		remove_all_filters( 'bbai_provider_router' );
		remove_all_filters( 'bbai_detectors' );
		remove_all_filters( 'bbai_settings_schema_keys' );
		remove_all_actions( 'bbai_notice_created' );
		if ( class_exists( '\BuddyBot\Advisor\Premium\Premium_Loader', false ) ) {
			\BuddyBot\Advisor\Premium\Premium_Loader::reset();
		}
	}

	/**
	 * Premium code allowed (fake SDK state) or absent, through the real Premium_Gate.
	 *
	 * @param bool $code_present Whether the SDK allows the premium code.
	 * @return bool Gate result.
	 */
	protected function load_premium( bool $code_present ): bool {
		global $bbai_fs;
		$bbai_fs = new FakeFreemiusSdk( $code_present ? 'pro' : 'free' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test injects the fake SDK.
		return Premium_Gate::load();
	}

	/**
	 * Entitlements for a plan with a fresh capability registry set in the container.
	 *
	 * @param string $plan Plan key.
	 * @return Entitlements
	 */
	protected function entitle( string $plan ): Entitlements {
		delete_option( 'bbai_plan_snapshot' );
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
		$caps = new Capability_Registry();
		Bootstrap::container()->set( 'capabilities.registry', fn() => $caps );
		$ent = new Entitlements( $store, $cfg, new UsageRepository( new SuggestionRepository(), new RunRepository() ), $caps, array( new FreemiusSource( $store, $client, $cfg ) ), null, null, fn() => array( null, false ) );
		Bootstrap::container()->set( 'entitlements', fn() => $ent );
		$this->assertSame( $plan, $ent->plan_key() );
		return $ent;
	}
}

/**
 * Premium fixtures on the real tables.
 */
abstract class PremiumTestCase extends RealTablesTestCase {

	use PremiumFixtures;

	public function set_up() {
		parent::set_up();
		$this->premium_set_up();
	}

	public function tear_down() {
		$this->premium_tear_down();
		parent::tear_down();
	}
}
