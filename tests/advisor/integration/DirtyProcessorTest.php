<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Dirty processing after the debounce.
 *
 * @covers-req JOB-040
 * @covers-req JOB-041
 * @covers-req DAT-034
 */
class DirtyProcessorTest extends PipelineTestCase {

	public function test_debounce_micro_run_fresh_and_budget() {
		$a   = PipelineKit::post( PipelineKit::block_post() );
		$b   = PipelineKit::post( PipelineKit::group_post() );
		$st  = $this->stack( array( $this->ok(), $this->ok(), $this->ok() ), null, false );
		$run = $st->kit->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'status' => 'queued' ) );
		$st->drain( (int) $run['id'] );
		$this->assertSame( 'fresh', $st->digests->find( $a )['status'] );
		for ( $i = 0; $i < 5; $i++ ) {
			$st->digests->mark_dirty( $a, 'updated' );
			$st->kit->clock->advance( 24 );
		}
		$later = static function ( $data ) {
			$data['post_modified_gmt'] = '2030-01-01 00:00:00';
			return $data;
		};
		add_filter( 'wp_insert_post_data', $later );
		wp_update_post( array( 'ID' => $a, 'post_content' => PipelineKit::block_post() . ' more' ) );
		remove_filter( 'wp_insert_post_data', $later );
		$st->digests->mark_dirty( $b, 'updated' );
		$out = $st->dirty->process( 5.0 );
		$this->assertSame( array( 0, 2 ), array( $out['processed'], $out['remaining'] ), 'inside the debounce' );
		$st->kit->clock->advance( 900 );
		$out = $st->dirty->process( 0.0 );
		$this->assertSame( 2, $out['remaining'], 'budget stop leaves rows dirty' );
		$this->assertSame( 'dirty', $st->digests->find( $a )['status'] );
		$out = $st->dirty->process( 5.0 );
		$this->assertSame( array( 2, 1, 1 ), array( $out['processed'], $out['fresh'], $out['queued'] ) );
		$this->assertSame( 'fresh', $st->digests->find( $b )['status'], 'unchanged -> fresh without AI' );
		$micro = $st->kit->runs->find_by_key( 'dirty:' . gmdate( 'Y-m-d', $st->kit->clock->now() ) . '-1' );
		$this->assertNotNull( $micro );
		$this->assertSame( array( 'refresh', 'publish' ), array( $micro['mode'], $micro['trigger_type'] ) );
		$jobs = array_column( $st->kit->job_rows( $micro['id'] ), 'item_key' );
		$this->assertSame( array( 'post:' . $a ), $jobs );
		$st->drain( (int) $micro['id'] );
		$this->assertCount( 3, $st->provider->calls() );
		$this->assertSame( 'fresh', $st->digests->find( $a )['status'] );
	}
}
