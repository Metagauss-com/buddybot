<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AnthropicRequestBodyTest.php';

use BuddyBot\Advisor\Tests\Doubles\AdapterKit;

/**
 * Golden request body for the OpenAI Responses adapter.
 *
 * @covers-req TST-011
 * @covers-req TST-024
 * @covers-req AIP-004
 * @covers-req AIP-160
 * @covers-req NFR-026
 * @covers-req D-027
 */
class OpenAIRequestBodyTest extends ProviderTestCase {

	private function ok() {
		$fx = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/openai/success.json' ), true );
		return AdapterKit::item( $fx );
	}

	public function test_golden_body_and_headers() {
		$kit = new AdapterKit( 'openai', array( $this->ok() ), array( 'ids' => AnthropicRequestBodyTest::ids() ) );
		$this->assertNotInstanceOf( \WP_Error::class, $kit->provider->complete( AnthropicRequestBodyTest::request() ) );
		list( $url, $args ) = $kit->calls[0];
		$this->assertSame( 'https://api.openai.com/v1/responses', $url );
		$this->assertSame(
			array(
				'Authorization' => 'Bearer ' . AdapterKit::KEYS['openai'],
				'content-type'  => 'application/json',
			),
			$args['headers']
		);
		$expected = array(
			'model'             => 'gpt-6-luna',
			'instructions'      => "You describe posts.\n\n<<<DATA id=\"C0DE0001\" label=\"SITE_FACTS\" untrusted=\"false\">>>\nLanguage: en\n<<<END id=\"C0DE0001\">>>",
			'input'             => array(
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type' => 'input_text',
							'text' => "<<<DATA id=\"C0DE0002\" label=\"POST_TITLE\" untrusted=\"true\">>>\nHello\n<<<END id=\"C0DE0002\">>>",
						),
					),
				),
			),
			'max_output_tokens' => 700,
			// D-086(2): GPT-6 reasoning rows carry no_temperature, so no temperature is sent.
			'store'             => false,
			'prompt_cache_key'  => 'dpwap-ai-digest-dpwap_digest_v1',
			'text'              => array(
				'format' => array(
					'type'   => 'json_schema',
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
		$this->assertStringNotContainsString( AdapterKit::KEYS['openai'], $args['body'] );
	}

	public function test_temperature_omitted_for_no_temperature_and_cache_key_only_with_cache_prefix() {
		update_option(
			'dpwap_ai_catalogue_override',
			array(
				array(
					'provider'       => 'openai',
					'id'             => 'gpt-6-luna',
					'no_temperature' => true,
				),
			)
		);
		\BuddyBot\Advisor\Providers\Catalogue::reset_cache();
		$kit = new AdapterKit( 'openai', array( $this->ok() ) );
		$kit->provider->complete( AnthropicRequestBodyTest::request( false ) );
		$body = $kit->body();
		$this->assertArrayNotHasKey( 'temperature', $body );
		$this->assertArrayNotHasKey( 'prompt_cache_key', $body );
		$this->assertFalse( $body['store'] );
		delete_option( 'dpwap_ai_catalogue_override' );
	}
}
