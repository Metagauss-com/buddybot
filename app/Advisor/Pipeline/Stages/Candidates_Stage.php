<?php
/**
 * Stage `candidates` (SRS 06 6.2, PIP-060..062; no LLM).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Candidate_Builder;
use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Pipeline\Orchestrator;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Signals\Thresholds;
use BuddyBot\Advisor\Storage\Repository\JobRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One deterministic job `candidates:all`; results go to runs.stats_json.
 */
final class Candidates_Stage implements StepHandler {

	public const STAGE = 'candidates';

	/**
	 * Builder (lazy).
	 *
	 * @var callable
	 */
	private $builder;

	/**
	 * Jobs.
	 *
	 * @var JobRepository
	 */
	private JobRepository $jobs;

	/**
	 * Orchestrator.
	 *
	 * @var Orchestrator
	 */
	private Orchestrator $orch;

	/**
	 * Constructor.
	 *
	 * @param JobRepository $jobs    Jobs.
	 * @param Job_Factory   $factory Factory.
	 * @param Orchestrator  $orch    Orchestrator.
	 * @param callable      $builder fn(): Candidate_Builder.
	 */
	public function __construct( JobRepository $jobs, Job_Factory $factory, Orchestrator $orch, callable $builder ) {
		$this->jobs    = $jobs;
		$this->orch    = $orch;
		$this->builder = $builder;
		$this->factory = $factory;
		$factory->register( self::STAGE, array( $this, 'page' ) );
	}

	/**
	 * Factory.
	 *
	 * @var Job_Factory
	 */
	private Job_Factory $factory;

	/**
	 * Stage id.
	 *
	 * @return string
	 */
	public function stage(): string {
		return self::STAGE;
	}

	/**
	 * Expected seconds (PHP only).
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return int
	 */
	public function expected_seconds( array $job, Step_Context $ctx ): int {
		return 5;
	}

	/**
	 * Job items for a run.
	 *
	 * @param array $run    Run.
	 * @param int   $offset Offset.
	 * @param int   $limit  Limit.
	 * @return array
	 */
	public function page( array $run, int $offset, int $limit ): array {
		unset( $limit );
		if ( $offset > 0 || ! in_array( (string) ( $run['mode'] ?? '' ), array( 'analysis', 'post' ), true ) ) {
			return array(
				'items' => array(),
				'next'  => 0,
			);
		}
		$items = array(
			array(
				'item_key'         => 'candidates:all',
				'item_type'        => 'candidates',
				'item_id'          => 0,
				'input_json'       => array( 'lang' => '' ),
				'input_hash'       => Job_Factory::input_hash( self::STAGE, array( (int) $run['id'] ) ),
				'expected_seconds' => 5,
				'exec_mode'        => 'sync',
			),
		);
		$this->jobs->enqueue_many( (int) $run['id'], self::STAGE, $items );
		return array(
			'items' => $items,
			'next'  => 0,
		);
	}

	/**
	 * StageAdvancer seam.
	 *
	 * @param array  $run    Run.
	 * @param string $cursor Cursor.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function next_items( array $run, string $cursor, int $limit ): array {
		$page = $this->factory->items( $run, self::STAGE, (int) $cursor, $limit );
		return array(
			'items'  => $page['items'],
			'cursor' => '',
		);
	}

	/**
	 * Builds and stores candidates.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Step_Result
	 */
	public function handle( array $job, Step_Context $ctx ): Step_Result {
		try {
			$in  = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
			$res = call_user_func( $this->builder )->build( $ctx->run(), (string) ( $in['lang'] ?? '' ) );
			$id  = $ctx->run_id();
			$this->orch->set_stat( $id, 'candidates', $res['candidates'] );
			$this->orch->set_stat( $id, 'evidence', $res['evidence'] );
			$this->orch->set_stat( $id, 'candidates_stats', $res['stats'] );
			$this->orch->set_stat( $id, 'blocked_by_memory', (int) $res['stats']['blocked_by_memory'] );
			if ( array() === $res['candidates'] ) {
				$this->orch->set_stat( $id, 'note', 'no_opportunities' );
				$this->orch->set_stat( $id, 'thresholds', ( new Thresholds() )->get( 'striking_distance' ) );
			}
			return Step_Result::succeeded(
				array( 'result' => array( 'candidates' => count( $res['candidates'] ) ) ),
				array(
					'tokens_in'   => 0,
					'tokens_out'  => 0,
					'cost_micros' => 0,
				)
			);
		} catch ( \Throwable $e ) {
			return Step_Result::failed( 'internal', get_class( $e ) );
		}
	}

	/**
	 * No split.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return array
	 */
	public function split( array $job, Step_Context $ctx ): array {
		return array();
	}

	/**
	 * No batch.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Request|null
	 */
	public function batch_request( array $job, Step_Context $ctx ): ?Request {
		return null;
	}
}
