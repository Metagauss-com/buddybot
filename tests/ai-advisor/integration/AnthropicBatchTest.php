<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/AdapterKit.php';

use BuddyBot\Advisor\Providers\Batch\Anthropic_Batch;
use BuddyBot\Advisor\Providers\Batch_Handle;
use BuddyBot\Advisor\Providers\Batch_Status;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Tests\Doubles\AdapterKit;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * Anthropic Message Batches over recorded-shape http_sequence fixtures.
 *
 * @covers-req AIP-143
 * @covers-req AIP-144
 * @covers-req JOB-122
 * @covers-req JOB-125
 */
class AnthropicBatchTest extends ProviderTestCase {

	private function fx( $name ) {
		return json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/ai/anthropic_batch/' . $name . '.json' ), true );
	}

	private function requests( array $fx ) {
		return array_map( array( Request::class, 'from_array' ), $fx['requests'] );
	}

	private function handle( array $ids = array( 'r1', 'r2' ) ) {
		$h                = new Batch_Handle();
		$h->provider      = 'anthropic';
		$h->id            = 'msgbatch_TEST0001';
		$h->submitted_gmt = gmdate( 'Y-m-d H:i:s' );
		foreach ( $ids as $id ) {
			$h->custom_ids[ $id ] = array( 0, 'claude-haiku-5-5' );
		}
		return $h;
	}

	public function test_submit_reserves_each_request_as_batch_before_post() {
		$fx  = $this->fx( 'submit_ok' );
		$kit = new AdapterKit( 'anthropic', AdapterKit::items( $fx ) );
		$h   = $kit->provider->submit_batch( $this->requests( $fx ) );
		$this->assertInstanceOf( Batch_Handle::class, $h );
		$this->assertSame( 'msgbatch_TEST0001', $h->id );
		$this->assertSame( '', $kit->sequence_mismatch( $fx ) );
		$rows = $this->rows( 31 );
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'reserved', $row['status'] );
			$this->assertSame( '1', (string) $row['is_batch'] );
		}
		$this->assertSame( array( 'r1', 'r2' ), array_keys( $h->custom_ids ) );
		$body = $kit->body();
		$this->assertSame( array( 'r1', 'r2' ), array_column( $body['requests'], 'custom_id' ) );
		// Params are the sync body (same builder as Anthropic_Provider::do_complete()).
		$this->assertSame( 'claude-haiku-5-5', $body['requests'][0]['params']['model'] );
		$this->assertArrayNotHasKey( 'temperature', $body['requests'][0]['params'] );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}

	public function test_failed_submit_voids_reservations() {
		$fx  = $this->fx( 'submit_401' );
		$kit = new AdapterKit( 'anthropic', AdapterKit::items( $fx ) );
		$out = $kit->provider->submit_batch( $this->requests( $fx ) );
		$this->assertSame( Errors::AUTH, $out->get_error_code() );
		foreach ( $this->rows( 31 ) as $row ) {
			$this->assertSame( 'void', $row['status'] );
		}
		$this->assertStringNotContainsString( AdapterKit::KEYS['anthropic'], wp_json_encode( $out->get_error_data() ) );
	}

	public function test_budget_stop_submits_nothing() {
		$fx = $this->fx( 'submit_budget_stop' );
		update_option(
			'dpwap_ai_budget',
			array(
				'run_cap_micros'   => 1,
				'day_cap_micros'   => 1,
				'month_cap_micros' => 1,
			)
		);
		$kit = new AdapterKit( 'anthropic', array() );
		$out = $kit->provider->submit_batch( $this->requests( $fx ) );
		$this->assertSame( Errors::BUDGET_EXCEEDED, $out->get_error_code() );
		$this->assertCount( 0, $kit->calls );
		$this->assertCount( 0, $this->rows( 31 ) );
		delete_option( 'dpwap_ai_budget' );
	}

	public function test_refusals_before_any_call() {
		$kit  = new AdapterKit( 'anthropic', array() );
		$base = $this->fx( 'submit_ok' )['requests'][0];
		$bad  = array(
			'stage'     => array( array_merge( $base, array( 'stage' => 'section' ) ) ),
			'custom_id' => array( array_merge( $base, array( 'custom_id' => 'bad id!' ) ) ),
			'duplicate' => array( $base, $base ),
			'too_many'  => array_fill( 0, Anthropic_Batch::MAX_REQUESTS + 1, $base ),
		);
		$this->assertSame( Errors::NOT_SUPPORTED, $kit->provider->submit_batch( array_map( array( Request::class, 'from_array' ), $bad['stage'] ) )->get_error_code() );
		foreach ( array( 'custom_id', 'duplicate', 'too_many' ) as $k ) {
			$this->assertSame( Errors::BAD_REQUEST, $kit->provider->submit_batch( array_map( array( Request::class, 'from_array' ), $bad[ $k ] ) )->get_error_code(), $k );
		}
		$this->assertCount( 0, $kit->calls );
		$this->assertCount( 0, $this->rows( 31 ) );
	}

	public function test_poll_states() {
		foreach ( array( 'poll_in_progress', 'poll_ended' ) as $name ) {
			$fx  = $this->fx( $name );
			$kit = new AdapterKit( 'anthropic', AdapterKit::items( $fx ) );
			$st  = $kit->provider->poll_batch( $this->handle() );
			$this->assertInstanceOf( Batch_Status::class, $st );
			$this->assertSame( $fx['expect']['state'], $st->state );
			$this->assertSame( $fx['expect']['counts'], $st->counts );
			$this->assertSame( '', $kit->sequence_mismatch( $fx ) );
			$this->assertLessThanOrEqual( 10, $kit->calls[0][1]['timeout'] );
		}
	}

	public function test_poll_abandoned_after_48_hours_without_a_call() {
		$fx  = $this->fx( 'poll_abandoned' );
		$kit = new AdapterKit( 'anthropic', array() );
		$kit->provider->set_batch_clock(
			function () use ( $fx ) {
				return time() + $fx['now_offset'];
			}
		);
		$this->assertSame( 'expired', $kit->provider->poll_batch( $this->handle() )->state );
		$this->assertCount( 0, $kit->calls );
	}

	public function test_fetch_mixed_settles_and_voids_per_line() {
		$fx  = $this->fx( 'fetch_mixed' );
		$kit = new AdapterKit( 'anthropic', AdapterKit::items( $fx ) );
		$h   = $kit->provider->submit_batch( $this->requests( $fx ) );
		$this->assertInstanceOf( Batch_Handle::class, $h );
		$out = $kit->provider->fetch_batch_results( $h );
		$this->assertSame( '', $kit->sequence_mismatch( $fx ) );
		foreach ( $fx['expect']['results'] as $cid => $want ) {
			if ( 'settled' === $want ) {
				$this->assertInstanceOf( Result::class, $out[ $cid ] );
				$this->assertSame( array( 'ok' => true, 'note' => 'fine' ), $out[ $cid ]->json );
			} else {
				$this->assertSame( $want, $out[ $cid ]->get_error_code(), $cid );
			}
		}
		$repo = new LedgerRepository();
		foreach ( $fx['expect']['ledger'] as $cid => $status ) {
			$row = $repo->find( (int) $h->custom_ids[ $cid ][0] );
			$this->assertSame( $status, $row['status'], $cid );
			$this->assertSame( '1', (string) $row['is_batch'] );
		}
		// Settled at batch prices: 50 in x $0.05/MTok + 10 out x $0.25/MTok = 2.5 + 2.5 micros -> 5.
		$settled = $repo->find( (int) $h->custom_ids['r1'][0] );
		$this->assertSame( 5, (int) $settled['cost_micros'] );
		// A fresh batch reservation survives void_stale (AIP-144: kept 48 h).
		( new Ledger_Writer( $repo, new \BuddyBot\Advisor\Providers\Catalogue() ) )->void_stale( time() + 3600 );
		$this->assertSame( 'reserved', $repo->find( (int) $h->custom_ids['r6'][0] )['status'] );
	}

	public function test_foreign_results_url_refused() {
		$fx  = $this->fx( 'fetch_foreign_results_url' );
		$kit = new AdapterKit( 'anthropic', AdapterKit::items( $fx ) );
		$out = $kit->provider->fetch_batch_results( $this->handle() );
		$this->assertSame( Errors::BAD_REQUEST, $out->get_error_code() );
		$this->assertSame( 'results_url', $out->get_error_data()['raw_code'] );
		$this->assertCount( 1, $kit->calls );
	}

	public function test_capabilities_batch_true_others_false() {
		$this->assertTrue( ( new AdapterKit( 'anthropic' ) )->provider->capabilities()->batch );
		foreach ( array( 'openai', 'gemini', 'compat' ) as $id ) {
			$p = ( new AdapterKit( $id ) )->provider;
			$this->assertFalse( $p->capabilities()->batch, $id );
			$this->assertSame( Errors::NOT_SUPPORTED, $p->submit_batch( array() )->get_error_code(), $id );
		}
	}
}
