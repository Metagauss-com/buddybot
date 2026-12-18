<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PlanTestCase.php';

use BuddyBot\Advisor\Pipeline\Stages\Plan_Stage;

/**
 * @covers-req PIP-070
 * @covers-req PIP-071
 * @covers-req PIP-072
 * @covers-req PIP-073
 */
class PlanValidationTest extends PlanTestCase {

	private function ctx_for( $st, $run ) {
		$pred  = $this->predict( $st, $run );
		$stats = array(
			'candidates' => $pred['candidates'],
			'evidence'   => $pred['evidence'],
		);
		return array( $pred['candidates'], array( 'plan' => Plan_Stage::semantic_context( $stats, array_column( $pred['candidates'], 'candidate_id' ) ) ) );
	}

	private function rules( array $data, array $ctx ) {
		return array_column( Plan_Stage::semantic( $data, $ctx )['errors'], 'rule' );
	}

	public function test_each_semantic_rule() {
		$this->seed_posts( 2 );
		$st             = $this->part2( array() );
		$run            = $this->new_run( $st );
		list( $c, $ctx ) = $this->ctx_for( $st, $run );
		$ok             = $this->plan_json( $c )['json'];
		$this->assertSame( array(), $this->rules( $ok, $ctx ) );

		$bad                                     = $ok;
		$bad['opportunities'][1]['candidate_id'] = $c[0]['candidate_id'];
		$r                                       = $this->rules( $bad, $ctx );
		$this->assertContains( 'duplicate', $r );
		$this->assertContains( 'missing_id', $r );

		$bad                                      = $ok;
		$bad['opportunities'][0]['primary_query'] = 'invented query';
		$this->assertContains( 'unknown_query', $this->rules( $bad, $ctx ) );

		$bad                                      = $ok;
		$bad['opportunities'][0]['evidence_refs'] = array( 'E9' );
		$this->assertContains( 'unknown_key', $this->rules( $bad, $ctx ) );

		$bad                                         = $ok;
		$bad['opportunities'][0]['overlap_post_ids'] = array( 987654 );
		$this->assertContains( 'not_eligible', $this->rules( $bad, $ctx ) );

		$bad                                 = $ok;
		$bad['opportunities'][1]['priority'] = 1;
		$this->assertContains( 'duplicate', $this->rules( $bad, $ctx ) );

		$bad                  = $ok;
		$bad['admin_summary'] = 'We found 4,321 problems.';
		$this->assertContains( 'number_not_in_evidence', $this->rules( $bad, $ctx ) );

		$bad                                  = $ok;
		$bad['opportunities'][0]['action']    = 'merge';
		$bad['opportunities'][0]['merge_into_post_id'] = 424242;
		$this->assertContains( 'unknown_post', $this->rules( $bad, $ctx ) );
	}

	public function test_new_post_cap_and_duplicate_review() {
		$this->seed_posts( 1 );
		$this->new_queries = array( 'solar battery', 'kayak paddle' );
		$st                = $this->part2( array() );
		$run               = $this->new_run( $st );
		$c                 = $this->predict( $st, $run )['candidates'];
		$kinds             = array_column( $c, 'kind', 'candidate_id' );
		$this->assertSame( 2, count( array_keys( $kinds, 'new_post', true ) ) );
		add_filter(
			'bbai_max_new_posts_per_run',
			function () {
				return 1;
			}
		);
		$over = array();
		foreach ( $c as $cand ) {
			if ( 'new_post' === $cand['kind'] ) {
				$over[ $cand['candidate_id'] ] = array( 'overlap_post_ids' => array( $this->ids[0] ) );
			}
		}
		$data = $this->plan_json( $c, $over )['json'];
		$plan = $st->plan->postprocess( (int) $run['id'], array(), array( 1 => array( 'data' => $data, 'skip' => array() ) ) );
		remove_all_filters( 'bbai_max_new_posts_per_run' );
		$news = array_values( array_filter( $plan['items'], function ( $i ) use ( $over ) { return in_array( $i['candidate_id'], array_keys( $over ), true ); } ) );
		$this->assertSame( 'new_post', $news[0]['action'] );
		$this->assertTrue( $news[0]['needs_duplicate_review'] );
		$this->assertSame( 'ignore', $news[1]['action'] );
		$this->assertSame( 'per-run new post limit', $news[1]['skip_reason'] );
		$this->assertSame( 1, $plan['capped_new_posts'] );
	}
}
