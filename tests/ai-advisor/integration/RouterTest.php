<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeProviderB.php';

use BuddyBot\Advisor\Contracts\Provider_Router;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Provider_Registry;
use BuddyBot\Advisor\Providers\Single_Provider_Router;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;
use BuddyBot\Advisor\Tests\Doubles\FakeProviderB;

/**
 * @covers-req TST-189
 * @covers-req AIP-001
 * @covers-req AIP-163
 */
class RouterTest extends ProviderTestCase {

	/** @var int */
	private $built = 0;

	private function registry() {
		add_filter(
			'dpwap_ai_providers',
			function () {
				return array(
					'anthropic' => FakeProvider::class,
					'openai'    => FakeProviderB::class,
					'bogus'     => \stdClass::class,
					'missing'   => 'No\\Such\\Class',
				);
			}
		);
		return new Provider_Registry(
			new Catalogue(),
			function ( $class_name, $id ) {
				++$this->built;
				return FakeProvider::class === $class_name ? new FakeProvider( array(), array( 'id' => $id ) ) : new $class_name();
			}
		);
	}

	public function test_registry_ignores_invalid_classes_and_builds_lazily_once() {
		$r = $this->registry();
		$this->assertSame( array( 'anthropic', 'openai' ), $r->ids() );
		$this->assertSame( 0, $this->built );
		$a = $r->get( 'anthropic' );
		$this->assertSame( $a, $r->get( 'anthropic' ) );
		$this->assertSame( 1, $this->built );
		$this->assertNull( $r->get( 'bogus' ) );
		$this->assertCount( 2, $r->all() );
	}

	public function test_single_router_returns_active_for_every_tier() {
		update_option( Options::PROVIDER_SETTINGS, array( 'active' => 'openai' ) );
		$router = Single_Provider_Router::resolve( $this->registry() );
		foreach ( Tiers::ALL as $tier ) {
			$this->assertSame( 'openai', $router->for_tier( $tier )->id() );
		}
	}

	public function test_nothing_active_returns_null() {
		$router = Single_Provider_Router::resolve( $this->registry() );
		$this->assertNull( $router->for_tier( Tiers::DRAFT ) );
		update_option( Options::PROVIDER_SETTINGS, array( 'active' => 'bogus' ) );
		$this->assertNull( $router->for_tier( Tiers::DRAFT ) );
	}

	public function test_filter_returning_non_router_is_ignored() {
		add_filter(
			'dpwap_ai_provider_router',
			function () {
				return 'not a router';
			}
		);
		$this->assertInstanceOf( Single_Provider_Router::class, Single_Provider_Router::resolve( $this->registry() ) );
	}

	public function test_filter_may_replace_router() {
		$custom = new class() implements Provider_Router {
			public function for_tier( string $tier ): ?\BuddyBot\Advisor\Contracts\AiProvider {
				return null;
			}
		};
		add_filter(
			'dpwap_ai_provider_router',
			function () use ( $custom ) {
				return $custom;
			}
		);
		$this->assertSame( $custom, Single_Provider_Router::resolve( $this->registry() ) );
	}
}
