<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PremiumTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeProvider.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeProviderB.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Multi_Provider_Router;
use BuddyBot\Advisor\Providers\Provider_Registry;
use BuddyBot\Advisor\Providers\Single_Provider_Router;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;
use BuddyBot\Advisor\Tests\Doubles\FakeProviderB;

/**
 * WP-20b: the premium loader and the multi-provider router (feature multi_provider).
 *
 * @covers-req LIC-036
 * @covers-req LIC-037
 * @covers-req AIP-163
 * @covers-req TST-049
 * @covers-req TST-189
 */
class PremiumRouterTest extends PremiumTestCase {

	public function tear_down() {
		remove_all_filters( 'bbai_providers' );
		delete_option( Options::PROVIDER_SETTINGS );
		delete_option( Options::TIER_MODELS );
		parent::tear_down();
	}

	private function registry(): Provider_Registry {
		add_filter(
			'bbai_providers',
			static function () {
				return array(
					'anthropic' => FakeProvider::class,
					'openai'    => FakeProviderB::class,
				);
			}
		);
		return new Provider_Registry(
			new Catalogue(),
			static function ( $class_name, $id ) {
				return FakeProvider::class === $class_name ? new FakeProvider( array(), array( 'id' => $id ) ) : new $class_name();
			}
		);
	}

	public function test_gate_loads_only_with_premium_code() {
		$this->assertFalse( $this->load_premium( false ) );
		$this->assertFalse( has_action( 'bbai_register_capabilities' ) );
		$this->unload_premium();
		$this->assertTrue( $this->load_premium( true ) );
		$this->assertNotFalse( has_action( 'bbai_register_capabilities' ) );
	}

	public function test_gate_without_sdk_loads_nothing() {
		global $bbai_fs;
		$bbai_fs = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test.
		$this->assertFalse( \BuddyBot\Advisor\Licensing\Premium_Gate::load() );
		$this->assertFalse( has_action( 'bbai_register_capabilities' ) );
	}

	public function test_registered_only_with_code_and_plan() {
		$this->load_premium( true );
		foreach ( array(
			'free'   => false,
			'plus'   => false,
			'pro'    => true,
			'agency' => true,
		) as $plan => $on ) {
			$ent = $this->entitle( $plan );
			$this->assertTrue( Bootstrap::container()->get( 'capabilities.registry' )->has( 'multi_provider' ) || ! $ent->can( 'multi_provider' ), $plan );
			$this->assertSame( $on, $ent->can( 'multi_provider' ), 'plan ' . $plan );
		}
	}

	public function test_paid_plan_without_code_stays_gated() {
		$this->load_premium( false );
		$ent = $this->entitle( 'pro' );
		$this->assertFalse( Bootstrap::container()->get( 'capabilities.registry' )->has( 'multi_provider' ) && $ent->can( 'multi_provider' ) );
		$this->assertFalse( $ent->can( 'multi_provider' ) );
		$this->assertInstanceOf( Single_Provider_Router::class, Single_Provider_Router::resolve( $this->registry() ) );
	}

	public function test_free_plan_with_code_keeps_single_router() {
		$this->load_premium( true );
		$this->entitle( 'free' );
		$this->assertInstanceOf( Single_Provider_Router::class, Single_Provider_Router::resolve( $this->registry() ) );
	}

	public function test_routing_table_cheap_for_triage_strong_for_writing() {
		$this->load_premium( true );
		$this->entitle( 'pro' );
		update_option( Options::PROVIDER_SETTINGS, array( 'active' => 'openai' ) );
		update_option(
			Options::TIER_MODELS,
			array(
				'anthropic' => array(
					'triage'   => 'claude-haiku-5-5',
					'analysis' => 'claude-opus-5-5',
					'draft'    => 'claude-opus-5-5',
				),
				'openai'    => array(
					'triage'   => 'gpt-5.4-mini',
					'analysis' => 'gpt-6.2-sol',
					'draft'    => 'gpt-6.3-astra',
				),
			)
		);
		$router = Single_Provider_Router::resolve( $this->registry() );
		$this->assertInstanceOf( Multi_Provider_Router::class, $router );
		$this->assertSame( 'anthropic', $router->for_tier( Tiers::TRIAGE )->id(), 'cheapest for digests' );
		$this->assertSame( 'openai', $router->for_tier( Tiers::DRAFT )->id(), 'strongest for writing (premium model)' );
		$this->assertSame( 'anthropic', $router->for_tier( Tiers::ANALYSIS )->id(), 'strong (opus) beats mid (sol) for verify' );
	}

	public function test_tie_goes_to_the_active_provider() {
		$this->load_premium( true );
		$this->entitle( 'agency' );
		foreach ( array( 'anthropic', 'openai' ) as $active ) {
			update_option( Options::PROVIDER_SETTINGS, array( 'active' => $active ) );
			$router = new Multi_Provider_Router( $this->registry() );
			$this->assertSame( $active, $router->for_tier( Tiers::TRIAGE )->id() );
		}
	}

	public function test_one_provider_falls_back_to_it() {
		add_filter(
			'bbai_providers',
			static function () {
				return array( 'anthropic' => FakeProvider::class );
			}
		);
		$reg = new Provider_Registry( new Catalogue(), static fn( $c, $id ) => new FakeProvider( array(), array( 'id' => $id ) ) );
		update_option( Options::PROVIDER_SETTINGS, array( 'active' => 'anthropic' ) );
		$router = new Multi_Provider_Router( $reg );
		foreach ( Tiers::ALL as $tier ) {
			$this->assertSame( 'anthropic', $router->for_tier( $tier )->id() );
		}
	}

	public function test_nothing_configured_returns_null() {
		add_filter(
			'bbai_providers',
			static function () {
				return array( 'anthropic' => FakeProvider::class );
			}
		);
		$reg = new Provider_Registry( new Catalogue(), static fn( $c, $id ) => new FakeProvider( array(), array( 'id' => $id, 'configured' => false ) ) );
		$this->assertNull( ( new Multi_Provider_Router( $reg ) )->for_tier( Tiers::DRAFT ) );
	}
}
