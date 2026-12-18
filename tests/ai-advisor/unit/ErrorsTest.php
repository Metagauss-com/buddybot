<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Http\ConsentRequired;
use BuddyBot\Advisor\Http\Http_Error;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Providers\Usage;
use BuddyBot\Advisor\Support\ErrorCatalogue;

/**
 * @covers-req AIP-002
 * @covers-req AIP-006
 */
class ErrorsTest extends TestCase {

	public function status_table() {
		return array(
			array( 401, '', array(), Errors::AUTH ),
			array( 403, '', array(), Errors::AUTH ),
			array( 429, '{"error":"slow down"}', array( 'retry-after' => '5' ), Errors::RATE_LIMIT ),
			array( 429, '{"error":{"type":"insufficient_quota"}}', array(), Errors::SPEND_CAP ),
			array( 429, 'billing inactive', array( 'Retry-After' => '3' ), Errors::RATE_LIMIT ),
			array( 413, '', array(), Errors::CONTEXT_TOO_LONG ),
			array( 404, '', array(), Errors::MODEL_UNAVAILABLE ),
			array( 500, '', array(), Errors::OVERLOADED ),
			array( 502, '', array(), Errors::OVERLOADED ),
			array( 503, '', array(), Errors::OVERLOADED ),
			array( 504, '', array(), Errors::OVERLOADED ),
			array( 529, '', array(), Errors::OVERLOADED ),
			array( 400, '', array(), Errors::BAD_REQUEST ),
			array( 422, '', array(), Errors::BAD_REQUEST ),
		);
	}

	/**
	 * @dataProvider status_table
	 */
	public function test_status_table( $status, $body, $headers, $code ) {
		$e = Errors::from_http( $status, $body, $headers, 'fake' );
		$this->assertSame( $code, $e->get_error_code() );
		$d = $e->get_error_data();
		foreach ( array( 'provider', 'status', 'retryable', 'retry_after', 'raw_code', 'request_id', 'usage' ) as $k ) {
			$this->assertArrayHasKey( $k, $d );
		}
		$this->assertSame( $status, $d['status'] );
		$this->assertSame( Errors::is_retryable( $code ), $d['retryable'] );
	}

	public function test_retry_after_and_request_id() {
		$d = Errors::from_http( 429, '', array( 'Retry-After' => '7', 'Request-Id' => 'req_123<script>' ), 'anthropic' )->get_error_data();
		$this->assertSame( 7, $d['retry_after'] );
		$this->assertSame( 'req_123script', $d['request_id'] );
		$this->assertSame( 'anthropic', $d['provider'] );
	}

	public function test_body_truncated_and_redacted() {
		$body = '{"error":"bad key sk-ant-TEST0123456789abcdefghijklmnop"}' . str_repeat( 'x', 900 );
		$d    = Errors::from_http( 400, $body, array(), 'fake' )->get_error_data();
		$this->assertLessThanOrEqual( 500, strlen( $d['raw_code'] ) );
		$this->assertStringNotContainsString( 'sk-ant-TEST0123456789', $d['raw_code'] );
	}

	public function test_from_throwable() {
		$this->assertSame( Errors::NETWORK, Errors::from_throwable( new Http_Error( 'transport', 0, 'cURL error 6: could not resolve' ), 'p' )->get_error_code() );
		$this->assertSame( Errors::TIMEOUT, Errors::from_throwable( new Http_Error( 'transport', 0, 'cURL error 28: Operation timed out' ), 'p' )->get_error_code() );
		foreach ( array( 'forbidden_tools', 'insecure_url', 'bad_url', 'bad_method' ) as $c ) {
			$e = Errors::from_throwable( new Http_Error( $c ), 'p' );
			$this->assertSame( Errors::INTERNAL, $e->get_error_code() );
			$this->assertSame( $c, $e->get_error_data()['raw_code'] );
		}
		$e = Errors::from_throwable( new ConsentRequired( 'missing' ), 'p' );
		$this->assertSame( Errors::NOT_CONSENTED, $e->get_error_code() );
		$this->assertSame( 'missing', $e->get_error_data()['raw_code'] );
		$this->assertSame( Errors::INTERNAL, Errors::from_throwable( new \LogicException( 'boom' ), 'p' )->get_error_code() );
	}

	public function test_every_code_maps_to_catalogue() {
		$allowed_unknown = array( Errors::EXCLUDED ); // Mapped by WP-07 with the renderer.
		foreach ( Errors::ALL as $code ) {
			$cat = ErrorCatalogue::for_code( $code );
			if ( in_array( $code, $allowed_unknown, true ) ) {
				continue;
			}
			$this->assertNotSame( ErrorCatalogue::UNKNOWN, $cat, $code );
			$this->assertTrue( ErrorCatalogue::exists( $cat ), $code );
		}
		$this->assertSame( 'AI-AIP-015', ErrorCatalogue::for_code( Errors::BAD_REQUEST ) );
		$this->assertSame( 'AI-AIP-015', ErrorCatalogue::for_code( Errors::NOT_SUPPORTED ) );
		$this->assertSame( 'AI-RUN-001', ErrorCatalogue::for_code( Errors::PRICE_UNKNOWN ) );
		$this->assertSame( 'AI-RUN-008', ErrorCatalogue::for_code( Errors::NOT_CONSENTED ) );
	}

	public function test_make_message_from_catalogue() {
		$e = Errors::make( Errors::BUDGET_EXCEEDED, 'p', array( 'raw_code' => 'budget_run', 'remaining' => 5 ) );
		$this->assertSame( ErrorCatalogue::get( 'AI-RUN-001' )['admin_message'], $e->get_error_message() );
		$this->assertSame( 5, $e->get_error_data()['remaining'] );
		$this->assertFalse( $e->get_error_data()['retryable'] );
	}

	public function test_request_validate_and_tiers() {
		$r = new Request();
		$this->assertNull( $r->validate() );
		$r->tier = 'nope';
		$this->assertSame( Errors::BAD_REQUEST, $r->validate()->get_error_code() );
		$r->tier              = Tiers::DRAFT;
		$r->max_output_tokens = 0;
		$this->assertNotNull( $r->validate() );
		$r->max_output_tokens = 10;
		$r->json_schema       = array( 'type' => 'object' );
		$this->assertNotNull( $r->validate() );
		$r->schema_name = 'x';
		$this->assertNull( $r->validate() );
		$this->assertSame( Tiers::TRIAGE, Tiers::for_stage( 'digest' ) );
		$this->assertSame( Tiers::ANALYSIS, Tiers::for_stage( 'voice' ) );
		$this->assertSame( Tiers::ANALYSIS, Tiers::for_stage( 'outline' ) );
		$this->assertSame( Tiers::DRAFT, Tiers::for_stage( 'section' ) );
		$this->assertSame( Tiers::DRAFT, Tiers::for_stage( 'refine' ) );
	}

	public function test_value_objects_round_trip() {
		$r = Request::from_array( array( 'stage' => 'plan', 'run_id' => '3', 'temperature' => '0.5', 'model_override' => null, 'user_blocks' => array( array( 'text' => 'abcd' ) ), 'system' => 'xy' ) );
		$this->assertSame( 3, $r->run_id );
		$this->assertSame( 0.5, $r->temperature );
		$this->assertSame( 6, $r->chars() );
		$this->assertSame( 'plan', $r->to_array()['stage'] );
		$u = Usage::from_array( array( 'input' => 10, 'output' => -3, 'cached_read' => 2 ) );
		$this->assertSame( 0, $u->output );
		$this->assertSame( 12, $u->prompt_tokens() );
		$res        = new Result();
		$res->usage = $u;
		$this->assertSame( 10, $res->to_array()['usage']['input'] );
		$this->assertSame( 'other', Result::normalise_finish( 'stop_sequence' ) );
	}
}
