<?php
/**
 * Provider_Router contract (SRS 05 AIP-163).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Callers ask for a tier, never a provider. The free build ships Providers\Single_Provider_Router.
 */
interface Provider_Router {

	/**
	 * Provider for a tier; null when nothing is configured (callers return dpwap_ai_not_configured, A-06-5).
	 *
	 * @param string $tier Tier.
	 * @return AiProvider|null
	 */
	public function for_tier( string $tier ): ?AiProvider;
}
