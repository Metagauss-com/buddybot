<?php
/**
 * Budget guard decision (SRS 05 AIP-110/111).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ALLOW, DOWNGRADE( model ) or STOP( reason ), plus notice intents (WP-17 creates notices).
 */
final class Budget_Decision {

	public const ALLOW     = 'allow';
	public const DOWNGRADE = 'downgrade';
	public const STOP      = 'stop';

	/**
	 * Action.
	 *
	 * @var string
	 */
	public string $action = self::ALLOW;

	/**
	 * Model to use on DOWNGRADE.
	 *
	 * @var Model_Info|null
	 */
	public ?Model_Info $model = null;

	/**
	 * Reason: budget_run|budget_day|budget_month|price_unknown|model_deprecated|''.
	 *
	 * @var string
	 */
	public string $reason = '';

	/**
	 * Caller stores runs.stats_json.downgraded = true.
	 *
	 * @var bool
	 */
	public bool $sticky = false;

	/**
	 * Notice intents: array( array( key, cap, period, pct ) ).
	 *
	 * @var array
	 */
	public array $notices = array();

	/**
	 * Remaining per cap: run|day|month => int micros (tokens in tokens mode).
	 *
	 * @var array
	 */
	public array $remaining = array();

	/**
	 * Mode: usd|tokens.
	 *
	 * @var string
	 */
	public string $mode = 'usd';

	/**
	 * Builds a decision.
	 *
	 * @param string $action Action.
	 * @param string $reason Reason.
	 * @return self
	 */
	public static function make( string $action, string $reason = '' ): self {
		$d         = new self();
		$d->action = $action;
		$d->reason = $reason;
		return $d;
	}

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		$a          = get_object_vars( $this );
		$a['model'] = null === $this->model ? null : $this->model->id;
		return $a;
	}
}
