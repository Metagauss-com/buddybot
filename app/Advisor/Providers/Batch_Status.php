<?php
/**
 * Batch status (SRS 05 section 1; shape only, WP-08 uses it).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Batch state and counts.
 */
final class Batch_Status {

	public const STATES = array( 'in_progress', 'ended', 'expired', 'failed' );

	/**
	 * State (STATES).
	 *
	 * @var string
	 */
	public string $state = 'in_progress';

	/**
	 * Counts by result type.
	 *
	 * @var array
	 */
	public array $counts = array();

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}
}
