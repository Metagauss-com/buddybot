<?php
/**
 * GoogleSource contract (SRS 04 GOO-001, 8.2; A-09-2: this is GOO-001's Data_Source).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Contracts;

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
	 * @return \DPWAP\AIAdvisor\Google\Source_Status
	 */
	public function status(): \DPWAP\AIAdvisor\Google\Source_Status;

	/**
	 * Search analytics rows.
	 *
	 * @param \DPWAP\AIAdvisor\Google\Window $w          Window.
	 * @param array                          $dimensions page|query.
	 * @param int                            $row_limit  Max rows.
	 * @return \DPWAP\AIAdvisor\Google\Row_Set|\WP_Error
	 */
	public function fetch_search_analytics( \DPWAP\AIAdvisor\Google\Window $w, array $dimensions, int $row_limit );

	/**
	 * GA4 report rows.
	 *
	 * @param \DPWAP\AIAdvisor\Google\Window    $w Window.
	 * @param \DPWAP\AIAdvisor\Google\Ga4_Query $q Query.
	 * @return \DPWAP\AIAdvisor\Google\Row_Set|\WP_Error
	 */
	public function fetch_ga4_report( \DPWAP\AIAdvisor\Google\Window $w, \DPWAP\AIAdvisor\Google\Ga4_Query $q );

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
