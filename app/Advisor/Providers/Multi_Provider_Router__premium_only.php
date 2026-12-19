<?php
/**
 * Premium router: the right connected provider for each tier (SRS 05 AIP-163, SRS 11 LIC-037; WP-20b).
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
 * Digest and summary work (TRIAGE) goes to the cheapest connected provider; analysis, verify and
 * writing work (ANALYSIS, DRAFT) goes to the strongest. With one connected provider, or when no
 * connected provider has a model for the tier, the active provider answers (the free behaviour).
 * Ties go to the active provider, then to the lowest provider id, so the choice is deterministic.
 * The budget guard, ledger and circuit breaker stay per provider and are not touched here.
 */
final class Multi_Provider_Router implements Provider_Router {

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
	 * Provider for a tier; null when nothing is configured.
	 *
	 * @param string $tier Tier.
	 * @return AiProvider|null
	 */
	public function for_tier( string $tier ): ?AiProvider {
		$active = $this->registry->active();
		$rows   = array();
		foreach ( $this->registry->all() as $id => $provider ) {
			if ( ! $provider->is_configured() ) {
				continue;
			}
			$model = $provider->resolve_model( $tier );
			if ( null === $model ) {
				continue;
			}
			$rows[] = array(
				'provider' => $provider,
				'id'       => (string) $id,
				'rank'     => Tiers::hint_rank( $model->tier_hint ),
				'price'    => self::price( $model ),
				'active'   => null !== $active && $active->id() === $provider->id() ? 0 : 1,
			);
		}
		if ( count( $rows ) < 2 ) {
			return array() === $rows ? $active : $rows[0]['provider'];
		}
		$cheapest = Tiers::TRIAGE === $tier;
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $cheapest ): int {
				$by = $cheapest ? array( $a['price'], $a['rank'] ) <=> array( $b['price'], $b['rank'] ) : $b['rank'] <=> $a['rank'];
				return 0 !== $by ? $by : array( $a['active'], $a['id'] ) <=> array( $b['active'], $b['id'] );
			}
		);
		return $rows[0]['provider'];
	}

	/**
	 * Input plus output price in micros per million tokens; an unknown price sorts last when the cheapest wins.
	 *
	 * @param Model_Info $model Model.
	 * @return int
	 */
	private static function price( Model_Info $model ): int {
		if ( null === $model->price_in_micros || null === $model->price_out_micros ) {
			return PHP_INT_MAX;
		}
		return $model->price_in_micros + $model->price_out_micros;
	}
}
