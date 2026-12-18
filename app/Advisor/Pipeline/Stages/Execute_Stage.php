<?php
/**
 * Job stage `execute`: dispatches plan items to edit / outline / section work (SRS 06b 1.2; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Jobs\Throttle_Gate;
use BuddyBot\Advisor\Pipeline\Attempts;
use BuddyBot\Advisor\Pipeline\Builder_Detector;
use BuddyBot\Advisor\Pipeline\Generation_Inputs;
use BuddyBot\Advisor\Pipeline\Plan_Items;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Repository\JobRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handlers are keyed by job stage, so one handler owns `execute` and dispatches by item_type
 * (A-14-1). next_items() asks the throttle gate once per run for the suggestion allowance
 * (Throttle_Gate::grant, context new_posts) and builds at most that many items, plan order.
 * Items for builder-managed posts are not sent to the model (manual only, AI-SUG-012).
 */
final class Execute_Stage implements StepHandler {

	public const STAGE = 'execute';

	/**
	 * Workers by item_type: item_type => object with handle( job, ctx ).
	 *
	 * @var array<string,object>
	 */
	private array $workers = array();

	/**
	 * Jobs.
	 *
	 * @var JobRepository
	 */
	private JobRepository $jobs;

	/**
	 * Inputs.
	 *
	 * @var Generation_Inputs
	 */
	private Generation_Inputs $gen;

	/**
	 * Gate (null = no allowance check, tests).
	 *
	 * @var Throttle_Gate|null
	 */
	private ?Throttle_Gate $gate;

	/**
	 * Edit worker.
	 *
	 * @var Edit_Stage
	 */
	private Edit_Stage $edit;

	/**
	 * New-post item builder: fn( array $plan_item ): ?array (step 5), or null.
	 *
	 * @var callable|null
	 */
	private $newpost;

	/**
	 * Router.
	 *
	 * @var callable
	 */
	private $router;

	/**
	 * Constructor.
	 *
	 * @param JobRepository      $jobs    Jobs.
	 * @param Generation_Inputs  $gen     Inputs.
	 * @param Edit_Stage         $edit    Edit worker.
	 * @param callable           $router  Router.
	 * @param Throttle_Gate|null $gate    Gate.
	 */
	public function __construct( JobRepository $jobs, Generation_Inputs $gen, Edit_Stage $edit, callable $router, ?Throttle_Gate $gate = null ) {
		$this->jobs                        = $jobs;
		$this->gen                         = $gen;
		$this->edit                        = $edit;
		$this->router                      = $router;
		$this->gate                        = $gate;
		$this->workers[ Edit_Stage::ITEM ] = $edit;
	}

	/**
	 * Adds a worker (outline, section) and the new-post item builder.
	 *
	 * @param string        $item_type Item type.
	 * @param object        $worker    Object with handle( array, Step_Context ): Step_Result.
	 * @param callable|null $builder   fn( array $plan_item ): ?array job item (new posts).
	 * @return void
	 */
	public function add_worker( string $item_type, $worker, ?callable $builder = null ): void {
		$this->workers[ $item_type ] = $worker;
		if ( null !== $builder ) {
			$this->newpost = $builder;
		}
	}

	/**
	 * Stage id.
	 *
	 * @return string
	 */
	public function stage(): string {
		return self::STAGE;
	}

	/**
	 * Expected seconds.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return int
	 */
	public function expected_seconds( array $job, Step_Context $ctx ): int {
		return max( 1, (int) ( $job['expected_seconds'] ?? 30 ) );
	}

	/**
	 * Builds the execute items (once per run).
	 *
	 * @param array  $run    Run.
	 * @param string $cursor Cursor.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function next_items( array $run, string $cursor, int $limit ): array {
		unset( $limit );
		$none = array(
			'items'  => array(),
			'cursor' => '',
		);
		$id   = (int) ( $run['id'] ?? 0 );
		if ( '' !== $cursor || ! in_array( (string) ( $run['mode'] ?? '' ), array( 'analysis', 'post' ), true ) ) {
			return $none;
		}
		$plan  = array_values(
			array_filter(
				( new Plan_Items( $this->gen->runs() ) )->for_run( $id ),
				static function ( $it ) {
					return 'ignore' !== (string) ( $it['action'] ?? '' );
				}
			)
		);
		$news  = count(
			array_filter(
				$plan,
				static function ( $it ) {
					return 'new_post' === (string) ( $it['action'] ?? '' );
				}
			)
		);
		$grant = count( $plan );
		if ( null !== $this->gate && $grant > 0 ) {
			$grant = $this->gate->grant( $id, count( $plan ), array( 'new_posts' => $news ) )->granted();
		}
		$items = array();
		foreach ( $plan as $it ) {
			$cid = (string) ( $it['candidate_id'] ?? '' );
			if ( count( $items ) >= $grant ) {
				$this->gen->record( $id, 'dropped', 'allowance', $cid );
				continue;
			}
			$pid = (int) ( $it['target_post_id'] ?? 0 );
			if ( 'new_post' === (string) ( $it['action'] ?? '' ) ) {
				$job = null === $this->newpost ? null : call_user_func( $this->newpost, $it );
				if ( is_array( $job ) ) {
					$items[] = $job;
				} else {
					$this->gen->record( $id, 'dropped', null === $this->newpost ? 'not_supported' : 'new_post_cap', $cid );
				}
				continue;
			}
			if ( $pid <= 0 ) {
				$this->gen->record( $id, 'dropped', 'no_target', $cid );
				continue;
			}
			$post = get_post( $pid );
			if ( $post instanceof \WP_Post && '' !== Builder_Detector::detect( $post ) ) {
				$this->gen->record( $id, 'dropped', 'builder_managed', $cid );
				continue;
			}
			$items[] = $this->edit->item( $it );
		}
		if ( array() === $items ) {
			return $none;
		}
		$this->jobs->enqueue_many( $id, self::STAGE, $items );
		$p = call_user_func( $this->router, Tiers::DRAFT );
		if ( null !== $p ) {
			$this->jobs->set_provider_for_stage( $id, self::STAGE, $p->id() );
		}
		$this->jobs->set_max_attempts( $id, self::STAGE, Attempts::MAX );
		return array(
			'items'  => $items,
			'cursor' => '',
		);
	}

	/**
	 * One step: dispatch by item_type.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Step_Result
	 */
	public function handle( array $job, Step_Context $ctx ): Step_Result {
		$type = (string) ( $job['item_type'] ?? '' );
		if ( ! isset( $this->workers[ $type ] ) ) {
			return Step_Result::failed( 'internal', 'Unknown item type.' );
		}
		return $this->workers[ $type ]->handle( $job, $ctx );
	}

	/**
	 * No runtime split.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return array
	 */
	public function split( array $job, Step_Context $ctx ): array {
		return array();
	}

	/**
	 * Generation is sync.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Request|null
	 */
	public function batch_request( array $job, Step_Context $ctx ): ?Request {
		return null;
	}
}
