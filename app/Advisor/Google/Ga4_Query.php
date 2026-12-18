<?php
/**
 * GA4 query value object (SRS 04 GOO-083).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dimensions, metrics, limit, offset and filters.
 */
final class Ga4_Query {

	public const DEFAULT_DIMENSIONS = array( 'pagePath' );
	public const DEFAULT_METRICS    = array( 'screenPageViews', 'engagedSessions', 'userEngagementDuration', 'sessions' );

	/**
	 * Dimensions.
	 *
	 * @var string[]
	 */
	public array $dimensions;

	/**
	 * Metrics.
	 *
	 * @var string[]
	 */
	public array $metrics;

	/**
	 * Row limit.
	 *
	 * @var int
	 */
	public int $limit;

	/**
	 * Offset.
	 *
	 * @var int
	 */
	public int $offset;

	/**
	 * Filters (GA4 dimensionFilter shape).
	 *
	 * @var array
	 */
	public array $filters;

	/**
	 * Constructor.
	 *
	 * @param array $dimensions Dimensions.
	 * @param array $metrics    Metrics.
	 * @param int   $limit      Limit (1..100000).
	 * @param int   $offset     Offset.
	 * @param array $filters    Filters.
	 */
	public function __construct( array $dimensions = self::DEFAULT_DIMENSIONS, array $metrics = self::DEFAULT_METRICS, int $limit = 10000, int $offset = 0, array $filters = array() ) {
		$this->dimensions = array_values( array_map( 'strval', $dimensions ) );
		$this->metrics    = array_values( array_map( 'strval', $metrics ) );
		$this->limit      = max( 1, min( 100000, $limit ) );
		$this->offset     = max( 0, $offset );
		$this->filters    = $filters;
	}
}
