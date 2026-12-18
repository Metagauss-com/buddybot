<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Jobs\Backoff;
use BuddyBot\Advisor\Jobs\Batch_Driver;
use BuddyBot\Advisor\Jobs\Exec_Mode;
use BuddyBot\Advisor\Jobs\Handler_Registry;
use BuddyBot\Advisor\Jobs\HostProfile;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Jobs\Run_Factory;
use BuddyBot\Advisor\Jobs\Runner;
use BuddyBot\Advisor\Jobs\StageAdvancer;
use BuddyBot\Advisor\Jobs\Throttle_Gate;
use BuddyBot\Advisor\Providers\Circuit_Breaker;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\LockRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;

require_once __DIR__ . '/FakeClock.php';
require_once __DIR__ . '/FakeStepHandler.php';
require_once __DIR__ . '/SpyQueue.php';
require_once __DIR__ . '/FakeEntitlement.php';
require_once __DIR__ . '/NullLogger.php';

/**
 * Builds a Runner over real repositories with the fake clock, spy queue and fake handlers (dev only).
 */
class RunnerKit {

	public $clock;
	public $runs;
	public $jobs;
	public $lock;
	public $handlers;
	public $advancer;
	public $backoff;
	public $host;
	public $exec;
	public $batch;
	public $circuit;
	public $throttle;
	public $queue;
	public $logger;
	public $runner;
	public $factory;
	public $entitlement;
	public $providers = array();

	public function __construct( array $handlers = array(), $clock = null ) {
		$this->clock       = $clock ? $clock : new FakeClock();
		$this->runs        = new RunRepository();
		$this->jobs        = new JobRepository();
		$this->lock        = new Lock( new LockRepository(), $this->clock->now_fn(), $this->clock->sleeper() );
		$this->handlers    = new Handler_Registry();
		foreach ( $handlers as $h ) {
			$this->handlers->register( $h );
		}
		$this->backoff     = new Backoff(
			function () {
				return 0.0;
			},
			$this->clock->now_fn()
		);
		$this->advancer    = new StageAdvancer( $this->runs, $this->jobs, $this->handlers, $this->backoff );
		$this->host        = new HostProfile( $this->jobs, $this->clock->now_fn() );
		$this->exec        = new Exec_Mode( $this->host, $this->jobs );
		$this->logger      = new NullLogger();
		$lookup            = function ( $id ) {
			return $this->providers[ $id ] ?? null;
		};
		$this->batch       = new Batch_Driver( $this->jobs, $this->runs, $this->handlers, $lookup, $this->logger );
		$this->circuit     = new Circuit_Breaker( $this->clock->now_fn() );
		$this->entitlement = new FakeEntitlement();
		$this->throttle    = new Throttle_Gate( $this->entitlement, $this->runs, $this->logger );
		$this->queue       = new SpyQueue();
		$this->runner      = new Runner( $this->runs, $this->jobs, $this->lock, $this->handlers, $this->advancer, $this->backoff, $this->host, $this->exec, $this->batch, $this->circuit, $this->throttle, $this->queue, $this->logger, $this->clock->now_fn(), $this->clock->seconds_fn() );
		$this->runner->set_provider_lookup( $lookup );
		$this->runner->set_memory_probe(
			function () {
				return 0.1;
			}
		);
		$this->factory     = new Run_Factory(
			$this->runs,
			$this->throttle,
			$this->queue,
			$this->logger,
			function () {
				return array( 'consent' => true, 'ai' => true, 'data' => true );
			}
		);
	}

	/**
	 * Creates a run directly (bypassing the factory gates).
	 */
	public function run( $mode = 'refresh', $status = 'queued' ) {
		return $this->runs->create( array( 'trigger_type' => 'manual', 'mode' => $mode, 'status' => $status ) );
	}

	public function job_rows( $run_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->jobs->table()} WHERE run_id = %d ORDER BY id", $run_id ), ARRAY_A );
	}
}
