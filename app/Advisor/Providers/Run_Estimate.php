<?php
/**
 * Dry-run estimate (SRS 05 AIP-130..134).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Result of Estimator::run(). Money in integer micro-units; invariant max >= expected >= low.
 */
final class Run_Estimate {

	/**
	 * Low (0.7 x expected).
	 *
	 * @var int
	 */
	public int $low_micros = 0;

	/**
	 * Expected.
	 *
	 * @var int
	 */
	public int $expected_micros = 0;

	/**
	 * Estimated maximum (1.5 x expected).
	 *
	 * @var int
	 */
	public int $max_micros = 0;

	/**
	 * Input tokens.
	 *
	 * @var int
	 */
	public int $tokens_in = 0;

	/**
	 * Output tokens.
	 *
	 * @var int
	 */
	public int $tokens_out = 0;

	/**
	 * False when any stage model has no price (USD fields are then 0).
	 *
	 * @var bool
	 */
	public bool $price_known = true;

	/**
	 * Unit.
	 *
	 * @var string
	 */
	public string $unit = 'usd_micros';

	/**
	 * Stage => { calls, tokens_in, tokens_out, model, batch, calibration, expected_micros }.
	 *
	 * @var array
	 */
	public array $per_stage = array();

	/**
	 * Tier => model id.
	 *
	 * @var array
	 */
	public array $models = array();

	/**
	 * Assumptions: list of { key, values } (WP-17/18 render them).
	 *
	 * @var array
	 */
	public array $assumptions = array();

	/**
	 * Caps: run|day|month => { cap, remaining }.
	 *
	 * @var array
	 */
	public array $caps = array();

	/**
	 * Translated one-sentence banner when max exceeds a remaining cap, else ''.
	 *
	 * @var string
	 */
	public string $banner = '';

	/**
	 * Calibration factor applied overall (calibrated / uncalibrated expected; 1.0 without history).
	 *
	 * @var float
	 */
	public float $calibration = 1.0;

	/**
	 * Catalogue version.
	 *
	 * @var string
	 */
	public string $price_version = '';

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}
}
