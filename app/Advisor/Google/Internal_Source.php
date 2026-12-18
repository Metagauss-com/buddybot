<?php
/**
 * The `internal` rung (SRS 04 7.2, GOO-003): always available, zero network.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Contracts\GoogleSource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps Internal_Signals; serves no Google family.
 */
final class Internal_Source implements GoogleSource {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'internal';
	}

	/**
	 * Always available.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * Status: connected for the wp family.
	 *
	 * @return Source_Status
	 */
	public function status(): Source_Status {
		return new Source_Status( 'internal', 'connected', array( 'wp' => true ), array( 'granularity' => 'aggregate' ) );
	}

	/**
	 * Not supported.
	 *
	 * @param Window $w          Window.
	 * @param array  $dimensions Dimensions.
	 * @param int    $row_limit  Limit.
	 * @return \WP_Error
	 */
	public function fetch_search_analytics( Window $w, array $dimensions, int $row_limit ) {
		unset( $w, $dimensions, $row_limit );
		return Errors::not_supported( 'internal' );
	}

	/**
	 * Not supported.
	 *
	 * @param Window    $w Window.
	 * @param Ga4_Query $q Query.
	 * @return \WP_Error
	 */
	public function fetch_ga4_report( Window $w, Ga4_Query $q ) {
		unset( $w, $q );
		return Errors::not_supported( 'internal' );
	}

	/**
	 * No properties.
	 *
	 * @return array
	 */
	public function list_properties() {
		return array();
	}

	/**
	 * Nothing to forget.
	 *
	 * @return void
	 */
	public function disconnect(): void {
	}

	/**
	 * Signals of posts (on demand, stored nowhere; A-09-9).
	 *
	 * @param int[] $post_ids Post ids.
	 * @return array
	 */
	public function signals( array $post_ids ): array {
		return ( new Internal_Signals() )->collect( $post_ids );
	}
}
