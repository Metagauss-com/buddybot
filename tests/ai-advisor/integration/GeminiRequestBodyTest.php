<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AnthropicRequestBodyTest.php';

use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;

/**
 * Golden request body for the Gemini adapter: key only in the x-goog-api-key header, schema under
 * the catalogue's schema_field, model id validated before it enters the URL path.
 *
 * @covers-req TST-011
 * @covers-req TST-024
 * @covers-req AIP-004
 * @covers-req AIP-160
 * @covers-req NFR-026
 */
class GeminiRequestBodyTest extends ProviderTestCase {

	private function ok() {
		$fx = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/gemini/success.json' ), true );
		return AdapterKit::item( $fx );
	}

	public function test_golden_body_url_and_headers() {
		$kit = new AdapterKit( 'gemini', array( $this->ok() ), array( 'ids' => AnthropicRequestBodyTest::ids() ) );
		$this->assertNotInstanceOf( \WP_Error::class, $kit->provider->complete( AnthropicRequestBodyTest::request() ) );
		list( $url, $args ) = $kit->calls[0];
		$this->assertSame( 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent', $url );
		$this->assertStringNotContainsString( 'key=', $url );
		$this->assertStringNotContainsString( AdapterKit::KEYS['gemini'], $url );
		$this->assertSame(
			array(
				'x-goog-api-key' => AdapterKit::KEYS['gemini'],
				'content-type'   => 'application/json',
			),
			$args['headers']
		);
		$expected = array(
			'systemInstruction' => array( 'parts' => array( array( 'text' => "You describe posts.\n\n<<<DATA id=\"C0DE0001\" label=\"SITE_FACTS\" untrusted=\"false\">>>\nLanguage: en\n<<<END id=\"C0DE0001\">>>" ) ) ),
			'contents'          => array(
				array(
					'role'  => 'user',
					'parts' => array( array( 'text' => "<<<DATA id=\"C0DE0002\" label=\"POST_TITLE\" untrusted=\"true\">>>\nHello\n<<<END id=\"C0DE0002\">>>" ) ),
				),
			),
			'generationConfig'  => array(
				'responseMimeType'   => 'application/json',
				'responseJsonSchema' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'topic' ),
					'properties'           => array( 'topic' => array( 'type' => 'string' ) ),
				),
				'maxOutputTokens'    => 700,
				'temperature'        => 0.2,
			),
		);
		$this->assertSame( wp_json_encode( $expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), $args['body'] );
		$found = array();
		AnthropicRequestBodyTest::forbidden_keys( array_diff_key( $kit->body(), array( 'generationConfig' => 1 ) ), $found );
		$this->assertSame( array(), $found );
		$this->assertStringNotContainsString( AdapterKit::KEYS['gemini'], $args['body'] );
	}

	public function test_schema_field_from_catalogue_and_no_temperature() {
		update_option(
			'dpwap_ai_catalogue_override',
			array(
				array(
					'provider'       => 'gemini',
					'id'             => 'gemini-3.5-flash-lite',
					'schema_field'   => 'responseSchema',
					'no_temperature' => true,
				),
			)
		);
		Catalogue::reset_cache();
		$kit = new AdapterKit( 'gemini', array( $this->ok() ) );
		$kit->provider->complete( AnthropicRequestBodyTest::request() );
		$cfg = $kit->body()['generationConfig'];
		$this->assertArrayHasKey( 'responseSchema', $cfg );
		$this->assertArrayNotHasKey( 'responseJsonSchema', $cfg );
		$this->assertArrayNotHasKey( 'temperature', $cfg );
		delete_option( 'dpwap_ai_catalogue_override' );
	}

	public function test_model_id_with_path_characters_is_refused_before_transport() {
		$tm = array( 'gemini' => array( 'triage' => '../../v1/files' ) );
		update_option( 'dpwap_ai_tier_models', $tm );
		$kit = new AdapterKit( 'gemini', array( $this->ok() ) );
		$out = $kit->provider->complete( AnthropicRequestBodyTest::request() );
		$this->assertSame( Errors::BAD_REQUEST, $out->get_error_code() );
		$this->assertSame( 'bad_model_id', $out->get_error_data()['raw_code'] );
		$this->assertCount( 0, $kit->calls );
		delete_option( 'dpwap_ai_tier_models' );
	}

	public function test_model_list_strips_models_prefix() {
		$kit = new AdapterKit(
			'gemini',
			array(
				array(
					'http' => array(
						'status'  => 200,
						'headers' => array(),
						'body'    => array(
							'models' => array(
								array( 'name' => 'models/gemini-3.5-flash-lite' ),
								array( 'name' => 'models/gemini-4-hydrogen' ),
							),
						),
					),
				),
			)
		);
		$r   = $kit->provider->fetch_model_ids();
		$this->assertSame( array( 'gemini-3.5-flash-lite', 'gemini-4-hydrogen' ), $r['ids'] );
		$this->assertFalse( $r['partial'] );
		$this->assertStringNotContainsString( 'key=', $kit->calls[0][0] );
	}

	public function test_schema_field_parsed_only_when_safe() {
		$this->assertSame( 'responseJsonSchema', Model_Info::from_array( array( 'id' => 'x', 'provider' => 'gemini', 'schema_field' => 'responseJsonSchema' ) )->schema_field );
		$this->assertNull( Model_Info::from_array( array( 'id' => 'x', 'provider' => 'gemini', 'schema_field' => 'a.b' ) )->schema_field );
	}
}
