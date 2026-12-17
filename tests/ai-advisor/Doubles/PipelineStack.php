<?php
namespace DPWAP\AIAdvisor\Tests\Doubles;

use DPWAP\AIAdvisor\Pipeline\Collector;
use DPWAP\AIAdvisor\Pipeline\Dirty_Processor;
use DPWAP\AIAdvisor\Pipeline\Job_Factory;
use DPWAP\AIAdvisor\Pipeline\Orchestrator;
use DPWAP\AIAdvisor\Pipeline\Prompt_Store;
use DPWAP\AIAdvisor\Pipeline\Stage_Registry;
use DPWAP\AIAdvisor\Pipeline\Stages\Digest_Stage;
use DPWAP\AIAdvisor\Pipeline\Validator;
use DPWAP\AIAdvisor\Storage\Repository\DigestRepository;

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

	public function __construct( RunnerKit $kit, $provider, $with_voice = true ) {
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
			function ( $o ) use ( $router, $with_voice ) {
				$this->digest = new Digest_Stage( $this->digests, $this->kit->jobs, $this->validator, $this->prompts, $this->factory, $o, $this->registry, $router );
				$out          = array( $this->digest );
				if ( $with_voice && class_exists( '\DPWAP\AIAdvisor\Pipeline\Stages\Voice_Stage' ) ) {
					$this->voice = new \DPWAP\AIAdvisor\Pipeline\Stages\Voice_Stage( $this->kit->jobs, $this->validator, $this->prompts, $this->factory, $o, $this->registry, new \DPWAP\AIAdvisor\Pipeline\Voice_Profile( $this->digests ), new \DPWAP\AIAdvisor\Pipeline\Voice_Sampler( $this->digests, new \DPWAP\AIAdvisor\Storage\Repository\SnapshotRepository() ), $router );
					$out[]       = $this->voice;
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
