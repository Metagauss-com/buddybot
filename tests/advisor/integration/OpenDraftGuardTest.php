<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PlanTestCase.php';

use BuddyBot\Advisor\Apply\NewPostCreator;
use BuddyBot\Advisor\Authoring\DisclosureMeta;

/**
 * Open-AI-draft guard (WP-16a).
 *
 * @covers-req SUG-061
 */
class OpenDraftGuardTest extends PlanTestCase {

	private function drafts( $n ) {
		for ( $i = 0; $i < $n; $i++ ) {
			$pid = self::factory()->post->create( array( 'post_status' => 'draft' ) );
			DisclosureMeta::record(
				$pid,
				array(
					'type'          => 'new_post',
					'suggestion_id' => $i + 1,
				)
			);
		}
	}

	public function test_fifteen_open_drafts_give_zero_new_posts_and_one_log_row() {
		$this->seed_posts( 1 );
		$this->new_queries = array( 'solar battery', 'kayak paddle' );
		$st                = $this->part2( array() );
		$run               = $this->new_run( $st );
		$c                 = $this->predict( $st, $run )['candidates'];
		$this->drafts( 14 );
		$edited = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		DisclosureMeta::record( $edited, array( 'type' => 'edit_existing' ) );
		$this->assertSame( 14, NewPostCreator::open_ai_drafts() );
		$this->assertSame( 2, $st->plan->caps()['new'] > 0 ? 2 : 0 );
		$this->drafts( 1 );
		$this->assertSame( 15, NewPostCreator::open_ai_drafts() );
		$this->assertSame( 0, $st->plan->caps()['new'] );

		$data = $this->plan_json( $c )['json'];
		$plan = $st->plan->postprocess( (int) $run['id'], array(), array( 1 => array( 'data' => $data, 'skip' => array() ) ) );
		$news = array_values(
			array_filter(
				$plan['items'],
				static function ( $i ) {
					return 'per-run new post limit' === ( $i['skip_reason'] ?? '' );
				}
			)
		);
		$this->assertSame( 2, count( $news ) );
		$rows = array_values(
			array_filter(
				$st->logger->lines,
				static function ( $l ) {
					return 'AI-SUG-014' === ( $l[2]['code'] ?? '' );
				}
			)
		);
		$this->assertCount( 1, $rows );
		$this->assertSame( 'info', $rows[0][0] );

		add_filter( 'bbai_max_open_ai_drafts', $more = static fn() => 30 );
		$this->assertGreaterThan( 0, $st->plan->caps()['new'] );
		remove_filter( 'bbai_max_open_ai_drafts', $more );
	}
}
