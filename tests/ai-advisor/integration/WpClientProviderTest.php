<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AnthropicRequestBodyTest.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeWpAiClientBuilder.php';

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Tests\Doubles\FakeWpAiClientBuilder;

/**
 * WordPress AI Client adapter with a fake builder only (core does the HTTP; NetworkGuard cannot see it).
 *
 * @covers-req AIP-020
 * @covers-req AIP-021
 * @covers-req AIP-022
 * @covers-req AIP-023
 * @covers-req AIP-122
 * @covers-req AIP-160
 * @covers-req D-024
 */
class WpClientProviderTest extends ProviderTestCase {

	public const FORBIDDEN = array( 'using_web_search', 'using_function_declarations', 'with_file', 'with_history', 'using_abilities', 'using_provider', 'using_model' );

	private function ok( array $extra = array() ) {
		return array(
			'supported' => true,
			'result'    => array_merge(
				array(
					'text'       => '{"topic":"x"}',
					'finish'     => 'stop',
					'prompt'     => 40,
					'completion' => 8,
					'thought'    => 2,
					'model'      => 'claude-haiku-5-5',
					'provider'   => 'anthropic',
					'id'         => 'wpTEST0002',
				),
				$extra
			),
		);
	}

	public function test_method_order_allowed_methods_only_and_timeout_filter_scoped() {
		$seen_timeout = null;
		list( $p, $log ) = FakeWpAiClientBuilder::provider( $this->ok(), array( 'ids' => AnthropicRequestBodyTest::ids() ) );
		add_filter(
			'wp_ai_client_default_request_timeout',
			function ( $t ) use ( &$seen_timeout ) {
				$seen_timeout = $t;
				return $t;
			},
			20
		);
		$r          = AnthropicRequestBodyTest::request();
		$r->timeout = 300;
		$out        = $p->complete( $r );
		$this->assertInstanceOf( Result::class, $out );
		$names = $log->names();
		// is_configured() probe first, then the real prompt.
		$gen = array_slice( $names, array_search( 'wp_ai_client_prompt', array_slice( $names, 1 ), true ) + 1 );
		$this->assertSame( array( 'wp_ai_client_prompt', 'using_system_instruction', 'using_max_tokens', 'using_temperature', 'using_model_preference', 'as_json_response', 'generate_text_result' ), $gen );
		foreach ( self::FORBIDDEN as $m ) {
			$this->assertNotContains( $m, $names );
		}
		$this->assertFalse( has_filter( 'wp_ai_client_default_request_timeout', '__return_true' ) );
		// The adapter's own timeout filter is gone again (only the test's filter is left).
		apply_filters( 'wp_ai_client_default_request_timeout', 30 );
		$this->assertSame( 30, $seen_timeout );
		$this->assertSame( 'anthropic', $out->meta['upstream_provider'] );
		$this->assertSame( 10, $out->usage->output, 'thought tokens added to output (AIP-122)' );
		$this->assertTrue( $out->cost_estimated );
		$prefs = null;
		foreach ( $log->calls as $c ) {
			if ( 'using_model_preference' === $c[0] ) {
				$prefs = $c[1];
			}
		}
		$this->assertSame( array( 'claude-haiku-5-5', 'gpt-6-luna', 'gemini-3.5-flash-lite' ), $prefs );
	}

	public function test_timeout_filter_removed_on_exception() {
		list( $p ) = FakeWpAiClientBuilder::provider(
			array(
				'supported' => true,
				'throw'     => 'boom',
			)
		);
		$out = $p->complete( AnthropicRequestBodyTest::request() );
		$this->assertSame( Errors::INTERNAL, $out->get_error_code() );
		$this->assertFalse( has_filter( 'wp_ai_client_default_request_timeout' ) );
	}

	public function test_no_consent_never_calls_the_builder() {
		list( $p, $log ) = FakeWpAiClientBuilder::provider( $this->ok() );
		ConsentGate::save( 1, array( 'anthropic' ), array( 'titles' ), 'titles_urls_metrics' );
		$out = $p->complete( AnthropicRequestBodyTest::request() );
		$this->assertSame( Errors::NOT_CONSENTED, $out->get_error_code() );
		$this->assertNotContains( 'generate_text_result', $log->names() );
	}

	public function test_off_tier_model_refused_with_usage_ledgered_as_failed() {
		list( $p ) = FakeWpAiClientBuilder::provider( $this->ok( array( 'model' => 'claude-opus-5-5' ) ) );
		$r   = AnthropicRequestBodyTest::request();
		$out = $p->complete( $r );
		$this->assertSame( Errors::MODEL_NOT_ALLOWED, $out->get_error_code() );
		$rows = $this->rows( $r->run_id );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertSame( 40, (int) $rows[0]['tokens_in'] );
		$this->assertSame( 'wp_client', $rows[0]['provider'] );
	}

	public function test_not_configured_when_factory_missing_or_disabled() {
		// WP 6.6..6.9 path: the default factory names a function core does not have.
		add_filter(
			'dpwap_ai_wp_client_builder',
			function () {
				return 'dpwap_no_such_function_wp_ai_client';
			}
		);
		list( $p ) = FakeWpAiClientBuilder::provider( $this->ok(), array( 'factory' => null ) );
		$this->assertFalse( $p->is_configured() );
		remove_all_filters( 'dpwap_ai_wp_client_builder' );
		list( $p ) = FakeWpAiClientBuilder::provider( $this->ok(), array( 'configured' => false ) );
		$this->assertFalse( $p->is_configured() );
		$this->assertSame( Errors::NOT_CONFIGURED, $p->test_connection()->get_error_code() );
	}

	public function test_default_factory_is_never_used_in_tests() {
		// The filter seam replaces core's function; the provider built by the kit never reaches it.
		$called = false;
		add_filter(
			'dpwap_ai_wp_client_builder',
			function ( $f ) use ( &$called ) {
				$called = true;
				return $f;
			}
		);
		list( $p ) = FakeWpAiClientBuilder::provider( $this->ok() );
		$p->complete( AnthropicRequestBodyTest::request() );
		$this->assertFalse( $called );
	}

	public function test_capabilities_and_list_models() {
		list( $p ) = FakeWpAiClientBuilder::provider( $this->ok() );
		$c         = $p->capabilities();
		$this->assertFalse( $c->json_schema );
		$this->assertFalse( $c->pins_model );
		$this->assertNotEmpty( $p->list_models() );
		$this->assertSame( 'claude-haiku-5-5', $p->resolve_model( 'triage' )->id );
	}
}
