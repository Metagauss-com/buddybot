<?php
/**
 * Estimator inputs (SRS 05 AIP-131).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plain typed inputs with SRS defaults. No I/O.
 */
final class Run_Plan {

	/**
	 * Provider id ('' = the active provider).
	 *
	 * @var string
	 */
	public string $provider = '';

	/**
	 * Quality profile.
	 *
	 * @var string
	 */
	public string $profile = 'balanced';

	/**
	 * Economy mode (batch prices for digest where the model has them, AIP-143).
	 *
	 * @var bool
	 */
	public bool $economy = false;

	/**
	 * Posts needing (re)digest.
	 *
	 * @var int
	 */
	public int $n_digest = 0;

	/**
	 * Average digest input size in characters.
	 *
	 * @var int
	 */
	public int $avg_digest_chars = 6000;

	/**
	 * Voice profile missing or stale.
	 *
	 * @var bool
	 */
	public bool $voice_needed = false;

	/**
	 * Planned candidate count N.
	 *
	 * @var int
	 */
	public int $candidates = 0;

	/**
	 * Expected edits E.
	 *
	 * @var int
	 */
	public int $edits = 0;

	/**
	 * Expected new posts P.
	 *
	 * @var int
	 */
	public int $new_posts = 0;

	/**
	 * Sections per new post S.
	 *
	 * @var int
	 */
	public int $sections = 6;

	/**
	 * Verify pass per suggestion.
	 *
	 * @var bool
	 */
	public bool $verify = true;

	/**
	 * Retry allowance (0.1 = +10 %).
	 *
	 * @var float
	 */
	public float $retry_allowance = 0.0;
}
