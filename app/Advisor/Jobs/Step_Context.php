<?php
/**
 * What a handler sees while it runs one job (SRS 08 JOB-100, JOB-110).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\Entitlement;
use BuddyBot\Advisor\Contracts\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable. Services are passed in (never looked up), so handlers stay testable.
 */
final class Step_Context {

	/**
	 * Run row.
	 *
	 * @var array
	 */
	private array $run;

	/**
	 * Trigger.
	 *
	 * @var string
	 */
	private string $trigger;

	/**
	 * Slice deadline in clock seconds.
	 *
	 * @var float
	 */
	private float $deadline;

	/**
	 * Call budget seconds (JOB-120).
	 *
	 * @var int
	 */
	private int $call_budget;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Entitlements.
	 *
	 * @var Entitlement|null
	 */
	private ?Entitlement $entitlements;

	/**
	 * Provider registry (or null).
	 *
	 * @var object|null
	 */
	private $providers;

	/**
	 * Clock seconds: fn(): float.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Batch result for this job (D-093), or null.
	 *
	 * @var mixed
	 */
	private $batch_result;

	/**
	 * Constructor.
	 *
	 * @param array            $run          Run row.
	 * @param string           $trigger      cron|admin_step|cli|piggyback.
	 * @param float            $deadline     Deadline (clock seconds).
	 * @param int              $call_budget  Call budget seconds.
	 * @param Logger           $logger       Logger.
	 * @param Entitlement|null $entitlements Entitlements.
	 * @param object|null      $providers    Provider registry.
	 * @param callable|null    $clock        fn(): float; default microtime(true).
	 * @param mixed            $batch_result Batch item result (Result|WP_Error) or null.
	 */
	public function __construct( array $run, string $trigger, float $deadline, int $call_budget, Logger $logger, ?Entitlement $entitlements = null, $providers = null, ?callable $clock = null, $batch_result = null ) {
		$this->run          = $run;
		$this->trigger      = $trigger;
		$this->deadline     = $deadline;
		$this->call_budget  = $call_budget;
		$this->logger       = $logger;
		$this->entitlements = $entitlements;
		$this->providers    = $providers;
		$this->clock        = null === $clock ? array( self::class, 'microtime' ) : $clock;
		$this->batch_result = $batch_result;
	}

	/**
	 * Default clock.
	 *
	 * @return float
	 */
	public static function microtime(): float {
		return microtime( true );
	}

	/**
	 * Copy carrying a batch result (Batch_Driver hand-off, D-093).
	 *
	 * @param mixed $result Result|WP_Error.
	 * @return self
	 */
	public function with_batch_result( $result ): self {
		$c               = clone $this;
		$c->batch_result = $result;
		return $c;
	}

	/**
	 * Copy with a new run row.
	 *
	 * @param array $run Run row.
	 * @return self
	 */
	public function with_run( array $run ): self {
		$c      = clone $this;
		$c->run = $run;
		return $c;
	}

	/**
	 * Run row.
	 *
	 * @return array
	 */
	public function run(): array {
		return $this->run;
	}

	/**
	 * Run id.
	 *
	 * @return int
	 */
	public function run_id(): int {
		return (int) ( $this->run['id'] ?? 0 );
	}

	/**
	 * Trigger.
	 *
	 * @return string
	 */
	public function trigger(): string {
		return $this->trigger;
	}

	/**
	 * Seconds left in this slice (never negative).
	 *
	 * @return float
	 */
	public function remaining_seconds(): float {
		return max( 0.0, $this->deadline - (float) call_user_func( $this->clock ) );
	}

	/**
	 * Call budget.
	 *
	 * @return int
	 */
	public function call_budget_s(): int {
		return $this->call_budget;
	}

	/**
	 * Logger.
	 *
	 * @return Logger
	 */
	public function logger(): Logger {
		return $this->logger;
	}

	/**
	 * Entitlements.
	 *
	 * @return Entitlement|null
	 */
	public function entitlements(): ?Entitlement {
		return $this->entitlements;
	}

	/**
	 * Provider registry.
	 *
	 * @return object|null
	 */
	public function providers() {
		return $this->providers;
	}

	/**
	 * Batch result for this job, or null.
	 *
	 * @return mixed
	 */
	public function batch_result() {
		return $this->batch_result;
	}
}
