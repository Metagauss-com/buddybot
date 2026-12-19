<?php
/**
 * Early finish helper: runs the finalize jobs a run still has (WP-21a, H-02).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Storage\Repository\JobRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Leases the pending `finalize` jobs of one run and runs the registered handler on each (no model
 * call: finalize only writes suggestion rows). Results go through Runner::persist(), the same path a
 * normal tick uses, so a row is written once per candidate (the handler is idempotent on run and
 * plan item key).
 */
final class Run_Finalizer {

	public const MAX_JOBS    = 500;
	public const MAX_SECONDS = 20;

	/**
	 * Jobs.
	 *
	 * @var JobRepository
	 */
	private JobRepository $jobs;

	/**
	 * Handlers.
	 *
	 * @var Handler_Registry
	 */
	private Handler_Registry $handlers;

	/**
	 * Runner (persist only).
	 *
	 * @var Runner
	 */
	private Runner $runner;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param JobRepository    $jobs     Jobs.
	 * @param Handler_Registry $handlers Handlers.
	 * @param Runner           $runner   Runner.
	 * @param Logger           $logger   Logger.
	 */
	public function __construct( JobRepository $jobs, Handler_Registry $handlers, Runner $runner, Logger $logger ) {
		$this->jobs     = $jobs;
		$this->handlers = $handlers;
		$this->runner   = $runner;
		$this->logger   = $logger;
	}

	/**
	 * Runs the pending finalize jobs of a run.
	 *
	 * @param array $run Run row.
	 * @return int Jobs handled.
	 */
	public function run( array $run ): int {
		$id      = (int) $run['id'];
		$handler = $this->handlers->get( 'finalize' );
		if ( null === $handler ) {
			return 0;
		}
		$t0  = microtime( true );
		$ctx = new Step_Context( $run, 'admin_step', $t0 + self::MAX_SECONDS, self::MAX_SECONDS, $this->logger );
		$n   = 0;
		while ( $n < self::MAX_JOBS && microtime( true ) - $t0 < self::MAX_SECONDS ) {
			$job = $this->jobs->claim( $id, self::MAX_SECONDS + 30, array(), 'finalize' );
			if ( null === $job ) {
				break;
			}
			$this->runner->persist( $id, $job, $handler->handle( $job, $ctx ) );
			++$n;
		}
		return $n;
	}
}
