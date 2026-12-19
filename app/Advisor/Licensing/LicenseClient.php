<?php
/**
 * Licence client contract (SRS 11 LIC-032, LIC-039).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What FreemiusSource needs from the Freemius SDK. The SDK adapter implementing it is FreemiusClient
 * (WP-20a); tests use a fake. Only FreemiusSource::refresh() calls it.
 */
interface LicenseClient {

	/**
	 * SDK loaded and initialised.
	 *
	 * @return bool
	 */
	public function is_available(): bool;

	/**
	 * Opted in or licence entered (LIC-040).
	 *
	 * @return bool
	 */
	public function is_registered(): bool;

	/**
	 * LIC-039: the only Freemius check allowed.
	 *
	 * @return bool
	 */
	public function can_use_premium_code(): bool;

	/**
	 * Freemius plan slug/name: '' | free | plus | pro | agency.
	 *
	 * @return string
	 */
	public function plan_name(): string;

	/**
	 * Freemius plan id (not used for mapping, D-088).
	 *
	 * @return int
	 */
	public function plan_id(): int;

	/**
	 * Whether on a trial.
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
	 * Licence id (hashed before storage, never stored).
	 *
	 * @return int|null
	 */
	public function license_id(): ?int;

	/**
	 * Sites allowed by the licence.
	 *
	 * @return int|null
	 */
	public function sites_allowed(): ?int;
}
