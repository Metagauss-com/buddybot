<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/BatchFakeProvider.php';

use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\BatchFakeProvider;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Economy mode: digests go through the WP-12 batch driver; an invalid batch result repairs as a
 * sync job.
 *
 * @covers-req PIP-044
 * @covers-req AIP-143
 * @covers-req JOB-125
 */
class DigestBatchTest extends PipelineTestCase {

	public function tear_down() {
		delete_option( Options::ECONOMY_MODE );
		parent::tear_down();
	}

	private function result( array $json ) {
		$r                = new Result();
		$r->json          = $json;
		$r->finish_reason = 'complete';
		$r->raw_text      = wp_json_encode( $json );
		return $r;
	}

	public function test_batch_submit_settle_and_sync_repair() {
		update_option( Options::ECONOMY_MODE, 1 );
		$a                            = PipelineKit::post( PipelineKit::block_post() );
		$b                            = PipelineKit::post( PipelineKit::group_post() );
		$p                            = new BatchFakeProvider( array( $this->ok() ) );
		$st                           = $this->stack( array(), $p, false );
		$st->kit->providers['anthropic'] = $p;
		$run                          = $st->kit->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'status' => 'queued' ) );
		$id                           = (int) $run['id'];
		for ( $i = 0; $i < 4; $i++ ) {
			$st->kit->runner->tick( 'cli' );
		}
		$this->assertCount( 1, $p->submitted );
		$this->assertCount( 2, $p->submitted[0] );
		$this->assertSame( 'digest', $p->submitted[0][0]->stage );
		$rows = array_filter(
			$st->kit->job_rows( $id ),
			function ( $r ) {
				return 'digest' === $r['stage'];
			}
		);
		$this->assertSame( array( 'awaiting_batch', 'awaiting_batch' ), array_values( array_column( $rows, 'status' ) ) );
		$this->assertCount( 0, $p->calls(), 'no sync call while batched' );
		$ids = array_values( array_column( $rows, 'id', 'item_key' ) );
		$p->state   = 'ended';
		$p->results = array(
			'j' . $rows[ array_keys( $rows )[0] ]['id'] => $this->result( PipelineKit::digest() ),
			'j' . $rows[ array_keys( $rows )[1] ]['id'] => $this->result( PipelineKit::digest( array( 'content_type' => 'poem' ) ) ),
		);
		$run = $st->drain( $id );
		$this->assertSame( 'completed', $run['status'] );
		$this->assertSame( 'fresh', $st->digests->find( $a )['status'] );
		$this->assertSame( 'fresh', $st->digests->find( $b )['status'] );
		$calls = $p->calls();
		$this->assertCount( 1, $calls, 'repair ran as one sync call' );
		$this->assertSame( 'repair', $calls[0]->purpose_kind );
		$this->assertCount( 2, $ids );
	}
}
