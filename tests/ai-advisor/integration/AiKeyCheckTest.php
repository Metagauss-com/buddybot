<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';

use BuddyBot\Advisor\Health\HealthCheck;
use BuddyBot\Advisor\Providers\Health\Ai_Key_Check;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Redactor;
use BuddyBot\Advisor\Support\Secret_Store;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * Passive `ai_key` health check: never decrypts the key, never calls the network.
 *
 * @covers-req AIP-081
 * @covers-req LOG-080
 */
class AiKeyCheckTest extends ProviderTestCase {

	private function registered_secrets() {
		$p = new \ReflectionProperty( Redactor::class, 'secrets' );
		$p->setAccessible( true );
		return $p->getValue();
	}

	private function cache( array $checks ) {
		set_transient(
			Options::CONN_TEST_PREFIX . 'anthropic',
			array(
				'checked_gmt' => '2026-12-17 12:00:00',
				'checks'      => $checks,
			),
			600
		);
	}

	public function test_states_without_get_or_network() {
		( new Secret_Store() )->delete( 'provider:anthropic' );
		$check = new Ai_Key_Check();
		$this->assertSame( 'skip', $check->run()->status );

		update_option( Options::PROVIDER_SETTINGS, array( 'active' => 'anthropic' ) );
		$r = $check->run();
		$this->assertSame( array( 'fail', 'AI-AIP-001' ), array( $r->status, $r->code ) );

		( new Secret_Store() )->set( 'provider:anthropic', AdapterKit::KEYS['anthropic'] );
		Redactor::reset_secrets();
		$r = $check->run();
		$this->assertSame( 'warn', $r->status );
		$this->assertTrue( $r->data['not_tested'] );

		$this->cache(
			array(
				array( 'id' => 'key_present', 'status' => 'pass', 'code' => '', 'data' => array() ),
				array( 'id' => 'auth', 'status' => 'pass', 'code' => '', 'data' => array() ),
				array( 'id' => 'models_available', 'status' => 'pass', 'code' => '', 'data' => array() ),
				array( 'id' => 'generate', 'status' => 'skip', 'code' => '', 'data' => array() ),
				array( 'id' => 'region_hint', 'status' => 'warn', 'code' => '', 'data' => array() ),
			)
		);
		$this->assertSame( 'ok', $check->run()->status, 'region_hint is informational' );

		$this->cache(
			array(
				array( 'id' => 'auth', 'status' => 'pass', 'code' => '', 'data' => array() ),
				array( 'id' => 'models_available', 'status' => 'warn', 'code' => 'AI-AIP-008', 'data' => array() ),
			)
		);
		$this->assertSame( array( 'warn', 'AI-AIP-008' ), array( $check->run()->status, $check->run()->code ) );

		$this->cache( array( array( 'id' => 'auth', 'status' => 'fail', 'code' => 'AI-AIP-002', 'data' => array() ) ) );
		$this->assertSame( array( 'fail', 'AI-AIP-002' ), array( $check->run()->status, $check->run()->code ) );

		$this->assertSame( array(), $this->registered_secrets(), 'Secret_Store::get() never called' );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}

	public function test_registered_through_filter() {
		$ids = array();
		foreach ( HealthCheck::default_checks() as $c ) {
			$ids[] = $c->id();
		}
		$this->assertContains( 'ai_key', $ids );
	}
}
