<?php
/**
 * Signal thresholds and the CTR curve (SRS 04 8.4, GOO-093; A-10-12).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Signals;

use BuddyBot\Advisor\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Defaults in one array; filter `dpwap_ai_signal_thresholds`; curve via `dpwap_ai_ctr_curve`.
 */
final class Thresholds {

	public const DEFAULTS = array(
		'striking_distance' => array(
			'position_min'    => 5.0,
			'position_max'    => 20.0,
			'min_impressions' => 100,
			'top_rank'        => 3.0,
		),
		'ctr_gap'           => array(
			'ratio'           => 0.6,
			'min_impressions' => 200,
			'min_bucket_rows' => 30,
		),
		'zero_click'        => array(
			'min_impressions' => 200,
			'max_position'    => 10.0,
		),
		'new_query_cluster' => array(
			'min_query_impressions'   => 30,
			'max_overlap'             => 0.4,
			'jaccard'                 => 0.5,
			'min_cluster_impressions' => 100,
		),
		'orphan_thin'       => array(
			'min_words' => 300,
		),
		'search_gap'        => array(
			'min_count'   => 5,
			'max_overlap' => 0.4,
		),
		'download_demand'   => array(),
	);

	public const CTR_CURVE = array(
		1  => 0.28,
		2  => 0.15,
		3  => 0.10,
		4  => 0.07,
		5  => 0.05,
		6  => 0.04,
		7  => 0.03,
		8  => 0.025,
		9  => 0.02,
		10 => 0.018,
	);

	public const CTR_TAIL = 0.01;

	/**
	 * Resolved thresholds.
	 *
	 * @var array|null
	 */
	private ?array $values = null;

	/**
	 * Resolved curve.
	 *
	 * @var array|null
	 */
	private ?array $curve = null;

	/**
	 * Thresholds of one signal.
	 *
	 * @param string $id Signal id.
	 * @return array
	 */
	public function get( string $id ): array {
		if ( null === $this->values ) {
			$f            = apply_filters( 'dpwap_ai_signal_thresholds', self::DEFAULTS );
			$this->values = is_array( $f ) ? $f : self::DEFAULTS;
		}
		$base = self::DEFAULTS[ $id ] ?? array();
		$got  = isset( $this->values[ $id ] ) && is_array( $this->values[ $id ] ) ? $this->values[ $id ] : array();
		return array_merge( $base, $got );
	}

	/**
	 * Fixed expected CTR for a rounded position (SUG-176 shares this curve).
	 *
	 * @param int $bucket Rounded position.
	 * @return float
	 */
	public function expected_ctr( int $bucket ): float {
		if ( null === $this->curve ) {
			$f           = apply_filters( 'dpwap_ai_ctr_curve', self::CTR_CURVE );
			$this->curve = is_array( $f ) ? $f : self::CTR_CURVE;
		}
		return isset( $this->curve[ $bucket ] ) ? (float) $this->curve[ $bucket ] : self::CTR_TAIL;
	}

	/**
	 * Whether a signal is enabled (`dpwap_ai_signals_enabled`; absent = all registered).
	 *
	 * @param string $id Signal id.
	 * @return bool
	 */
	public function enabled( string $id ): bool {
		$list = Settings::signals_enabled();
		return null === $list || in_array( $id, $list, true );
	}
}
