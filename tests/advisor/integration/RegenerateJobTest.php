<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Discards\DiscardService;
use BuddyBot\Advisor\Jobs\RegenerateJob;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Regenerate limits and refusals (SUG-090, SUG-093, LIC-060..066).
 *
 * @covers-req SUG-090
 * @covers-req SUG-093
 * @covers-req LIC-062
 */
class RegenerateJobTest extends ApplyTestCase {

	/** @var RunRepository */
	private $runs;

	/** @var object */
	private $rf;

	private function job() {
		$this->runs    = new RunRepository();
		$runs          = $this->runs;
		$this->rf = new class( $runs ) {
			public $error = null;
			public $made  = array();
			private $runs;
			public function __construct( $runs ) {
				$this->runs = $runs;
			}
			public function create( $t, $m, $scope = array(), $settings = array() ) {
				if ( null !== $this->error ) {
					return $this->error;
				}
				$run          = $this->runs->create(
					array(
						'trigger_type'  => $t,
						'mode'          => $m,
						'status'        => 'queued',
						'scope_json'    => $scope,
						'settings_json' => $settings,
					)
				);
				$this->made[] = $run;
				return $run;
			}
		};
		$repo          = $this->repo;
		$machine       = $this->machine;
		$log           = $this->log;
		$factory       = $this->rf;
		return new RegenerateJob(
			$this->repo,
			$this->runs,
			new JobRepository(),
			$this->machine,
			$this->log,
			static function ( $id ) use ( $repo, $machine, $log, $factory ) {
				if ( 'discards' === $id ) {
					return new DiscardService( $repo, new \BuddyBot\Advisor\Storage\Repository\DiscardRepository(), $machine, $log );
				}
				return 'factory' === $id ? $factory : null;
			}
		);
	}

	public function test_limit_is_a_fixed_two_on_every_plan() {
		$this->assertSame( 2, $this->job()->limit() );
		list( $pid, $id ) = $this->simple( array(), array( 'over' => array( 'regen_count' => 1 ) ) );
		$this->assertIsArray( $this->job()->request( $id, array( 'too_generic' ), '', $this->admin ), 'a second retry is allowed on the free plan' );
		list( $pid2, $id2 ) = $this->simple( array(), array( 'over' => array( 'regen_count' => 2 ) ) );
		$this->assertSame( 'AI-SUG-010', $this->job()->request( $id2, array(), '', $this->admin )->get_error_data()['catalogue'] );
		$this->assertSame( 'proposed', $this->repo->find( $id2 )['status'] );
	}

	public function test_request_settings_and_status() {
		list( $pid, $id ) = $this->simple();
		$job              = $this->job();
		$res              = $job->request( $id, array( 'too_generic', 'wrong_tone' ), 'Mention <b>steel</b>.', $this->admin );
		$this->assertIsArray( $res );
		$row = $this->repo->find( $id );
		$this->assertSame( 'regenerate_requested', $row['status'] );
		$this->assertSame( array( 'too_generic', 'wrong_tone' ), $row['regen_reasons']['codes'] );
		$set = $this->rf->made[0]['settings_json']['regenerate'];
		$this->assertSame( $id, $set['suggestion_id'] );
		$this->assertSame( 'Mention steel.', $set['note'] );
		$this->assertSame( 'proposed', $set['previous_status'] );
		$this->assertSame( (int) $pid, (int) $set['plan_item']['target_post_id'] );
		$this->assertNotSame( '', $set['previous']['summary'] );
		$this->assertSame( array( 'regenerate_of' => $id ), $this->rf->made[0]['scope_json'] );
		$this->assertSame( array( $set['plan_item'] ), $this->runs->find( $res['run_id'] )['stats_json']['plan']['items'] );
		$this->assertSame( 1, $job->queued_for_user( $this->admin ) );
	}

	public function test_five_queued_per_user_rate_limited() {
		$job = $this->job();
		for ( $i = 0; $i < 5; $i++ ) {
			list( $pid, $id ) = $this->simple();
			$this->assertIsArray( $job->request( $id, array( 'other' ), '', $this->admin ) );
		}
		list( $pid, $id ) = $this->simple();
		$res              = $job->request( $id, array( 'other' ), '', $this->admin );
		$this->assertSame( 'bbai_rate_limited', $res->get_error_code() );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_run_active_reverts_to_previous_status() {
		$pid   = ApplyKit::post( 'block' );
		$needs = array(
			array(
				'id'     => 'n1',
				'kind'   => 'text',
				'prompt' => 'Your result?',
			),
		);
		$id    = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>[[INPUT:n1]]</p>' ) ), array( 'needs' => $needs ) );
		$job   = $this->job();
		$this->rf->error = new \WP_Error( 'bbai_run_active', 'busy', array( 'status' => 409 ) );
		$res   = $job->request( $id, array( 'other' ), '', $this->admin );
		$this->assertSame( 'bbai_run_active', $res->get_error_code() );
		$row = $this->repo->find( $id );
		$this->assertSame( 'needs_input', $row['status'] );
		$this->assertSame( 'run_active', $row['last_error'] );
	}

	public function test_refused_from_applied_and_without_cap() {
		list( $pid, $id ) = $this->simple();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertWPError( $this->job()->request( $id, array(), '', get_current_user_id() ) );
		wp_set_current_user( $this->admin );
		$this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-002', $this->job()->request( $id, array(), '', $this->admin )->get_error_data()['catalogue'] );
	}
}
