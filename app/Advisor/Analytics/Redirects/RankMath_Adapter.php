<?php
/**
 * Rank Math redirections adapter (table `rank_math_redirections`; VERIFY unread, ships disabled).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Analytics\Redirects;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Active redirections whose sources contain the exact path.
 */
final class RankMath_Adapter extends Redirect_Adapter {

	public const VERIFIED = false;

	/**
	 * Present when Rank Math's class exists.
	 *
	 * @return bool
	 */
	public function present(): bool {
		return class_exists( '\RankMath' );
	}

	/**
	 * Lookup.
	 *
	 * @param string $path Path.
	 * @return string|null
	 */
	protected function lookup( string $path ): ?string {
		return $this->reader()->rank_math_target( ltrim( $path, '/' ) );
	}
}
