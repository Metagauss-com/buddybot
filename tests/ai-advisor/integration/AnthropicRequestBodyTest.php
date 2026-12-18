<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';

use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;

/**
 * Golden request body for the Anthropic adapter.
 *
 * @covers-req TST-011
 * @covers-req TST-024
 * @covers-req AIP-004
 * @covers-req AIP-160
 * @covers-req NFR-026
 */
class AnthropicRequestBodyTest extends ProviderTestCase {

	public static function ids() {
		$n = 0;
		return function () use ( &$n ) {
			++$n;
			return sprintf( '%08X', 0xC0DE0000 + $n );
		};
	}

	public static function request( $cache = true ) {
		return Request::from_array(
			array(
				'run_id'            => 31,
				'stage'             => 'digest',
				'tier'              => 'triage',
				'system'            => 'You describe posts.',
				'prefix_blocks'     => array(
					array(
						'label'     => 'SITE_FACTS',
						'text'      => 'Language: en',
						'untrusted' => false,
					),
				),
				'user_blocks'       => array(
					array(
						'label' => 'POST_TITLE',
						'text'  => 'Hello',
					),
				),
				'json_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'topic' ),
					'properties'           => array(
						'topic' => array(
							'type'  => 'string',
							'x-max' => 120,
						),
					),
				),
				'schema_name'       => 'dpwap_digest_v1',
				'max_output_tokens' => 700,
				'temperature'       => 0.2,
				'cache_prefix'      => $cache,
			)
		);
	}

	public static function forbidden_keys( $value, &$found ) {
		if ( ! is_array( $value ) ) {
			return;
		}
		foreach ( $value as $k => $v ) {
			if ( is_string( $k ) && in_array( $k, array_merge( Client::FORBIDDEN_KEYS, array( 'citations', 'stream', 'previous_response_id', 'conversation', 'background', 'temperature', 'top_p', 'top_k' ) ), true ) ) {
				$found[] = $k;
			}
			self::forbidden_keys( $v, $found );
		}
	}

	private function ok() {
		$fx = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/anthropic/success.json' ), true );
		return AdapterKit::item( $fx );
	}

	public function test_golden_body_and_headers() {
		$kit = new AdapterKit( 'anthropic', array( $this->ok() ), array( 'ids' => self::ids() ) );
		$this->assertNotInstanceOf( \WP_Error::class, $kit->provider->complete( self::request() ) );
		list( $url, $args ) = $kit->calls[0];
		$this->assertSame( 'https://api.anthropic.com/v1/messages', $url );
		$this->assertSame( 'POST', $args['method'] );
		$this->assertSame(
			array(
				'x-api-key'         => AdapterKit::KEYS['anthropic'],
				'anthropic-version' => '2026-10-21',
				'content-type'      => 'application/json',
			),
			$args['headers']
		);
		$expected = array(
			'model'         => 'claude-haiku-5-5',
			'max_tokens'    => 700,
			'system'        => array(
				array(
					'type'          => 'text',
					'text'          => 'You describe posts.',
					'cache_control' => array( 'type' => 'ephemeral' ),
				),
				array(
					'type'          => 'text',
					'text'          => "<<<DATA id=\"C0DE0001\" label=\"SITE_FACTS\" untrusted=\"false\">>>\nLanguage: en\n<<<END id=\"C0DE0001\">>>",
					'cache_control' => array( 'type' => 'ephemeral' ),
				),
			),
			'messages'      => array(
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type' => 'text',
							'text' => "<<<DATA id=\"C0DE0002\" label=\"POST_TITLE\" untrusted=\"true\">>>\nHello\n<<<END id=\"C0DE0002\">>>",
						),
					),
				),
			),
			'output_config' => array(
				'format' => array(
					'type'   => 'json_schema',
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'topic' ),
						'properties'           => array( 'topic' => array( 'type' => 'string' ) ),
					),
				),
			),
		);
		$this->assertSame( wp_json_encode( $expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), $args['body'] );
		$found = array();
		self::forbidden_keys( $kit->body(), $found );
		$this->assertSame( array(), $found );
		$this->assertStringNotContainsString( AdapterKit::KEYS['anthropic'], $args['body'] );
		$this->assertStringNotContainsString( 'x-max', $args['body'] );
	}

	public function test_no_cache_control_without_cache_prefix() {
		$kit = new AdapterKit( 'anthropic', array( $this->ok() ) );
		$kit->provider->complete( self::request( false ) );
		$this->assertStringNotContainsString( 'cache_control', $kit->calls[0][1]['body'] );
		$this->assertCount( 2, $kit->body()['system'] );
	}

	public function test_version_header_follows_catalogue_meta() {
		update_option( 'dpwap_ai_catalogue_override', array( 'provider_meta' => array( 'anthropic' => array( 'version' => '2099-01-01' ) ) ) );
		$kit = new AdapterKit( 'anthropic', array( $this->ok() ) );
		$kit->provider->complete( self::request() );
		$this->assertSame( '2099-01-01', $kit->calls[0][1]['headers']['anthropic-version'] );
		delete_option( 'dpwap_ai_catalogue_override' );
	}
}
