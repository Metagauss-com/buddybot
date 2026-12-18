<?php
/**
 * Cost estimate of one request (SRS 05 section 1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integer micro-units; when price_known is false the money fields are 0 and the token fields carry the estimate.
 */
final class Cost_Estimate {

	/**
	 * Low.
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
	 * Max.
	 *
	 * @var int
	 */
	public int $max_micros = 0;

	/**
	 * Input tokens (all prompt tokens).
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
	 * Price known.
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
	 * Model id.
	 *
	 * @var string
	 */
	public string $model = '';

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
