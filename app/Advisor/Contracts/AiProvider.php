<?php
/**
 * AiProvider contract (SRS 05 section 1, AIP-001, D-025).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Contracts;

use BuddyBot\Advisor\Providers\Batch_Handle;
use BuddyBot\Advisor\Providers\Capabilities;
use BuddyBot\Advisor\Providers\Cost_Estimate;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Providers\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI provider (text generation) contract. Only Providers\Provider_Registry constructs adapters.
 *
 * No method throws for expected failures: they return WP_Error with a SRS 05 6.1 code (AIP-002).
 */
interface AiProvider {

	/**
	 * Provider id (Providers\Provider_Ids value).
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Human label.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Capabilities.
	 *
	 * @return Capabilities
	 */
	public function capabilities(): Capabilities;

	/**
	 * Key present (or WP client supported). Never makes a network call.
	 *
	 * @return bool
	 */
	public function is_configured(): bool;

	/**
	 * Models of this provider from the catalogue.
	 *
	 * @return Model_Info[]
	 */
	public function list_models(): array;

	/**
	 * Resolves a tier to the mapped model.
	 *
	 * @param string $tier Tier.
	 * @return Model_Info|null
	 */
	public function resolve_model( string $tier ): ?Model_Info;

	/**
	 * Cost estimate of one request.
	 *
	 * @param Request $request Request.
	 * @return Cost_Estimate
	 */
	public function estimate_cost( Request $request ): Cost_Estimate;

	/**
	 * One synchronous, stateless call.
	 *
	 * @param Request $request Request.
	 * @return \BuddyBot\Advisor\Providers\Result|\WP_Error
	 */
	public function complete( Request $request );

	/**
	 * Submits a batch; may return WP_Error dpwap_ai_not_supported.
	 *
	 * @param Request[] $requests Requests.
	 * @return Batch_Handle|\WP_Error
	 */
	public function submit_batch( array $requests );

	/**
	 * Polls a batch.
	 *
	 * @param Batch_Handle $handle Handle.
	 * @return \BuddyBot\Advisor\Providers\Batch_Status|\WP_Error
	 */
	public function poll_batch( Batch_Handle $handle );

	/**
	 * Batch results keyed by Request::$custom_id.
	 *
	 * @param Batch_Handle $handle Handle.
	 * @return array|\WP_Error
	 */
	public function fetch_batch_results( Batch_Handle $handle );

	/**
	 * Cheap connectivity/auth check.
	 *
	 * @return true|\WP_Error
	 */
	public function test_connection();
}
