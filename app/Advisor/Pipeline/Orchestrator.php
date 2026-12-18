<?php
/**
 * Stage order, run modes, handler registration and quarantine (SRS 06 PIP-001..006, PIP-013).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Handler_Registry;
use BuddyBot\Advisor\Pipeline\Stages\Collect_Stage;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PHP decides the order: `analysis` collect -> digest -> profile (13b adds candidates, plan);
 * `post` and `refresh` collect -> digest (refresh digests only dirty posts queued by the
 * Dirty_Processor); `dry_run` collect only. Handlers reach the WP-12 runner through
 * Handler_Registry (filter bbai_step_handlers); StageAdvancer asks each handler's next_items().
 */
final class Orchestrator {

	public const ORDER = array(
		'analysis' => array( 'collect', 'digest', 'profile', 'candidates', 'plan', 'execute', 'verify', 'finalize' ),
		'post'     => array( 'collect', 'digest', 'candidates', 'plan', 'execute', 'verify', 'finalize' ),
		'refresh'  => array( 'collect', 'digest' ),
		'dry_run'  => array( 'collect' ),
	);

	/**
	 * Stage order of a `post` run with settings_json.regenerate (WP-15b, SUG-091).
	 */
	public const REGENERATE_ORDER = array( 'execute', 'verify', 'finalize' );

	/**
	 * Collector.
	 *
	 * @var Collector
	 */
	private Collector $collector;

	/**
	 * Runs.
	 *
	 * @var RunRepository
	 */
	private RunRepository $runs;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Provider stage handlers (digest, profile), built lazily: fn( Orchestrator ): StepHandler[].
	 *
	 * @var callable|null
	 */
	private $stages;

	/**
	 * Registered handlers by stage (after register_handlers()).
	 *
	 * @var array<string,StepHandler>
	 */
	private array $handlers = array();

	/**
	 * Regenerate seed (WP-15b).
	 *
	 * @var callable|null
	 */
	private $regen;

	/**
	 * Constructor.
	 *
	 * @param Collector     $collector Collector.
	 * @param RunRepository $runs      Runs.
	 * @param Logger        $logger    Logger.
	 * @param callable|null $stages    fn( Orchestrator ): StepHandler[] for digest/profile.
	 * @param callable|null $regen     fn( array $run ): int, seeds the execute job of a regenerate run (WP-15b).
	 */
	public function __construct( Collector $collector, RunRepository $runs, Logger $logger, ?callable $stages = null, ?callable $regen = null ) {
		$this->regen     = $regen;
		$this->collector = $collector;
		$this->runs      = $runs;
		$this->logger    = $logger;
		$this->stages    = $stages;
	}

	/**
	 * Registers collect (wrapping WP-12's handler), digest and profile.
	 *
	 * @param Handler_Registry $r Registry.
	 * @return void
	 */
	public function register_handlers( Handler_Registry $r ): void {
		$collect = new Collect_Stage( $r->get( 'collect' ), $this->collector );
		$r->register( $collect );
		$this->handlers['collect'] = $collect;
		$extra                     = null === $this->stages ? array() : (array) call_user_func( $this->stages, $this );
		foreach ( $extra as $h ) {
			if ( $h instanceof StepHandler ) {
				if ( null !== $this->regen && 'execute' === $h->stage() ) {
					$h = self::with_regenerate_seed( $h, $this->regen );
				}
				$r->register( $h );
				$this->handlers[ $h->stage() ] = $h;
			}
		}
	}

	/**
	 * Filter callback for bbai_step_handlers.
	 *
	 * @param mixed $r Registry.
	 * @return mixed
	 */
	public function filter_handlers( $r ) {
		if ( $r instanceof Handler_Registry ) {
			$this->register_handlers( $r );
		}
		return $r;
	}

	/**
	 * Stage order of a run mode.
	 *
	 * @param string $mode     runs.mode.
	 * @param array  $settings runs.settings_json (a regenerate run gets REGENERATE_ORDER, WP-15b).
	 * @return string[]
	 */
	public static function stage_order( string $mode, array $settings = array() ): array {
		if ( 'post' === $mode && is_array( $settings['regenerate'] ?? null ) ) {
			return self::REGENERATE_ORDER;
		}
		return self::ORDER[ $mode ] ?? array();
	}

	/**
	 * Wraps the execute handler: for a regenerate run the seed enqueues the feedback job first,
	 * then Execute_Stage grants the unit and sets the provider as for any post run (WP-15b).
	 *
	 * @param StepHandler $h    Execute handler.
	 * @param callable    $seed fn( array $run ): int.
	 * @return StepHandler
	 */
	public static function with_regenerate_seed( StepHandler $h, callable $seed ): StepHandler {
		return new class( $h, $seed ) implements StepHandler {

			/**
			 * Inner handler.
			 *
			 * @var StepHandler
			 */
			private StepHandler $inner;

			/**
			 * Seed.
			 *
			 * @var callable
			 */
			private $seed;

			/**
			 * Constructor.
			 *
			 * @param StepHandler $inner Inner.
			 * @param callable    $seed  Seed.
			 */
			public function __construct( StepHandler $inner, callable $seed ) {
				$this->inner = $inner;
				$this->seed  = $seed;
			}

			/**
			 * Stage.
			 *
			 * @return string
			 */
			public function stage(): string {
				return $this->inner->stage();
			}

			/**
			 * Seconds.
			 *
			 * @param array                               $job Job.
			 * @param \BuddyBot\Advisor\Jobs\Step_Context $ctx Context.
			 * @return int
			 */
			public function expected_seconds( array $job, \BuddyBot\Advisor\Jobs\Step_Context $ctx ): int {
				return $this->inner->expected_seconds( $job, $ctx );
			}

			/**
			 * Step.
			 *
			 * @param array                               $job Job.
			 * @param \BuddyBot\Advisor\Jobs\Step_Context $ctx Context.
			 * @return \BuddyBot\Advisor\Jobs\Step_Result
			 */
			public function handle( array $job, \BuddyBot\Advisor\Jobs\Step_Context $ctx ): \BuddyBot\Advisor\Jobs\Step_Result {
				return $this->inner->handle( $job, $ctx );
			}

			/**
			 * Split.
			 *
			 * @param array                               $job Job.
			 * @param \BuddyBot\Advisor\Jobs\Step_Context $ctx Context.
			 * @return array
			 */
			public function split( array $job, \BuddyBot\Advisor\Jobs\Step_Context $ctx ): array {
				return $this->inner->split( $job, $ctx );
			}

			/**
			 * Items: seed first for regenerate runs.
			 *
			 * @param array  $run    Run.
			 * @param string $cursor Cursor.
			 * @param int    $limit  Limit.
			 * @return array
			 */
			public function next_items( array $run, string $cursor, int $limit ): array {
				if ( '' === $cursor && is_array( $run['settings_json']['regenerate'] ?? null ) ) {
					call_user_func( $this->seed, $run );
				}
				return $this->inner->next_items( $run, $cursor, $limit );
			}

			/**
			 * Batch request.
			 *
			 * @param array                               $job Job.
			 * @param \BuddyBot\Advisor\Jobs\Step_Context $ctx Context.
			 * @return \BuddyBot\Advisor\Providers\Request|null
			 */
			public function batch_request( array $job, \BuddyBot\Advisor\Jobs\Step_Context $ctx ): ?\BuddyBot\Advisor\Providers\Request {
				return $this->inner->batch_request( $job, $ctx );
			}
		};
	}

	/**
	 * Items of a stage page (delegates to the registered handler's next_items()).
	 *
	 * @param array  $run    Run.
	 * @param string $stage  Stage.
	 * @param int    $offset Offset (as cursor).
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function next_items( array $run, string $stage, int $offset, int $limit ): array {
		if ( ! isset( $this->handlers[ $stage ] ) ) {
			return array();
		}
		$page = $this->handlers[ $stage ]->next_items( $run, 0 === $offset ? '' : (string) $offset, $limit );
		return is_array( $page['items'] ?? null ) ? $page['items'] : array();
	}

	/**
	 * Quarantines a post (PIP-013): post meta, action, warning log (ids only), run stats. Idempotent
	 * per run so a resumed job never repeats the action.
	 *
	 * @param int    $post_id Post id.
	 * @param string $stage   Stage.
	 * @param int    $run_id  Run id.
	 * @return void
	 */
	public function quarantine( int $post_id, string $stage, int $run_id ): void {
		$cur = get_post_meta( $post_id, Options::POST_META_QUARANTINE, true );
		if ( is_array( $cur ) && (int) ( $cur['run_id'] ?? 0 ) === $run_id ) {
			return;
		}
		update_post_meta(
			$post_id,
			Options::POST_META_QUARANTINE,
			array(
				'stage'  => $stage,
				'run_id' => $run_id,
				'gmt'    => Clock::now_gmt(),
			)
		);
		do_action( 'bbai_post_quarantined', $post_id, $stage, $run_id );
		$this->logger->warning(
			'A post was set aside because it contained instructions aimed at AI.',
			array(
				'channel' => 'pipeline',
				'code'    => 'AI-RUN-011',
				'post_id' => $post_id,
				'stage'   => $stage,
				'run_id'  => $run_id,
			)
		);
		$run = $this->runs->find( $run_id );
		if ( null !== $run ) {
			$stats = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
			$this->runs->merge_stats( $run_id, array( 'quarantined' => (int) ( $stats['quarantined'] ?? 0 ) + 1 ) );
		}
	}

	/**
	 * Adds to a numeric runs.stats_json key.
	 *
	 * @param int    $run_id Run id.
	 * @param string $key    Key.
	 * @param int    $by     Increment.
	 * @return void
	 */
	public function bump( int $run_id, string $key, int $by = 1 ): void {
		$run = $this->runs->find( $run_id );
		if ( null === $run ) {
			return;
		}
		$stats = is_array( $run['stats_json'] ?? null ) ? $run['stats_json'] : array();
		$this->runs->merge_stats( $run_id, array( $key => (int) ( $stats[ $key ] ?? 0 ) + $by ) );
	}

	/**
	 * Sets a runs.stats_json key.
	 *
	 * @param int    $run_id Run id.
	 * @param string $key    Key.
	 * @param mixed  $value  Value.
	 * @return void
	 */
	public function set_stat( int $run_id, string $key, $value ): void {
		$this->runs->merge_stats( $run_id, array( $key => $value ) );
	}

	/**
	 * Logger.
	 *
	 * @return Logger
	 */
	public function logger(): Logger {
		return $this->logger;
	}
}
