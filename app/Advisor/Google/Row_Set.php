<?php
/**
 * Normalised rows of one fetch (SRS 04 8.2).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rows with exactly the 8.2 keys.
 */
final class Row_Set implements \Countable {

	public const KEYS = array( 'source', 'window', 'page_url', 'post_id', 'query', 'clicks', 'impressions', 'ctr', 'position', 'extra' );

	/**
	 * Source id that answered.
	 *
	 * @var string
	 */
	public string $source;

	/**
	 * Family gsc|ga4|wp.
	 *
	 * @var string
	 */
	public string $family;

	/**
	 * Rows.
	 *
	 * @var array[]
	 */
	public array $rows = array();

	/**
	 * Whether more rows existed than were returned.
	 *
	 * @var bool
	 */
	public bool $truncated = false;

	/**
	 * Meta (sampling, thresholding, property_quota, skipped).
	 *
	 * @var array
	 */
	public array $meta = array();

	/**
	 * Constructor.
	 *
	 * @param string $source Source.
	 * @param string $family Family.
	 */
	public function __construct( string $source, string $family ) {
		$this->source = $source;
		$this->family = $family;
	}

	/**
	 * Adds one row, keeping only the 8.2 keys.
	 *
	 * @param Window $w   Window.
	 * @param array  $row Row values.
	 * @return void
	 */
	public function add( Window $w, array $row ): void {
		$this->rows[] = array(
			'source'      => $this->source,
			'window'      => $w->label,
			'page_url'    => (string) ( $row['page_url'] ?? '' ),
			'post_id'     => (int) ( $row['post_id'] ?? 0 ),
			'query'       => (string) ( $row['query'] ?? '' ),
			'clicks'      => (int) ( $row['clicks'] ?? 0 ),
			'impressions' => (int) ( $row['impressions'] ?? 0 ),
			'ctr'         => (float) ( $row['ctr'] ?? 0 ),
			'position'    => (float) ( $row['position'] ?? 0 ),
			'extra'       => is_array( $row['extra'] ?? null ) ? $row['extra'] : array(),
		);
	}

	/**
	 * Row count.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->rows );
	}

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return array(
			'source'    => $this->source,
			'family'    => $this->family,
			'rows'      => $this->rows,
			'truncated' => $this->truncated,
			'meta'      => $this->meta,
		);
	}
}
