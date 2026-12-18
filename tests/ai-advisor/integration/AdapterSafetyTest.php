<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';
require_once __DIR__ . '/AnthropicRequestBodyTest.php';
require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';

use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;

/**
 * Size and encode guards before sending; no key or model/prompt text in any log line.
 *
 * @covers-req AIP-033
 * @covers-req AIP-034
 * @covers-req NFR-013
 * @covers-req NFR-015
 */
class AdapterSafetyTest extends ProviderTestCase {

	public function tear_down() {
		delete_option( Options::CATALOGUE_OVERRIDE );
		Catalogue::reset_cache();
		parent::tear_down();
	}

	public function test_request_over_context_times_three_is_refused_before_sending() {
		update_option(
			Options::CATALOGUE_OVERRIDE,
			array(
				array(
					'provider' => 'anthropic',
					'id'       => 'claude-haiku-5-5',
					'context'  => 100,
				),
			)
		);
		Catalogue::reset_cache();
		$kit = new AdapterKit( 'anthropic', array() );
		$out = $kit->provider->complete( AnthropicRequestBodyTest::request() );
		$this->assertSame( 'dpwap_ai_context_too_long', $out->get_error_code() );
		$this->assertSame( array(), $kit->calls );
		$this->assertSame( 'void', $this->rows( 31 )[0]['status'] );
	}

	public function test_encode_failure_is_refused_without_partial_output() {
		// Gemini sends temperature (GPT-6 rows are no_temperature since WP-08).
		$kit            = new AdapterKit( 'gemini', array() );
		$r              = AnthropicRequestBodyTest::request();
		$r->temperature = INF;
		$out            = $kit->provider->complete( $r );
		$this->assertSame( 'dpwap_ai_encode_failed', $out->get_error_code() );
		$this->assertSame( array(), $kit->calls );

		$kit            = new AdapterKit( 'anthropic', array() );
		$r              = AnthropicRequestBodyTest::request();
		$r->json_schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'n' ),
			'properties'           => array(
				'n' => array(
					'type'    => 'number',
					'default' => NAN,
				),
			),
		);
		$this->assertSame( 'dpwap_ai_encode_failed', $kit->provider->complete( $r )->get_error_code() );
		$this->assertSame( array(), $kit->calls );
	}

	public function test_logs_carry_no_key_header_prompt_or_model_text() {
		$lines = array();
		foreach ( array( 'anthropic', 'openai' ) as $id ) {
			foreach ( AdapterKit::fixtures( $id ) as $file ) {
				$fx  = json_decode( file_get_contents( $file ), true );
				$kit = new AdapterKit( $id, array( AdapterKit::item( $fx ) ) );
				$kit->provider->complete( Request::from_array( $fx['request'] ) );
				$lines[] = $kit->logger->lines;
			}
		}
		global $wpdb;
		$repo = new LogRepository();
		$db   = $wpdb->get_results( "SELECT * FROM {$repo->table()}", ARRAY_A ); // phpcs:ignore WordPress.DB
		$blob = wp_json_encode( array( $lines, $db ) );
		$this->assertNotEmpty( $lines );
		foreach ( array( AdapterKit::KEYS['anthropic'], AdapterKit::KEYS['openai'], 'Bearer ', 'x-api-key', 'Return ok true', 'Reply with the JSON object', '"note":"fine"', "can't help", 'POST_TITLE' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $blob, $needle );
		}
		$rows = $wpdb->get_results( "SELECT * FROM {$this->repo->table()}", ARRAY_A ); // phpcs:ignore WordPress.DB
		$this->assertStringNotContainsString( AdapterKit::KEYS['anthropic'], wp_json_encode( $rows ) );
	}
}
