<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/Fake_Hosted_Provider.php';
require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Hosted_Provider;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;
use BuddyBot\Advisor\Tests\Doubles\Fake_Hosted_Provider;

/**
 * Hosted service seam: inert stub, own consent id, credits unit through the fake double.
 *
 * @covers-req AIP-150
 * @covers-req AIP-152
 * @covers-req AIP-153
 * @covers-req AIP-154
 */
class HostedSeamTest extends ProviderTestCase {

	public function test_stub_not_registered_without_the_constant() {
		$this->assertFalse( defined( 'DPWAP_AI_HOSTED_ENABLED' ) );
		$this->assertArrayNotHasKey( 'hosted', Bootstrap::register_providers( array() ) );
	}

	public function test_stub_is_not_configured_and_makes_no_call() {
		$fx   = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/hosted/stub/stub_not_configured.json' ), true );
		$kit  = new AdapterKit( 'openai', array() );
		$stub = new Hosted_Provider( new \BuddyBot\Advisor\Providers\Catalogue(), $kit->transport, new \BuddyBot\Advisor\Providers\Budget_Guard( $this->repo, new \BuddyBot\Advisor\Providers\Catalogue() ), new \BuddyBot\Advisor\Providers\Ledger_Writer( $this->repo, new \BuddyBot\Advisor\Providers\Catalogue() ), $kit->logger, new \BuddyBot\Advisor\Providers\Circuit_Breaker() );
		$req  = Request::from_array( $fx['request'] );
		$out  = $stub->complete( $req );
		$this->assertSame( $fx['expect']['error_code'], $out->get_error_code() );
		$this->assertCount( 0, $this->rows( $req->run_id ) );
		$this->assertCount( 0, $kit->calls );
		$this->assertSame( 'hosted', $stub->id() );
		$this->assertSame( Errors::NOT_CONFIGURED, $stub->test_connection()->get_error_code() );
		$this->assertSame( 'credit_micros', $stub->resolve_model( 'triage' )->unit );
		$this->assertFalse( $stub->capabilities()->batch );
	}

	public function test_hosted_is_a_valid_consent_id() {
		$this->assertContains( 'hosted', ConsentGate::PROVIDERS );
	}

	public function test_fake_hosted_settles_in_credit_micros() {
		$fx  = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/hosted/success.json' ), true );
		$p   = new Fake_Hosted_Provider( array( AdapterKit::item( $fx ) ) );
		$req = Request::from_array( $fx['request'] );
		$out = $p->complete( $req );
		$this->assertNotInstanceOf( \WP_Error::class, $out );
		$rows = $this->rows( $req->run_id );
		$this->assertSame( 'credit_micros', $rows[0]['unit'] );
		$this->assertSame( 'hosted', $rows[0]['provider'] );
		$this->assertSame( 'settled', $rows[0]['status'] );
	}
}
