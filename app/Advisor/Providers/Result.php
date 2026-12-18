<?php
/**
 * Normalised provider result (SRS 05 section 1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One successful answer. Pure value object.
 */
final class Result {

	public const FINISH_REASONS = array( 'complete', 'truncated', 'refusal', 'filtered', 'other' );

	/**
	 * Parsed object (null if parse failed).
	 *
	 * @var array|null
	 */
	public ?array $json = null;

	/**
	 * Raw model text (stored in jobs.output only, never in the ledger or logs).
	 *
	 * @var string
	 */
	public string $raw_text = '';

	/**
	 * Finish reason (FINISH_REASONS).
	 *
	 * @var string
	 */
	public string $finish_reason = 'complete';

	/**
	 * Provider id.
	 *
	 * @var string
	 */
	public string $provider = '';

	/**
	 * Model that actually answered.
	 *
	 * @var string
	 */
	public string $model = '';

	/**
	 * Usage; null when the provider did not report it.
	 *
	 * @var Usage|null
	 */
	public ?Usage $usage = null;

	/**
	 * Provider request id.
	 *
	 * @var string
	 */
	public string $request_id = '';

	/**
	 * Latency in ms.
	 *
	 * @var int
	 */
	public int $latency_ms = 0;

	/**
	 * Cost in micro-units, 0 if unknown (see cost_estimated).
	 *
	 * @var int
	 */
	public int $cost_micros = 0;

	/**
	 * True when price unknown or usage derived.
	 *
	 * @var bool
	 */
	public bool $cost_estimated = false;

	/**
	 * Call metadata: downgraded (bool), budget_notices (array).
	 *
	 * @var array
	 */
	public array $meta = array();

	/**
	 * Normalised finish reason.
	 *
	 * @param string $reason Reason.
	 * @return string
	 */
	public static function normalise_finish( string $reason ): string {
		return in_array( $reason, self::FINISH_REASONS, true ) ? $reason : 'other';
	}

	/**
	 * Array form (usage as array).
	 *
	 * @return array
	 */
	public function to_array(): array {
		$a          = get_object_vars( $this );
		$a['usage'] = null === $this->usage ? null : $this->usage->to_array();
		return $a;
	}
}
