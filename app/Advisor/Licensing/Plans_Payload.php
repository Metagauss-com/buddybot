<?php
/**
 * Plan data for the Plans screen and the Overview plan meter (SRS 11 section 10.1; WP-20c).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Bootstrap;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds `/entitlements` `plans[]` from `plans.php`. Trial, account link and renewal date are built in
 * `Rest\StatusController` (the licence client is not touched in this folder).
 * Everything comes from `plans.php`; the JS holds no plan logic and no plan name (LIC-004). Plans are
 * matched by slug, never by numeric plan id (D-088).
 */
final class Plans_Payload {

	/**
	 * OWNER APPROVAL NEEDED (Manvir Badwal, LIC-083, TST-122): display prices stay out of the payload until
	 * this is true and the `plans.php` `display` values equal the billing dashboard. Public price display
	 * is not approved yet.
	 */
	public const PRICES_APPROVED = false;

	/**
	 * [OWNER APPROVAL: Manvir] Trial wording stays out of the status payload until this is true (S-1). The
	 * trial label and note in `StatusController::trial()` are placeholders; flip this only after approval.
	 */
	public const TRIAL_APPROVED = false;

	/**
	 * Rows for the comparison table, in plan order. Features only: no plan carries a numeric usage cap.
	 *
	 * @param string $current Current plan key.
	 * @return array[]
	 */
	public static function plans( string $current ): array {
		$c   = Bootstrap::container();
		$cfg = null !== $c && $c->has( 'plans' ) ? $c->get( 'plans' ) : new LimitConfig();
		$out = array();
		foreach ( $cfg->keys() as $key ) {
			$p = $cfg->plan( $key );
			if ( null === $p ) {
				continue;
			}
			$d     = isset( $p['display'] ) && is_array( $p['display'] ) ? $p['display'] : array();
			$out[] = array(
				'plan'             => $key,
				'label'            => Entitlements::label_for( $key ),
				'current'          => $key === $current,
				'price_usd_year'   => self::PRICES_APPROVED && isset( $d['price_usd_year'] ) ? (int) $d['price_usd_year'] : null,
				'sites'            => (int) ( $d['sites'] ?? 1 ),
				'detectors'        => array(
					'content_decay'   => ! empty( $p['features']['detector.content_decay'] ),
					'cannibalisation' => ! empty( $p['features']['detector.cannibalisation'] ),
					'yoy'             => ! empty( $p['features']['detector.yoy'] ),
				),
				'impact_estimates' => 'full' === ( $p['features']['impact_estimates'] ?? 'basic' ) ? 'full' : 'basic',
				'extras'           => array(
					'multi_provider'        => ! empty( $p['features']['multi_provider'] ),
					'webhook_notifications' => ! empty( $p['features']['webhook_notifications'] ),
					'refine_panel'          => ! empty( $p['features']['refine_panel'] ),
					'image_generation'      => ! empty( $p['features']['image_generation'] ),
					'client_reports'        => ! empty( $p['features']['client_reports'] ),
					'white_label'           => ! empty( $p['features']['white_label'] ),
				),
			);
		}
		return $out;
	}
}
