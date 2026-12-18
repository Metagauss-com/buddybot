<?php
/**
 * Status, budget, entitlements, onboarding, consent preview, estimate, insights, dashboard,
 * connections and ui-state routes of bbai/v1 (SRS 08 5.2; 09 UIX-027, 030, 033, 042, 043; WP-17b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Providers\Tiers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-mostly routes. No provider or Google call from any of them (estimate and consent preview
 * are PHP only).
 */
final class StatusController {

	public const QUALITIES = array( 'economy', 'balanced', 'premium' );

	/**
	 * Estimate per quality level (05 section 12) through the `wp bbai estimate` code path. No run
	 * row, no AI call.
	 *
	 * @param string|null $quality One of QUALITIES, or null for all three.
	 * @param array       $scope   RunCreate scope (post_ids narrows the post count).
	 * @return array
	 */
	public static function estimate_payload( ?string $quality, array $scope = array() ): array {
		$posts  = ! empty( $scope['post_ids'] ) ? count( (array) $scope['post_ids'] ) : self::post_count();
		$levels = null === $quality ? self::QUALITIES : array( $quality );
		$out    = array();
		foreach ( $levels as $q ) {
			$e         = Commands::estimate_run( $posts, '', Tiers::profile( $q ) );
			$out[ $q ] = array(
				'low_micros'      => (int) $e->low_micros,
				'expected_micros' => (int) $e->expected_micros,
				'max_micros'      => (int) $e->max_micros,
				'unit'            => (string) $e->unit,
				'price_known'     => (bool) $e->price_known,
				'banner'          => (string) $e->banner,
			);
		}
		return array(
			'posts'               => $posts,
			'levels'              => $out,
			'price_table_version' => (string) ( isset( $e ) ? $e->price_version : '' ),
			'ai_calls'            => 0,
		);
	}

	/**
	 * Published posts of the supported post types.
	 *
	 * @return int
	 */
	public static function post_count(): int {
		$n = 0;
		foreach ( Eligibility::post_types() as $type ) {
			$c  = wp_count_posts( $type );
			$n += isset( $c->publish ) ? (int) $c->publish : 0;
		}
		return $n;
	}
}
