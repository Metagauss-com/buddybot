<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Digest cache: fresh key, cross-post copy, input_hash reuse, version bump.
 *
 * @covers-req DAT-030
 * @covers-req DAT-033
 * @covers-req DAT-034
 * @covers-req PIP-002
 */
class DigestCacheTest extends PipelineTestCase {

	private function analysis( $st ) {
		$run = $st->kit->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'status' => 'queued' ) );
		return $st->drain( (int) $run['id'] );
	}

	public function test_unchanged_post_creates_no_job_and_copy_is_free() {
		$a  = PipelineKit::post( PipelineKit::block_post() );
		$st = $this->stack( array( $this->ok() ), null, false );
		$this->analysis( $st );
		$this->assertCount( 1, $st->provider->calls() );
		$b   = PipelineKit::post( PipelineKit::block_post() );
		$st2 = $this->stack( array(), null, false );
		$run = $this->analysis( $st2 );
		$this->assertCount( 0, $st2->provider->calls() );
		$this->assertSame( 'completed', $run['status'] );
		$this->assertSame( 'fresh', $st2->digests->find( $b )['status'] );
		$this->assertSame( 0, (int) $st2->digests->find( $b )['tokens_in'] );
		$keys = array_column( $st2->kit->job_rows( $run['id'] ), 'item_key' );
		$this->assertNotContains( 'post:' . $a, $keys );
		$this->assertNotContains( 'post:' . $b, $keys, 'copied at page time' );
		$this->assertSame( 1, $run['stats_json']['digests_reused'] );
	}

	public function test_input_hash_reuse_from_older_run() {
		$a  = PipelineKit::post( PipelineKit::block_post() );
		$st = $this->stack( array( $this->ok() ), null, false );
		$this->analysis( $st );
		$st->digests->delete( $a );
		$st2 = $this->stack( array(), null, false );
		$this->analysis( $st2 );
		$this->assertCount( 0, $st2->provider->calls() );
		$this->assertSame( 'widget care', $st2->digests->find( $a )['digest_json']['llm']['primary_keyword'] );
	}

	public function test_changed_post_and_version_bump_change_hash() {
		$a  = PipelineKit::post( PipelineKit::block_post() );
		$st = $this->stack( array( $this->ok(), $this->ok( array( 'topic' => 'New' ) ) ), null, false );
		$this->analysis( $st );
		wp_update_post( array( 'ID' => $a, 'post_content' => PipelineKit::block_post() . "\n\n<!-- wp:paragraph -->\n<p>New text.</p>\n<!-- /wp:paragraph -->" ) );
		$this->analysis( $st );
		$this->assertCount( 2, $st->provider->calls() );
		$in = array( 'title' => 'x' );
		$this->assertNotSame( Job_Factory::input_hash( 'digest', $in ), hash( 'sha256', 'digest|1|2|' . Job_Factory::canonical_json( $in ) ) );
	}
}
