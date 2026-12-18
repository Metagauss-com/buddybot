<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Voice stage: valid profile, term filter, repair, fallback, truncation, too few posts, send mode.
 *
 * @covers-req PIP-053
 * @covers-req PIP-054
 * @covers-req PIP-056
 * @covers-req NFR-040
 */
class VoiceStageTest extends PipelineTestCase {

	private function vok( array $over = array() ) {
		return array(
			'json'  => PipelineKit::voice( $over ),
			'usage' => array( 'input' => 900, 'output' => 300 ),
		);
	}

	private function analysis( array $queue, $posts = 4 ) {
		for ( $i = 0; $i < $posts; $i++ ) {
			PipelineKit::voice_post( 10 + $i, array( 'post_category' => array( self::factory()->category->create() ) ) );
		}
		$st  = $this->stack( $queue );
		$run = $st->kit->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'status' => 'queued' ) );
		$run = $st->drain( (int) $run['id'] );
		return array( $st, $run );
	}

	private function profile_job( $st, $run ) {
		return $this->job( $st, $run['id'], 'voice:default' );
	}

	public function test_valid_profile_saved_and_unknown_term_dropped() {
		$terms                 = array(
			array(
				'term' => 'Widget',
				'note' => 'n',
			),
			array(
				'term' => 'gizmo',
				'note' => 'n',
			),
		);
		list( $st, $run )      = $this->analysis( array( $this->vok( array( 'preferred_terms' => $terms ) ) ) );
		$this->assertSame( 'completed', $run['status'] );
		$calls = $st->provider->calls();
		$this->assertCount( 1, $calls );
		$r = $calls[0];
		$this->assertSame( array( 'analysis', 'voice', 'dpwap_voice_v1', 1800 ), array( $r->tier, $r->stage, $r->schema_name, $r->max_output_tokens ) );
		$labels = $this->labels( $r );
		$this->assertSame( array( 'EXCERPTS', 'EXCERPTS', 'EXCERPTS', 'EXCERPTS', 'METRICS', 'INSTRUCTION' ), $labels );
		$this->assertGreaterThan( 0, $r->user_blocks[0]['post_id'] );
		$this->assertFalse( $r->user_blocks[4]['untrusted'] );
		$this->assertStringContainsString( 'TASK: VOICE PROFILE', $r->system );
		$rec = $st->voice ? get_option( 'dpwap_ai_voice_default' ) : null;
		$this->assertSame( array( 'model', 1 ), array( $rec['source'], $rec['version'] ) );
		$this->assertSame( array( 'Widget' ), array_column( $rec['model']['preferred_terms'], 'term' ) );
		$this->assertSame( array( "in today's world" ), $rec['model']['avoid_phrases'] );
		$this->assertCount( 3, $rec['anchors'] );
		$this->assertCount( 4, $rec['sample_post_ids'] );
		$this->assertSame( 'model', $run['stats_json']['voice'] );
		$this->assertSame( 'profile', $this->ledger( $run['id'] )[0]['purpose'] );
		$this->assertSame( 'succeeded', $this->profile_job( $st, $run )['status'] );
	}

	public function test_url_rule_repairs_and_double_failure_falls_back() {
		$bad              = $this->vok( array( 'do_rules' => array( 'Link to https://example.test/ often.', 'Use short sentences.', 'Say you.' ) ) );
		list( $st, $run ) = $this->analysis( array( $bad, $this->vok() ) );
		$this->assertCount( 2, $st->provider->calls() );
		$this->assertContains( 'VALIDATION_ERRORS', $this->labels( $st->provider->calls()[1] ) );
		$this->assertSame( 'model', get_option( 'dpwap_ai_voice_default' )['source'] );
		delete_option( 'dpwap_ai_voice_default' );
		PipelineKit::wipe_posts();
		list( $st, $run ) = $this->analysis( array( $bad, $bad ) );
		$this->assertCount( 2, $st->provider->calls() );
		$job = $this->profile_job( $st, $run );
		$this->assertSame( 'succeeded', $job['status'] );
		$this->assertSame( 'php_only', json_decode( $job['output_json'], true )['result']['source'] );
		$this->assertSame( 'php_only', get_option( 'dpwap_ai_voice_default' )['source'] );
		$this->assertSame( 'php_only', $run['stats_json']['voice'] );
		$this->assertSame( 'completed', $run['status'] );
	}

	public function test_truncation_line_and_too_few_posts() {
		list( $st, $run ) = $this->analysis( array( array( 'finish_reason' => 'max_tokens' ), $this->vok() ) );
		$calls            = $st->provider->calls();
		$this->assertCount( 2, $calls );
		$this->assertStringContainsString( 'Keep preferred_terms to at most 5 items and structure_habits to at most 3.', end( $calls[1]->user_blocks )['text'] );
		delete_option( 'dpwap_ai_voice_default' );
		PipelineKit::wipe_posts();
		list( $st, $run ) = $this->analysis( array(), 2 );
		$this->assertCount( 0, $st->provider->calls() );
		$this->assertSame( 'php_only', get_option( 'dpwap_ai_voice_default' )['source'] );
		$this->assertSame( 'too_few_posts', json_decode( $this->profile_job( $st, $run )['output_json'], true )['result']['reason'] );
	}

	public function test_send_mode_titles_only_uses_php_profile_and_fresh_profile_skips() {
		$this->consent( 'titles_urls_metrics' );
		list( $st, $run ) = $this->analysis( array() );
		$this->assertCount( 0, $st->provider->calls() );
		$this->assertSame( 'php_only', get_option( 'dpwap_ai_voice_default' )['source'] );
		$run2 = $st->kit->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'status' => 'queued' ) );
		$run2 = $st->drain( (int) $run2['id'] );
		$this->assertNull( $this->profile_job( $st, $run2 ), 'profile still fresh: no job' );
		$this->assertSame( 'skipped', $run2['stats_json']['voice'] );
	}
}
