<?php
/**
 * Stage => handler map (SRS 08 JOB-100).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Storage\Repository\JobRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP-12 registers only the collect handler; WP-13 adds digest..finalize through the filter
 * dpwap_ai_step_handlers (which receives this registry).
 */
final class Handler_Registry {

	/**
	 * Handlers by stage.
	 *
	 * @var array<string,StepHandler>
	 */
	private array $handlers = array();

	/**
	 * Registers (or replaces) the handler of its stage. Unknown stages are ignored.
	 *
	 * @param StepHandler $h Handler.
	 * @return void
	 */
	public function register( StepHandler $h ): void {
		if ( in_array( $h->stage(), JobRepository::STAGES, true ) ) {
			$this->handlers[ $h->stage() ] = $h;
		}
	}

	/**
	 * Handler of a stage.
	 *
	 * @param string $stage Stage.
	 * @return StepHandler|null
	 */
	public function get( string $stage ): ?StepHandler {
		return $this->handlers[ $stage ] ?? null;
	}

	/**
	 * Stages that have a handler, in pipeline order.
	 *
	 * @return string[]
	 */
	public function stages(): array {
		return array_values( array_intersect( JobRepository::STAGES, array_keys( $this->handlers ) ) );
	}

	/**
	 * Default registry: the collect handler, then the filter.
	 *
	 * @param StepHandler|null $collect Collect handler (null = none).
	 * @return self
	 */
	public static function defaults( ?StepHandler $collect ): self {
		$r = new self();
		if ( null !== $collect ) {
			$r->register( $collect );
		}
		$out = apply_filters( 'dpwap_ai_step_handlers', $r );
		return $out instanceof self ? $out : $r;
	}
}
