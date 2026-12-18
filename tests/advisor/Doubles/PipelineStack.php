<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Pipeline\Collector;
use BuddyBot\Advisor\Pipeline\Dirty_Processor;
use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Pipeline\Orchestrator;
use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Pipeline\Stages\Digest_Stage;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;

require_once __DIR__ . '/RunnerKit.php';
require_once __DIR__ . '/FakeProvider.php';
require_once __DIR__ . '/PipelineKit.php';

/**
 * Pipeline part 1 wired over a RunnerKit with a FakeProvider router (dev only).
 */
class PipelineStack {

	public $kit;
	public $provider;
	public $digests;
	public $validator;
	public $prompts;
	public $factory;
	public $registry;
	public $orch;
	public $digest;
	public $voice;
	public $dirty;
	public $logger;
	public $candidates;
	public $plan;
	public $ent;
	public $gen;
	public $edit;
	public $execute;
	public $outline;
	public $section;
	public $verify;
	public $finalize;

	public function __construct( RunnerKit $kit, $provider, $with_voice = true, $part2 = false, $registry_factory = null, $part3 = false ) {
		$this->kit       = $kit;
		$this->provider  = $provider;
		$this->logger    = $kit->logger;
		$this->digests   = new DigestRepository();
		$this->validator = new Validator();
		$this->prompts   = new Prompt_Store();
		$this->factory   = new Job_Factory( $kit->jobs );
		$this->registry  = new Stage_Registry( $kit->exec, $kit->host );
		$router          = function () {
			return $this->provider;
		};
		$this->orch      = new Orchestrator(
			new Collector( $this->digests, $kit->runs ),
			$kit->runs,
			$kit->logger,
			function ( $o ) use ( $router, $with_voice, $part2, $registry_factory, $part3 ) {
				$this->digest = new Digest_Stage( $this->digests, $this->kit->jobs, $this->validator, $this->prompts, $this->factory, $o, $this->registry, $router );
				$out          = array( $this->digest );
				if ( $with_voice && class_exists( '\BuddyBot\Advisor\Pipeline\Stages\Voice_Stage' ) ) {
					$this->voice = new \BuddyBot\Advisor\Pipeline\Stages\Voice_Stage( $this->kit->jobs, $this->validator, $this->prompts, $this->factory, $o, $this->registry, new \BuddyBot\Advisor\Pipeline\Voice_Profile( $this->digests ), new \BuddyBot\Advisor\Pipeline\Voice_Sampler( $this->digests, new \BuddyBot\Advisor\Storage\Repository\SnapshotRepository() ), $router );
					$out[]       = $this->voice;
				}
				if ( $part2 ) {
					$self             = $this;
					$this->candidates = new \BuddyBot\Advisor\Pipeline\Stages\Candidates_Stage(
						$this->kit->jobs,
						$this->factory,
						$o,
						function () use ( $self, $registry_factory ) {
							return new \BuddyBot\Advisor\Pipeline\Candidate_Builder(
								null === $registry_factory ? \BuddyBot\Advisor\Pipeline\Detectors\Registry::defaults() : call_user_func( $registry_factory ),
								$self->digests,
								new \BuddyBot\Advisor\Storage\Repository\SuggestionRepository(),
								new \BuddyBot\Advisor\Storage\Repository\DiscardRepository(),
								$self->ent
							);
						}
					);
					$this->plan       = new \BuddyBot\Advisor\Pipeline\Stages\Plan_Stage( $this->kit->jobs, $this->validator, $this->prompts, $this->factory, $o, $this->registry, new \BuddyBot\Advisor\Pipeline\Voice_Profile( $this->digests ), $this->kit->runs, new \BuddyBot\Advisor\Storage\Repository\DiscardRepository(), new \BuddyBot\Advisor\Storage\Repository\SuggestionRepository(), $this->digests, $router );
					$out[]            = $this->candidates;
					$out[]            = $this->plan;
				}
				if ( $part3 ) {
					$this->gen     = new \BuddyBot\Advisor\Pipeline\Generation_Inputs( $this->kit->runs, $this->digests, new \BuddyBot\Advisor\Pipeline\Voice_Profile( $this->digests ) );
					$this->edit    = new \BuddyBot\Advisor\Pipeline\Stages\Edit_Stage( $this->kit->jobs, $this->validator, $this->prompts, $this->factory, $o, $this->registry, $this->gen, $router );
					$this->execute = new \BuddyBot\Advisor\Pipeline\Stages\Execute_Stage( $this->kit->jobs, $this->gen, $this->edit, $router, $this->kit->throttle );
					$this->outline = new \BuddyBot\Advisor\Pipeline\Stages\Outline_Stage( $this->kit->jobs, $this->validator, $this->prompts, $this->factory, $this->edit, $this->gen, new \BuddyBot\Advisor\Storage\Repository\SuggestionRepository(), $router );
					$this->section = new \BuddyBot\Advisor\Pipeline\Stages\Section_Stage( $this->kit->jobs, $this->validator, $this->prompts, $this->edit, $this->gen, $router );
					$this->execute->add_worker( 'section', $this->section );
					$this->execute->add_worker( 'outline', $this->outline, array( $this->outline, 'item' ) );
					$out[]         = $this->execute;
					$this->verify   = new \BuddyBot\Advisor\Pipeline\Stages\Verify_Stage( $this->kit->jobs, $this->validator, $this->prompts, $o, $this->gen, $this->execute, $this->edit, $this->outline, new \BuddyBot\Advisor\Storage\Repository\SuggestionRepository(), $router );
					$this->finalize = new \BuddyBot\Advisor\Pipeline\Stages\Finalize_Stage( $this->kit->jobs, new \BuddyBot\Advisor\Storage\Repository\SuggestionRepository(), new \BuddyBot\Advisor\Pipeline\Discard_Matcher( new \BuddyBot\Advisor\Storage\Repository\DiscardRepository() ), $this->gen, $this->kit->throttle );
					add_action( 'bbai_run_completed', array( $this->finalize, 'on_run_completed' ) );
					$out[] = $this->verify;
					$out[] = $this->finalize;
				}
				return $out;
			}
		);
		$this->orch->register_handlers( $kit->handlers );
		$this->dirty = new Dirty_Processor(
			$this->digests,
			$kit->runs,
			$this->digest,
			function () {
				return $this->kit->factory;
			},
			$kit->logger,
			$kit->clock->seconds_fn()
		);
	}

	/**
	 * Ticks until the run is final (advancing the clock over retry waits).
	 */
	public function drain( $run_id, $max = 40 ) {
		for ( $i = 0; $i < $max; $i++ ) {
			$run = $this->kit->runs->find( $run_id );
			if ( ! in_array( $run['status'], array( 'queued', 'running', 'waiting', 'paused' ), true ) ) {
				return $run;
			}
			$this->kit->runner->tick( 'cli' );
			$this->kit->clock->advance( 600 );
		}
		return $this->kit->runs->find( $run_id );
	}
}
