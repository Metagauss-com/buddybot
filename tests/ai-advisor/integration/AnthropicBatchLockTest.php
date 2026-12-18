<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';

use BuddyBot\Advisor\Providers\Batch_Handle;
use BuddyBot\Advisor\Providers\Budget_Lock;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Cost_Estimate;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;

/**
 * Batch budget block under the run's budget lock with one confirm (D-089 item 4, AIP-143).
 *
 * @covers-req AIP-143
 * @covers-req AIP-112
 * @covers-req JOB-122
 */
class AnthropicBatchLockTest extends ProviderTestCase {

	private function fx( $name ) {
		return json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/anthropic_batch/' . $name . '.json' ), true );
	}

	private function requests( array $fx ) {
		return array_map( array( Request::class, 'from_array' ), $fx['requests'] );
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		delete_option( 'dpwap_ai_budget' );
		parent::tear_down();
	}

	public function test_held_lock_returns_budget_locked_without_reservation_or_call() {
		$other = new Budget_Lock();
		$this->assertNotNull( $other->try_acquire( 31 ) );
		$fx  = $this->fx( 'submit_ok' );
		$kit = new AdapterKit( 'anthropic', AdapterKit::items( $fx ) );
		$out = $kit->provider->submit_batch( $this->requests( $fx ) );
		$this->assertSame( Errors::RATE_LIMIT, $out->get_error_code() );
		$this->assertSame( 'budget_locked', $out->get_error_data()['raw_code'] );
		$this->assertSame( 5, $out->get_error_data()['retry_after'] );
		$this->assertCount( 0, $kit->calls );
		$this->assertCount( 0, $this->rows( 31 ) );
	}

	public function test_mixed_run_ids_refused() {
		$fx                           = $this->fx( 'submit_ok' );
		$fx['requests'][1]['run_id'] = 32;
		$kit                          = new AdapterKit( 'anthropic', array() );
		$out                          = $kit->provider->submit_batch( $this->requests( $fx ) );
		$this->assertSame( Errors::BAD_REQUEST, $out->get_error_code() );
		$this->assertSame( 'batch_mixed_runs', $out->get_error_data()['raw_code'] );
		$this->assertCount( 0, $kit->calls );
		$this->assertCount( 0, $this->rows( 31 ) );
	}

	public function test_confirm_failure_voids_every_batch_reservation() {
		update_option( 'dpwap_ai_budget', array( 'day_cap_micros' => 100000000 ) );
		$done = false;
		add_filter(
			'query',
			function ( $sql ) use ( &$done ) {
				if ( ! $done && false !== strpos( $sql, 'INSERT' ) && false !== strpos( $sql, 'dpwap_ai_ledger' ) ) {
					$done = true;
					// A concurrent run reserves between our check and our confirm.
					$cat                = new Catalogue();
					$w                  = new Ledger_Writer( $this->repo, $cat );
					$e                  = new Cost_Estimate();
					$e->model           = 'claude-haiku-5-5';
					$e->expected_micros = 900000000;
					$e->max_micros      = 900000000;
					$e->low_micros      = 900000000;
					$e->tokens_in       = 10;
					$e->tokens_out      = 10;
					$w->reserve( Request::from_array( array( 'run_id' => 99, 'stage' => 'digest', 'tier' => 'triage' ) ), $cat->model( 'anthropic', 'claude-haiku-5-5' ), 'anthropic', $e );
				}
				return $sql;
			}
		);
		$fx  = $this->fx( 'submit_ok' );
		$kit = new AdapterKit( 'anthropic', AdapterKit::items( $fx ) );
		$out = $kit->provider->submit_batch( $this->requests( $fx ) );
		$this->assertTrue( $done );
		$this->assertSame( Errors::BUDGET_EXCEEDED, $out->get_error_code() );
		$this->assertSame( 'budget_day', $out->get_error_data()['raw_code'] );
		$this->assertCount( 0, $kit->calls );
		$rows = $this->rows( 31 );
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'void', $row['status'] );
		}
		$this->assertNull( ( new \BuddyBot\Advisor\Storage\Repository\LockRepository() )->read_fresh( Budget_Lock::name( 31 ) ), 'lock released' );
	}

	public function test_success_path_unchanged_and_lock_released() {
		$fx  = $this->fx( 'submit_ok' );
		$kit = new AdapterKit( 'anthropic', AdapterKit::items( $fx ) );
		$h   = $kit->provider->submit_batch( $this->requests( $fx ) );
		$this->assertInstanceOf( Batch_Handle::class, $h );
		$this->assertCount( 2, $this->rows( 31 ) );
		$this->assertNull( ( new \BuddyBot\Advisor\Storage\Repository\LockRepository() )->read_fresh( Budget_Lock::name( 31 ) ) );
		$this->assertEquals( $h, Batch_Handle::from_array( $h->to_array() ) );
	}
}
