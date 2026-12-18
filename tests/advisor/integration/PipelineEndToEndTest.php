<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PlanTestCase.php';

use BuddyBot\Advisor\Pipeline\Plan_Items;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;
use BuddyBot\Advisor\Tests\Doubles\PipelineStack;
use BuddyBot\Advisor\Tests\Doubles\RunnerKit;

/**
 * TST-014 (S0-S4): a 20-post site through collect -> digest -> profile -> candidates -> plan with
 * zero HTTP; the plan answer is built from the CANDIDATES blocks the stage really sent.
 *
 * @covers-req TST-014
 * @covers-req PIP-001
 * @covers-req PIP-060
 * @covers-req PIP-070
 */
class PipelineEndToEndTest extends PlanTestCase {

	public function test_analysis_run_through_plan_and_no_duplicate_ledger_on_resume() {
		$http = 0;
		add_filter(
			'pre_http_request',
			function ( $pre ) use ( &$http ) {
				++$http;
				return $pre;
			}
		);
		$this->ids = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$this->ids[] = PipelineKit::post(
				PipelineKit::voice_body( 9 + $i % 5 ),
				array(
					'post_title'    => 'Widget guide ' . $i,
					'post_date'     => '2026-06-01 10:00:00',
					'post_date_gmt' => '2026-06-01 10:00:00',
					'post_category' => array( self::factory()->category->create() ),
				)
			);
		}
		( new SnapshotRepository() )->upsert_many(
			array(
				array(
					'source'       => 'gsc',
					'period_type'  => 'week',
					'period_start' => '2026-11-16',
					'period_end'   => '2026-11-22',
					'page_id'      => 1,
					'post_id'      => $this->ids[0],
					'query_hash'   => Hasher::sha1( 'widget' ),
					'query'        => 'widget',
					'row_kind'     => 'query',
					'clicks'       => 1,
					'impressions'  => 5,
					'ctr'          => 0.2,
					'position'     => 40,
				),
			)
		);
		$queue = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$queue[] = $this->ok();
		}
		$queue[]  = array(
			'json'  => PipelineKit::voice(),
			'usage' => array( 'input' => 5000, 'output' => 600 ),
		);
		$self     = $this;
		$provider = new class( $queue, $self ) extends FakeProvider {
			private $test;
			public function __construct( $queue, $test ) {
				parent::__construct( $queue );
				$this->test = $test;
			}
			protected function do_complete( Request $request, Model_Info $model ) {
				if ( 'plan' === $request->stage ) {
					$cands = array();
					foreach ( $request->user_blocks as $b ) {
						if ( 'CANDIDATES' === $b['label'] ) {
							$cands[] = json_decode( $b['text'], true );
						}
					}
					$this->queue( $this->test->plan_for( $cands ) );
				}
				return parent::do_complete( $request, $model );
			}
		};
		$kit      = new RunnerKit();
		$st       = new PipelineStack(
			$kit,
			$provider,
			true,
			true,
			function () use ( $self ) {
				return $self->registry();
			}
		);
		$st->ent  = $kit->entitlement;
		$kit->runner->set_context_services( $kit->entitlement, null );

		$run = $kit->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'status' => 'queued' ) );
		$run = $st->drain( (int) $run['id'], 80 );
		$this->assertSame( 'completed', $run['status'] );
		$stages = array_values( array_unique( array_column( $kit->job_rows( $run['id'] ), 'stage' ) ) );
		$this->assertSame( array( 'collect', 'digest', 'profile', 'candidates', 'plan' ), $stages );
		$this->assertCount( 22, $provider->calls() );
		$items = ( new Plan_Items( $kit->runs ) )->for_run( (int) $run['id'] );
		$this->assertNotEmpty( $items );
		$this->assertSame( count( $run['stats_json']['candidates'] ), count( $items ) + count( (array) ( $run['stats_json']['plan']['skipped'] ?? array() ) ) );
		$ledger = count( $this->ledger( $run['id'] ) );
		$this->assertSame( 22, $ledger );

		// Resume: ticking a finished run again sends nothing and writes no ledger row.
		for ( $i = 0; $i < 3; $i++ ) {
			$kit->runner->tick( 'cli' );
		}
		$this->assertCount( 22, $provider->calls() );
		$this->assertCount( $ledger, $this->ledger( $run['id'] ) );
		$this->assertSame( 0, $http, 'zero HTTP' );
	}

	/** Plan answer for the candidate blocks the stage sent. */
	public function plan_for( array $blocks ) {
		return $this->plan_json( $blocks );
	}
}
