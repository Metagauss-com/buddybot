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
 * The only place that decides plan and feature access (LIC-004, LIC-050). No numeric plan caps (F-01). Implemented by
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
	 * Whether a feature is allowed (flag, and registered capability for premium-only features).
	 *
	 * @param string $feature Feature id, e.g. detector.content_decay.
	 * @return bool
	 */
	public function can( string $feature ): bool;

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
