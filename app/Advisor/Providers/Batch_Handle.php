<?php
/**
 * Batch handle (SRS 05 section 1; shape only, WP-08 uses it).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Submitted batch.
 */
final class Batch_Handle {

	/**
	 * Provider id.
	 *
	 * @var string
	 */
	public string $provider = '';

	/**
	 * Provider batch id.
	 *
	 * @var string
	 */
	public string $id = '';

	/**
	 * Submitted at (GMT Y-m-d H:i:s).
	 *
	 * @var string
	 */
	public string $submitted_gmt = '';

	/**
	 * Request custom ids.
	 *
	 * @var string[]
	 */
	public array $custom_ids = array();

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * Rebuilds a handle stored by to_array() (runs.cursor_json.batches, WP-12). Unknown keys ignored.
	 *
	 * @param array $a Stored array.
	 * @return self
	 */
	public static function from_array( array $a ): self {
		$h                = new self();
		$h->provider      = is_string( $a['provider'] ?? null ) ? $a['provider'] : '';
		$h->id            = is_string( $a['id'] ?? null ) ? $a['id'] : '';
		$h->submitted_gmt = is_string( $a['submitted_gmt'] ?? null ) ? $a['submitted_gmt'] : '';
		$h->custom_ids    = is_array( $a['custom_ids'] ?? null ) ? $a['custom_ids'] : array();
		return $h;
	}
}
