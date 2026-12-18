<?php
/**
 * Entitlement contract.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plan and licence entitlement contract (SRS 11 section 5.2, snake_case per A-11-5).
 *
 * The only place that decides plan, limits, usage and throttle (LIC-004, LIC-050). Implemented by
 * Licensing\Entitlements. Reads stored data only; never makes a remote call (LIC-051).
 */
interface Entitlement {

	/**
	 * Effective plan key.
	 *
	 * @return string free|plus|pro|agency.
	 */
	public function plan_key(): string;

	/**
	 * Translated plan label, e.g. "BuddyBot Plus".
	 *
	 * @return string
	 */
	public function plan_label(): string;

	/**
	 * Winning source.
	 *
	 * @return array{type:string,detail:string} type freemius|forced|default.
	 */
	public function source(): array;

	/**
	 * Whether the effective plan comes from an active trial.
	 *
	 * @return bool
	 */
	public function is_trial(): bool;

	/**
	 * Trial end (GMT) or null.
	 *
	 * @return string|null
	 */
	public function trial_ends_gmt(): ?string;

	/**
	 * Configured limit of the effective plan; -1 = unlimited. Never a WP_Error.
	 *
	 * @param string $key Limit or feature key.
	 * @return int|bool|string
	 */
	public function limit( string $key );

	/**
	 * Whether a feature is allowed (flag, and registered capability for premium-only features).
	 *
	 * @param string $feature Feature id, e.g. detector.content_decay.
	 * @return bool
	 */
	public function can( string $feature ): bool;

	/**
	 * Usage of a meter in its current window.
	 *
	 * @param string $meter suggestions|new_posts|runs.
	 * @return \BuddyBot\Advisor\Licensing\Usage
	 */
	public function usage( string $meter ): \BuddyBot\Advisor\Licensing\Usage;

	/**
	 * Asks for units of a meter for one run. Never throws.
	 *
	 * @param string $meter     suggestions|runs.
	 * @param int    $requested Units wanted.
	 * @param array  $context   new_posts (int), run_started_gmt (string).
	 * @return \BuddyBot\Advisor\Licensing\ThrottleDecision
	 */
	public function reserve( string $meter, int $requested, array $context = array() ): \BuddyBot\Advisor\Licensing\ThrottleDecision;

	/**
	 * Records consumption; idempotent by suggestion id.
	 *
	 * @param string $meter         Meter.
	 * @param int    $units         Units.
	 * @param int    $suggestion_id Suggestion id.
	 * @return void
	 */
	public function consume( string $meter, int $units, int $suggestion_id ): void;

	/**
	 * Returns an unused reservation.
	 *
	 * @param \BuddyBot\Advisor\Licensing\ThrottleDecision $d Decision.
	 * @return void
	 */
	public function release( \BuddyBot\Advisor\Licensing\ThrottleDecision $d ): void;

	/**
	 * Re-resolves the plan from its sources and updates the snapshot. Never throws.
	 *
	 * @return void
	 */
	public function refresh(): void;

	/**
	 * Diagnostics/UI view; no secrets (licence hash only).
	 *
	 * @return array
	 */
	public function snapshot(): array;
}
