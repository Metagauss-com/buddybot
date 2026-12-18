<?php
/**
 * Free-build router: the active provider for every tier (SRS 05 AIP-163; TST-189 free half).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Contracts\AiProvider;
use BuddyBot\Advisor\Contracts\Provider_Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns Provider_Registry::active() for every tier; null when nothing is configured.
 */
final class Single_Provider_Router implements Provider_Router {

	/**
	 * Registry.
	 *
	 * @var Provider_Registry
	 */
	private Provider_Registry $registry;

	/**
	 * Constructor.
	 *
	 * @param Provider_Registry $registry Registry.
	 */
	public function __construct( Provider_Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Provider for a tier.
	 *
	 * @param string $tier Tier.
	 * @return AiProvider|null
	 */
	public function for_tier( string $tier ): ?AiProvider {
		unset( $tier );
		return $this->registry->active();
	}

	/**
	 * The router the module uses: `dpwap_ai_provider_router` may replace the single router with
	 * another Provider_Router (premium multi-provider, WP-20); anything else is ignored.
	 *
	 * @param Provider_Registry $registry Registry.
	 * @return Provider_Router
	 */
	public static function resolve( Provider_Registry $registry ): Provider_Router {
		$single   = new self( $registry );
		$filtered = apply_filters( 'dpwap_ai_provider_router', $single, $registry );
		return $filtered instanceof Provider_Router ? $filtered : $single;
	}
}
