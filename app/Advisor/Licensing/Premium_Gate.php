<?php
/**
 * The one place the premium code is let in (SRS 11 LIC-036; WP-20b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The inner block below is removed from the free zip by the deployment step: every `if` whose condition
 * calls a premium-suffixed SDK method is premium-only code (see bin/lib/strip-premium.php, which applies
 * the same rule to the free tree of the harness). In the free tree this method returns false.
 */
final class Premium_Gate {

	/**
	 * Includes the premium loader when the licence allows premium code to run.
	 *
	 * @return bool Whether the premium loader ran.
	 */
	public static function load(): bool {
		if ( ! function_exists( 'bbai_fs' ) || null === bbai_fs() ) {
			return false;
		}
		if ( bbai_fs()->can_use_premium_code__premium_only() ) {
			require_once dirname( __DIR__ ) . '/Premium/Loader__premium_only.php';
			\BuddyBot\Advisor\Premium\Premium_Loader::boot();
			return true;
		}
		return false;
	}
}
