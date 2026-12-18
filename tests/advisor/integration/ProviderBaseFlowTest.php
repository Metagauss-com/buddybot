<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';

use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Circuit_Breaker;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;

/**
 * Provider_Base::complete() against the real ledger (AIP-002, 005, 110..113, 120, 162; JOB-153).
 *
 * @covers-req AIP-002
 * @covers-req AIP-005
 * @covers-req AIP-111
 * @covers-req AIP-112
 * @covers-req AIP-120
 * @covers-req AIP-162
 * @covers-req JOB-153
 */
class ProviderBaseFlowTest extends ProviderTestCase {

	const PROMPT = 'SECRET PROMPT TEXT 7f3a';

	/** @var NullLogger */
	private $log;

	public function set_up() {
		parent::set_up();
		$this->log = new NullLogger();
	}

	private function fake( $queue, $opts = array() ) {
		return new FakeProvider( $queue, $opts + array( 'logger' => $this->log ) );
	}

	private function req( $extra = array() ) {
		return Request::from_array(
			$extra + array(
				'run_id'            => 21,
				'job_id'            => 5,
				'stage'             => 'section',
				'tier'              => 'draft',
				'system'            => self::PROMPT,
				'user_blocks'       => array( array( 'text' => str_repeat( 'word ', 200 ) ) ),
				'max_output_tokens' => 1000,
			)
		);
	}

	public function test_success_settles_one_row_and_logs_no_text() {
		$p   = $this->fake( array( array( 'text' => 'RESPONSE TEXT 9b2c', 'usage' => array( 'input' => 300, 'output' => 200 ), 'request_id' => 'req_1' ) ) );
		$out = $p->complete( $this->req() );
		$this->assertInstanceOf( Result::class, $out );
		$rows = $this->rows( 21 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'settled', $rows[0]['status'] );
		$this->assertSame( 'claude-sonnet-5-5', $rows[0]['model'] );
		$this->assertSame( 'execute', $rows[0]['purpose'] );
		$this->assertSame( ( new Catalogue() )->version(), $rows[0]['price_version'] );
		$this->assertSame( (string) $out->cost_micros, $rows[0]['cost_micros'] );
		$this->assertFalse( $out->meta['downgraded'] );
		$dump = wp_json_encode( $this->log->lines ) . wp_json_encode( $rows );
		$this->assertStringNotContainsString( self::PROMPT, $dump );
		$this->assertStringNotContainsString( 'RESPONSE TEXT', $dump );
		$this->assertSame( 'info', $this->log->lines[0][0] );
		$this->assertSame( 'provider', $this->log->lines[0][2]['channel'] );
	}

	public function test_error_with_usage_counts_as_failed_row() {
		$p   = $this->fake( array( array( 'error' => Errors::TRUNCATED, 'usage' => array( 'input' => 300, 'output' => 1000 ) ) ) );
		$out = $p->complete( $this->req() );
		$this->assertSame( Errors::TRUNCATED, $out->get_error_code() );
		$rows = $this->rows( 21 );
		$this->assertSame( 'failed', $rows[0]['status'] );
		$this->assertGreaterThan( 0, (int) $rows[0]['cost_micros'] );
		$this->assertSame( (int) $rows[0]['cost_micros'], $this->repo->sum_for_run( 21, 'usd_micros' ) );
		$this->assertSame( 'warning', $this->log->lines[0][0] );
		$this->assertSame( 'AI-AIP-006', $this->log->lines[0][2]['code'] );
	}

	public function test_error_without_usage_voids_and_retryable_counts_for_breaker() {
		$p = $this->fake( array( array( 'error' => Errors::OVERLOADED ) ) );
		$p->complete( $this->req() );
		$this->assertSame( 'void', $this->rows( 21 )[0]['status'] );
		$this->assertSame( 1, ( new Circuit_Breaker() )->state( 'anthropic' )['failures'] );
	}

	public function test_budget_stop_writes_no_row_and_never_calls_adapter() {
		update_option( Options::BUDGET, array( 'run_cap_micros' => 1 ) );
		$p   = $this->fake( array( array( 'text' => 'x' ) ) );
		$out = $p->complete( $this->req() );
		$this->assertSame( Errors::BUDGET_EXCEEDED, $out->get_error_code() );
		$this->assertSame( 'budget_run', $out->get_error_data()['raw_code'] );
		$this->assertSame( array(), $p->calls() );
		$this->assertSame( array(), $this->rows( 21 ) );
	}

	public function test_consent_without_provider_writes_nothing() {
		ConsentGate::save( 1, array( 'openai' ), array( 'titles' ), 'titles_urls_metrics' );
		$p = $this->fake( array( array( 'text' => 'x' ) ) );
		$this->assertSame( Errors::NOT_CONSENTED, $p->complete( $this->req() )->get_error_code() );
		$this->assertSame( array(), $p->calls() );
		$this->assertSame( array(), $this->rows( 21 ) );
	}

	public function test_open_circuit_returns_overloaded_with_retry_after() {
		$cb = new Circuit_Breaker();
		for ( $i = 0; $i < 5; $i++ ) {
			$cb->failure( 'anthropic' );
		}
		$p   = $this->fake( array( array( 'text' => 'x' ) ) );
		$out = $p->complete( $this->req() );
		$this->assertSame( Errors::OVERLOADED, $out->get_error_code() );
		$this->assertSame( 'circuit_open', $out->get_error_data()['raw_code'] );
		$this->assertGreaterThan( 0, $out->get_error_data()['retry_after'] );
		$this->assertSame( array(), $this->rows( 21 ) );
	}

	public function test_downgrade_uses_cheaper_model_and_marks_meta() {
		$p     = $this->fake( array( array( 'text' => 'ok', 'usage' => array( 'input' => 10, 'output' => 10 ) ) ) );
		$opus  = $p->estimate_cost( $this->req( array( 'model_override' => 'claude-opus-5-5' ) ) );
		$son   = $p->estimate_cost( $this->req( array( 'model_override' => 'claude-sonnet-5-5' ) ) );
		$this->assertGreaterThan( $son->max_micros, $opus->max_micros );
		update_option( Options::BUDGET, array( 'run_cap_micros' => intdiv( $opus->max_micros + $son->max_micros, 2 ) ) );
		$out = $p->complete( $this->req( array( 'model_override' => 'claude-opus-5-5' ) ) );
		$this->assertInstanceOf( Result::class, $out );
		$this->assertTrue( $out->meta['downgraded'] );
		$this->assertSame( array( 'budget_downgraded' ), array_column( $out->meta['budget_notices'], 'key' ) );
		$this->assertSame( 'claude-sonnet-5-5', $this->rows( 21 )[0]['model'] );
		$this->assertSame( 'claude-sonnet-5-5', $out->model );
	}

	public function test_max_output_clamped_to_model() {
		$p = $this->fake( array( array( 'text' => 'ok' ) ) );
		$r = $p->complete( $this->req( array( "max_output_tokens" => 99999999 ) ) );
		$this->assertNotWPError( $r, is_wp_error( $r ) ? $r->get_error_code() . " " . $r->get_error_data()["raw_code"] : "" );
		$max = ( new Catalogue() )->model( 'anthropic', 'claude-sonnet-5-5' )->max_output;
		$this->assertSame( 128000, $max );
		$this->assertSame( $max, $p->calls()[0]->max_output_tokens );
	}

	public function test_estimate_cost_ranges() {
		$e = $this->fake( array() )->estimate_cost( $this->req() );
		$this->assertTrue( $e->price_known );
		$this->assertGreaterThanOrEqual( $e->expected_micros, $e->max_micros );
		$this->assertGreaterThanOrEqual( $e->low_micros, $e->expected_micros );
		// claude-sonnet/haiku rows are reasoning models since WP-07: +50 % output.
		$this->assertSame( 1500, $e->tokens_out );
		// chars/4 x 1.3 (anthropic heuristic): (23 + 1000) chars.
		$this->assertSame( (int) ceil( ceil( 1023 / 4 ) * 1.3 ), $e->tokens_in );
	}
}
