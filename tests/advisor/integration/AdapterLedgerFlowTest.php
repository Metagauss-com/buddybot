<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';

use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;

/**
 * Adapters through the real Provider_Base and ledger.
 *
 * @covers-req AIP-120
 * @covers-req AIP-162
 * @covers-req TST-010
 */
class AdapterLedgerFlowTest extends ProviderTestCase {

	private function run_fixture( $id, $name ) {
		$fx  = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/' . $id . '/' . $name . '.json' ), true );
		$kit = new AdapterKit( $id, array( AdapterKit::item( $fx ) ) );
		$out = $kit->provider->complete( Request::from_array( $fx['request'] ) );
		return array( $out, $this->rows( $fx['request']['run_id'] ) );
	}

	public function test_success_settles_one_row_with_answering_model_tokens_and_request_id() {
		list( $out, $rows ) = $this->run_fixture( 'anthropic', 'success_cached' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'settled', $rows[0]['status'] );
		$this->assertSame( 'claude-haiku-5-5', $rows[0]['model'] );
		$this->assertSame( '20', $rows[0]['tokens_in'] );
		$this->assertSame( '1500', $rows[0]['tokens_cache_read'] );
		$this->assertSame( '300', $rows[0]['tokens_cache_write'] );
		$this->assertSame( 'req_TEST0001', $rows[0]['request_id'] );
		$this->assertSame( (int) $rows[0]['cost_micros'], $out->cost_micros );

		list( $out, $rows ) = $this->run_fixture( 'openai', 'reasoning_usage' );
		$this->assertSame( 'gpt-6-luna', $rows[0]['model'] );
		$this->assertSame( '1076', $rows[0]['tokens_in'] );
		$this->assertSame( '1024', $rows[0]['tokens_cache_read'] );
		$this->assertSame( '300', $rows[0]['tokens_out'] );
		$this->assertSame( '256', $rows[0]['tokens_reasoning'] );
		$this->assertSame( 'req_TEST0002', $rows[0]['request_id'] );
	}

	public function test_429_without_usage_voids_the_reservation() {
		foreach ( array( array( 'anthropic', '429_retry_after' ), array( 'openai', '429_insufficient_quota' ) ) as $c ) {
			list( $out, $rows ) = $this->run_fixture( $c[0], $c[1] );
			$this->assertInstanceOf( \WP_Error::class, $out );
			$this->assertSame( 'void', $rows[ count( $rows ) - 1 ]['status'] );
		}
	}

	public function test_truncated_is_settled_and_returned_as_result() {
		foreach ( array( 'anthropic', 'openai' ) as $id ) {
			list( $out, $rows ) = $this->run_fixture( $id, 'truncated' );
			$this->assertSame( 'truncated', $out->finish_reason );
			$this->assertNull( $out->json );
			$this->assertSame( 'settled', $rows[0]['status'] );
			$this->assertSame( '400', $rows[0]['tokens_out'] );
		}
	}
}
