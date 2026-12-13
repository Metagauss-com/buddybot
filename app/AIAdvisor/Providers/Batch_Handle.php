<?php
/**
 * Batch handle (SRS 05 section 1; shape only, WP-08 uses it).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Providers;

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
}
