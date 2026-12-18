<?php
/**
 * GoogleSource contract (SRS 04 GOO-001, 8.2; A-09-2: this is GOO-001's Data_Source).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One data rung. Expected failures come back as \WP_Error; implementations never throw.
 */
interface GoogleSource {

	/**
	 * Source id: internal|csv|sitekit|service_account|oauth_byo|oauth_relay|bing.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Cheap, no network; may use the cached status.
	 *
	 * @return bool
	 */
	public function is_available(): bool;

	/**
	 * Current status.
	 *
	 * @return \BuddyBot\Advisor\Google\Source_Status
	 */
	public function status(): \BuddyBot\Advisor\Google\Source_Status;

	/**
	 * Search analytics rows.
	 *
	 * @param \BuddyBot\Advisor\Google\Window $w          Window.
	 * @param array                           $dimensions page|query.
	 * @param int                             $row_limit  Max rows.
	 * @return \BuddyBot\Advisor\Google\Row_Set|\WP_Error
	 */
	public function fetch_search_analytics( \BuddyBot\Advisor\Google\Window $w, array $dimensions, int $row_limit );

	/**
	 * GA4 report rows.
	 *
	 * @param \BuddyBot\Advisor\Google\Window    $w Window.
	 * @param \BuddyBot\Advisor\Google\Ga4_Query $q Query.
	 * @return \BuddyBot\Advisor\Google\Row_Set|\WP_Error
	 */
	public function fetch_ga4_report( \BuddyBot\Advisor\Google\Window $w, \BuddyBot\Advisor\Google\Ga4_Query $q );

	/**
	 * Properties: list of {family, id, label, permission}.
	 *
	 * @return array|\WP_Error
	 */
	public function list_properties();

	/**
	 * Forgets our own state for this source.
	 *
	 * @return void
	 */
	public function disconnect(): void;
}
