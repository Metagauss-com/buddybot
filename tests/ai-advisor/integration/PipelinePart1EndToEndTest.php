<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * TST-014 part (S0-S2): a 20-post site through collect -> digest -> profile with zero HTTP.
 *
 * @covers-req TST-014
 * @covers-req PIP-001
 * @covers-req PIP-031
 * @covers-req PIP-040
 * @covers-req PIP-053
 */
class PipelinePart1EndToEndTest extends PipelineTestCase {

	public function test_analysis_run_collect_digest_voice() {
		$http = 0;
		add_filter(
			'pre_http_request',
			function ( $pre ) use ( &$http ) {
				++$http;
				return $pre;
			}
		);
		$cats = array();
		for ( $c = 0; $c < 7; $c++ ) {
			$cats[] = self::factory()->category->create();
		}
		$ids = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$ids[] = PipelineKit::post(
				PipelineKit::voice_body( 9 + $i % 5 ),
				array(
					'post_title'    => 'Widget guide ' . $i,
					'post_date'     => '2026-06-01 10:00:00',
					'post_date_gmt' => '2026-06-01 10:00:00',
					'post_category' => array( $cats[ $i % 7 ] ),
				)
			);
		}
		$queue = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$queue[] = $this->ok();
		}
		$queue[] = array(
			'json'  => PipelineKit::voice(),
			'usage' => array( 'input' => 5000, 'output' => 600 ),
		);
		$st      = $this->stack( $queue );
		$run     = $st->kit->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'status' => 'queued' ) );
		$run     = $st->drain( (int) $run['id'], 60 );
		$this->assertSame( 'completed', $run['status'] );
		$this->assertCount( 21, $st->provider->calls() );
		foreach ( $ids as $id ) {
			$this->assertSame( 'fresh', $st->digests->find( $id )['status'] );
		}
		$this->assertSame( 20, $run['stats_json']['eligible'] );
		$this->assertSame( 'model', $run['stats_json']['voice'] );
		$this->assertCount( 21, $this->ledger( $run['id'] ) );
		$profile = get_option( 'dpwap_ai_voice_default' );
		$this->assertSame( 12, count( $profile['sample_post_ids'] ) );
		$stages = array_unique( array_column( $st->kit->job_rows( $run['id'] ), 'stage' ) );
		$this->assertSame( array( 'collect', 'digest', 'profile' ), array_values( $stages ) );
		$this->assertSame( 0, $http, 'zero HTTP' );
	}
}
