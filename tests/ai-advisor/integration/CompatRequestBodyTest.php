<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AnthropicRequestBodyTest.php';

use BuddyBot\Advisor\Providers\OpenAI_Compatible_Provider;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;

/**
 * Golden request bodies for the OpenAI-compatible adapter in all three schema modes; extra headers
 * and the Bearer key rules.
 *
 * @covers-req TST-011
 * @covers-req TST-024
 * @covers-req AIP-010
 * @covers-req AIP-160
 * @covers-req NFR-026
 */
class CompatRequestBodyTest extends ProviderTestCase {

	private function ok() {
		$fx = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/compat/success.json' ), true );
		return AdapterKit::item( $fx );
	}

	private function kit( array $settings = array() ) {
		return new AdapterKit( 'compat', array( $this->ok() ), array( 'ids' => AnthropicRequestBodyTest::ids(), 'compat' => $settings ) );
	}

	public function test_golden_body_json_schema_mode() {
		$kit = $this->kit();
		$this->assertNotInstanceOf( \WP_Error::class, $kit->provider->complete( AnthropicRequestBodyTest::request() ) );
		list( $url, $args ) = $kit->calls[0];
		$this->assertSame( 'https://8.8.8.8/v1/chat/completions', $url );
		$this->assertSame(
			array(
				'content-type'  => 'application/json',
				'Authorization' => 'Bearer ' . AdapterKit::KEYS['compat'],
			),
			$args['headers']
		);
		$expected = array(
			'model'           => 'test-compat-model',
			'messages'        => array(
				array(
					'role'    => 'system',
					'content' => "You describe posts.\n\n<<<DATA id=\"C0DE0001\" label=\"SITE_FACTS\" untrusted=\"false\">>>\nLanguage: en\n<<<END id=\"C0DE0001\">>>",
				),
				array(
					'role'    => 'user',
					'content' => "<<<DATA id=\"C0DE0002\" label=\"POST_TITLE\" untrusted=\"true\">>>\nHello\n<<<END id=\"C0DE0002\">>>",
				),
			),
			'max_tokens'      => 700,
			'temperature'     => 0.2,
			'response_format' => array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => 'dpwap_digest_v1',
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'topic' ),
						'properties'           => array( 'topic' => array( 'type' => 'string' ) ),
					),
					'strict' => true,
				),
			),
		);
		$this->assertSame( wp_json_encode( $expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), $args['body'] );
		$found = array();
		AnthropicRequestBodyTest::forbidden_keys( array_diff_key( $kit->body(), array( 'temperature' => 1 ) ), $found );
		$this->assertSame( array(), $found );
	}

	public function test_json_object_and_prompt_only_modes_put_schema_text_in_system() {
		foreach ( array( 'json_object', 'prompt_only' ) as $mode ) {
			$kit  = $this->kit(
				array(
					'schema_mode'      => $mode,
					'max_tokens_param' => 'max_completion_tokens',
				)
			);
			$kit->provider->complete( AnthropicRequestBodyTest::request() );
			$body = $kit->body();
			$this->assertStringContainsString( OpenAI_Compatible_Provider::SCHEMA_PREFIX . '{"type":"object"', $body['messages'][0]['content'], $mode );
			$this->assertArrayHasKey( 'max_completion_tokens', $body );
			$this->assertArrayNotHasKey( 'max_tokens', $body );
			if ( 'json_object' === $mode ) {
				$this->assertSame( array( 'type' => 'json_object' ), $body['response_format'] );
			} else {
				$this->assertArrayNotHasKey( 'response_format', $body );
			}
		}
	}

	public function test_extra_headers_allowed_and_bearer_cannot_be_overridden() {
		$kit = $this->kit(
			array(
				'extra_headers' => array(
					'HTTP-Referer' => 'https://example.org',
					'X-Title'      => 'My site',
				),
			)
		);
		$kit->provider->complete( AnthropicRequestBodyTest::request() );
		$h = $kit->calls[0][1]['headers'];
		$this->assertSame( 'https://example.org', $h['HTTP-Referer'] );
		$this->assertSame( 'My site', $h['X-Title'] );
		$this->assertSame( 'Bearer ' . AdapterKit::KEYS['compat'], $h['Authorization'] );
		$this->assertSame( 'Authorization', array_key_last( $h ), 'Bearer set last' );
	}

	public function test_credential_like_header_names_are_refused() {
		foreach ( array( 'Authorization', 'X-Api-Key', 'Cookie', 'X-Auth-Token', 'Host', 'Content-Length', 'Proxy-Authorization', 'X-Session', 'bad name', '1abc' ) as $name ) {
			$this->assertIsString( OpenAI_Compatible_Provider::clean_headers( array( $name => 'v' ) ), $name );
		}
		$this->assertIsString( OpenAI_Compatible_Provider::clean_headers( array( 'X-A' => "a\r\nInjected: 1" ) ) );
		$this->assertIsString( OpenAI_Compatible_Provider::clean_headers( array( 'X-A' => 'a', 'X-B' => 'b', 'X-C' => 'c', 'X-D' => 'd' ) ) );
		$this->assertSame( array( 'X-Title' => 't' ), OpenAI_Compatible_Provider::clean_headers( array( 'X-Title' => 't' ) ) );
	}

	public function test_admin_prices_become_catalogue_rows() {
		$all           = get_option( 'dpwap_ai_provider_settings', array() );
		$all['compat'] = array_merge( AdapterKit::COMPAT, array( 'prices' => array( 'in' => 500000, 'out' => 1500000 ) ) );
		update_option( 'dpwap_ai_provider_settings', $all );
		update_option( 'dpwap_ai_tier_models', array( 'compat' => array( 'triage' => 'priced-model' ) ) );
		add_filter( 'dpwap_ai_model_catalogue', array( OpenAI_Compatible_Provider::class, 'add_price_rows' ) );
		\BuddyBot\Advisor\Providers\Catalogue::reset_cache();
		$m = ( new \BuddyBot\Advisor\Providers\Catalogue() )->model( 'compat', 'priced-model' );
		remove_filter( 'dpwap_ai_model_catalogue', array( OpenAI_Compatible_Provider::class, 'add_price_rows' ) );
		$this->assertNotNull( $m );
		$this->assertTrue( $m->price_known );
		$this->assertSame( 500000, $m->price_in_micros );
	}
}
