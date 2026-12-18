<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeWpAiClientBuilder.php';
require_once dirname( __DIR__ ) . '/Doubles/Fake_Hosted_Provider.php';

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;
use BuddyBot\Advisor\Tests\Doubles\FakeWpAiClientBuilder;
use BuddyBot\Advisor\Tests\Doubles\Fake_Hosted_Provider;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * Fixture-driven contract runner (TST-010). WP-07/08 append real adapters to adapters().
 * Runs in the integration suite because complete() reserves and settles real ledger rows.
 *
 * @covers-req TST-010
 * @covers-req AIP-001
 * @covers-req AIP-002
 * @covers-req AIP-162
 * @covers-req AIP-154
 */
class ProviderContractTest extends ProviderTestCase {

	/**
	 * Adapter factories: name => array( fixture folder, factory fn( array $queue ): AiProvider ).
	 */
	public static function adapters() {
		return array(
			'fake' => array(
				'fake',
				function ( array $queue, array $options = array() ) {
					return new FakeProvider( $queue, $options );
				},
			),
			// WP-07: real adapters over a replay transport (recorded-shape fixtures).
			'anthropic' => array(
				'anthropic',
				function ( array $queue, array $options = array() ) {
					return ( new AdapterKit( 'anthropic', $queue, $options ) )->provider;
				},
			),
			'openai'    => array(
				'openai',
				function ( array $queue, array $options = array() ) {
					return ( new AdapterKit( 'openai', $queue, $options ) )->provider;
				},
			),
			// WP-08.
			'gemini'    => array(
				'gemini',
				function ( array $queue, array $options = array() ) {
					return ( new AdapterKit( 'gemini', $queue, $options ) )->provider;
				},
			),
			'compat'    => array(
				'compat',
				function ( array $queue, array $options = array() ) {
					return ( new AdapterKit( 'compat', $queue, $options ) )->provider;
				},
			),
			'wp_client' => array(
				'wp_client',
				function ( array $queue, array $options = array() ) {
					$spec = $queue[0]['wp_client'] ?? array(
						'supported' => true,
						'result'    => array( 'text' => '{}', 'model' => 'claude-haiku-5-5' ),
					);
					return FakeWpAiClientBuilder::provider( $spec, $options )[0];
				},
			),
			'hosted'    => array(
				'hosted',
				function ( array $queue, array $options = array() ) {
					return new Fake_Hosted_Provider( $queue, $options );
				},
			),
		);
	}

	public function cases() {
		$out = array();
		foreach ( self::adapters() as $name => $a ) {
			foreach ( glob( dirname( __DIR__ ) . '/fixtures/ai/' . $a[0] . '/*.json' ) as $file ) {
				$out[ $name . ':' . basename( $file, '.json' ) ] = array( $a[1], $file );
			}
		}
		return $out;
	}

	/**
	 * @dataProvider cases
	 */
	public function test_fixture( $factory, $file ) {
		$fx      = json_decode( file_get_contents( $file ), true );
		$queue   = isset( $fx['wp_client'] ) ? array( array( 'wp_client' => $fx['wp_client'] ) ) : AdapterKit::items( $fx );
		$options = array(
			'compat'  => $fx['settings'] ?? array(),
			'keyless' => ! empty( $fx['keyless'] ),
		);
		$p       = $factory( $queue, $options );
		if ( ! empty( $fx['no_consent'] ) ) {
			ConsentGate::revoke( 1 );
		}
		$request = Request::from_array( $fx['request'] );
		$out     = $p->complete( $request );
		$expect  = $fx['expect'];
		$rows    = $this->rows( $request->run_id );
		$this->assertCount( $expect['ledger_rows'] ?? 1, $rows, 'exactly one ledger row per admitted call' );
		if ( isset( $expect['result'] ) ) {
			$this->assertInstanceOf( Result::class, $out );
			$this->assertSame( $expect['result']['finish_reason'], $out->finish_reason );
			$this->assertSame( $expect['result']['text'], $out->raw_text );
			if ( empty( $expect['result']['usage_missing'] ) ) {
				$this->assertSame( $expect['result']['usage_input'], $out->usage->input );
				$this->assertSame( $expect['result']['usage_output'], $out->usage->output );
			} else {
				// AIP-121: no usage reported -> the WP-06 settle estimates and flags it.
				$this->assertNull( $out->usage );
				$this->assertTrue( $out->cost_estimated );
				$this->assertSame( '1', (string) $rows[0]['cost_estimated'] );
			}
			$this->assertSame( 'settled', $rows[0]['status'] );
			if ( ! empty( $expect['result']['cost_unknown'] ) ) {
				// Answering model not in the catalogue: priced at 0 and flagged estimated (WP-06 settle rule).
				$this->assertSame( 0, (int) $rows[0]['cost_micros'] );
				$this->assertTrue( $out->cost_estimated );
			} else {
				$this->assertGreaterThan( 0, (int) $rows[0]['cost_micros'] );
			}
		} else {
			$this->assertInstanceOf( \WP_Error::class, $out );
			$this->assertSame( $expect['error_code'], $out->get_error_code() );
			$data = $out->get_error_data();
			foreach ( array( 'provider', 'status', 'retryable', 'retry_after', 'raw_code', 'request_id', 'usage' ) as $k ) {
				$this->assertArrayHasKey( $k, $data );
			}
			$this->assertSame( Errors::is_retryable( $expect['error_code'] ), $data['retryable'] );
			$this->assertStringNotContainsString( 'sk-ant-TESTKEY', (string) $data['raw_code'] );
			if ( isset( $expect['retry_after'] ) ) {
				$this->assertSame( $expect['retry_after'], $data['retry_after'] );
			}
			if ( array() !== $rows ) {
				$this->assertSame( $expect['ledger_status'] ?? 'void', $rows[0]['status'] );
			}
		}
		if ( isset( $expect['http_calls'] ) ) {
			$this->assertSame( $expect['http_calls'], $p->http_calls );
		}
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}

	/**
	 * @dataProvider adapters
	 */
	public function test_consent_missing_is_not_consented_and_writes_nothing( $folder, $factory ) {
		unset( $folder );
		ConsentGate::revoke( 1 );
		$out = $factory( array( array( 'text' => 'x' ) ) )->complete( Request::from_array( array( 'run_id' => 12, 'tier' => 'draft' ) ) );
		$this->assertSame( Errors::NOT_CONSENTED, $out->get_error_code() );
		$this->assertSame( array(), $this->rows( 12 ) );
	}

	/**
	 * @dataProvider adapters
	 */
	public function test_not_configured( $folder, $factory ) {
		unset( $folder );
		$out = $factory( array( array( 'text' => 'x' ) ), array( 'configured' => false ) )->complete( Request::from_array( array( 'run_id' => 13, 'tier' => 'draft' ) ) );
		$this->assertSame( Errors::NOT_CONFIGURED, $out->get_error_code() );
		$this->assertSame( array(), $this->rows( 13 ) );
	}

	/**
	 * @dataProvider adapters
	 */
	public function test_batch_not_supported_by_default( $folder, $factory ) {
		// WP-08: Anthropic batches exist (an empty list is a bad request); every other adapter stays not_supported (A-08-6).
		$expected = 'anthropic' === $folder ? Errors::BAD_REQUEST : Errors::NOT_SUPPORTED;
		$this->assertSame( $expected, $factory( array() )->submit_batch( array() )->get_error_code() );
	}
}
