<?php
/**
 * Runner WP_Error builder (SRS 08 5.4 codes; 10 code map).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `dpwap_ai_<code>` errors with the catalogue's translated admin message.
 */
final class Run_Errors {

	/**
	 * Builds an error.
	 *
	 * @param string $code Short code (throttled, run_active, consent_required, no_data_source, locked, not_found, run_not_active).
	 * @param array  $data Data (status, ids, dates; never secrets).
	 * @return \WP_Error
	 */
	public static function make( string $code, array $data = array() ): \WP_Error {
		$entry = ErrorCatalogue::get( ErrorCatalogue::for_code( $code ) );
		return new \WP_Error( 'dpwap_ai_' . $code, (string) ( $entry['admin_message'] ?? '' ), $data );
	}
}
