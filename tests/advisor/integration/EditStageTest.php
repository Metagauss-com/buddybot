<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PlanTestCase.php';
require_once __DIR__ . '/EditValidatorTest.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Post_Blocks;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;
use BuddyBot\Advisor\Tests\Doubles\PipelineStack;
use BuddyBot\Advisor\Tests\Doubles\RunnerKit;

/**
 * Execute stage with edit items (WP-14 step 4): request shape, accept -> verify job enqueued,
 * repair once, consent payload level, post changed, builder-managed posts never sent.
 */
class EditStageTest extends PlanTestCase {

	/** Provider calls without verify calls (verify jobs are claimed even outside the run scope). */
	public static function drafts( array $calls ) {
		return array_values(
			array_filter(
				$calls,
				static function ( $c ) {
					return 'verify' !== $c->stage;
				}
			)
		);
	}

	protected function part3() {
		$kit      = new RunnerKit();
		$provider = new FakeProvider( array() );
		$self     = $this;
		$st       = new PipelineStack(
			$kit,
			$provider,
			false,
			true,
			function () use ( $self ) {
				return $self->registry();
			},
			true
		);
		$st->ent  = $kit->entitlement;
		$kit->runner->set_context_services( $kit->entitlement, null );
		return $st;
	}

	protected function run3( $st ) {
		return $st->kit->runs->create(
			array(
				'trigger_type' => 'manual',
				'mode'         => 'analysis',
				'status'       => 'queued',
				'scope_json'   => array( 'stages' => array( 'candidates', 'plan', 'execute' ) ),
			)
		);
	}

	private function blocks_for( $pid ) {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => "<!-- wp:paragraph -->\n<p>Widgets need care to last a long time and work well.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">How to clean</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Use a cloth and some water on the outer parts.</p>\n<!-- /wp:paragraph -->" . str_repeat( "\n\n<!-- wp:paragraph -->\n<p>Dry every part with care before you put the widget back together, and check the seals for wear and small cracks.</p>\n<!-- /wp:paragraph -->", 4 ) ), array( 'ID' => $pid ) );
		clean_post_cache( $pid );
	}

	private function edit_answer( $pid ) {
		$ix = Block_Index::build( get_post( $pid ) );
		foreach ( $ix as $n => $leaf ) {
			if ( 'core/paragraph' === $leaf['name'] ) {
				$op = EditValidatorTest::op( 'replace_block', $n, $leaf['hash'], '<p>Clean the widget parts with a soft cloth once a week and dry them well.</p>' );
				return array(
					'json'  => EditValidatorTest::answer( array( $op ) ),
					'usage' => array( 'input' => 2000, 'output' => 400 ),
				);
			}
		}
		return null;
	}

	protected function setup_run( $n = 2 ) {
		$this->seed_posts( $n );
		foreach ( $this->ids as $pid ) {
			$this->blocks_for( $pid );
		}
		$st   = $this->part3();
		$run  = $this->run3( $st );
		$pred = $this->predict( $st, $run )['candidates'];
		return array( $st, $run, $pred );
	}

	public function test_edit_items_call_draft_tier_and_enqueue_verify() {
		list( $st, $run, $pred ) = $this->setup_run();
		$st->provider->queue( $this->plan_json( $pred ) );
		$edits = 0;
		foreach ( $pred as $c ) {
			if ( 'new_post' !== $c['kind'] ) {
				$st->provider->queue( $this->edit_answer( (int) $c['post_id'] ) );
				++$edits;
			}
		}
		$this->assertGreaterThan( 0, $edits );
		$done  = $st->drain( (int) $run['id'] );
		$calls = self::drafts( $st->provider->calls() );
		$this->assertCount( 1 + $edits, $calls );
		$r = $calls[1];
		$this->assertSame( array( 'draft', 'generate', 'bbai_edit_v1', 4000 ), array( $r->tier, $r->stage, $r->schema_name, $r->max_output_tokens ) );
		$this->assertSame( 0.2, $r->temperature );
		$this->assertStringContainsString( 'TASK: EDIT OPERATIONS', $r->system );
		$this->assertStringNotContainsString( '{{', $r->system );
		$labels = array_column( $r->user_blocks, 'label' );
		$this->assertSame( array( 'OPPORTUNITY', 'METRICS', 'POST_BLOCKS' ), array_slice( $labels, 0, 3 ) );
		$this->assertSame( 'INSTRUCTION', end( $labels ) );
		$this->assertStringContainsString( 'Use a cloth', $r->user_blocks[2]['text'] );
		$jobs = array_merge( $st->kit->jobs->in_stage( (int) $run['id'], 'execute' ), $st->kit->jobs->in_stage( (int) $run['id'], 'verify' ) );
		$ver  = array_filter(
			$jobs,
			static function ( $j ) {
				return 'verify' === $j['stage'];
			}
		);
		$this->assertCount( $edits, $ver );
		$ex = array_values(
			array_filter(
				$jobs,
				static function ( $j ) {
					return 'execute' === $j['stage'] && 'succeeded' === $j['status'];
				}
			)
		);
		$this->assertCount( $edits, $ex );
		$res = $ex[0]['output_json']['result'];
		$this->assertSame( 'replace_block', $res['ops'][0]['op'] );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $res['ops'][0]['markup'] );
		$this->assertNotSame( 'failed', $done['status'] );
	}

	public function test_bad_hash_is_repaired_once() {
		list( $st, $run, $pred ) = $this->setup_run( 1 );
		$edit = array_values(
			array_filter(
				$pred,
				static function ( $c ) {
					return 'new_post' !== $c['kind'];
				}
			)
		);
		$this->assertNotEmpty( $edit );
		$pred = array( $edit[0] );
		$st->provider->queue( $this->plan_json( $pred ) );
		$bad                               = $this->edit_answer( (int) $edit[0]['post_id'] );
		$bad['json']['ops'][0]['block_hash'] = 'aaaaaaaaaaaa';
		$st->provider->queue( $bad );
		$st->provider->queue( $this->edit_answer( (int) $edit[0]['post_id'] ) );
		$st->drain( (int) $run['id'] );
		$calls = self::drafts( $st->provider->calls() );
		$this->assertCount( 3, $calls );
		$this->assertStringContainsString( 'target_hash_unknown', wp_json_encode( $calls[2]->user_blocks ) );
	}

	public function test_meta_only_level_sends_no_body_text() {
		$post = self::factory()->post->create_and_get( array( 'post_content' => "<!-- wp:paragraph -->\n<p>Secret body words here.</p>\n<!-- /wp:paragraph -->" ) );
		$full = Post_Blocks::render( $post, array( 'widget' ), 'excerpts' );
		$this->assertStringContainsString( 'Secret body words', $full['text'] );
		$meta = Post_Blocks::render( $post, array( 'widget' ), 'titles_urls_metrics' );
		$this->assertStringNotContainsString( 'Secret body words', $meta['text'] );
		$this->assertFalse( $meta['body_ops'] );
	}
}
