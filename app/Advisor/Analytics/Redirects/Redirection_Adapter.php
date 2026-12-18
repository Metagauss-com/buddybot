<?php
/**
 * Redirection plugin adapter (table `redirection_items`; VERIFY unread, ships disabled).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Analytics\Redirects;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plain (non-regex) enabled items only.
 */
final class Redirection_Adapter extends Redirect_Adapter {

	public const VERIFIED = false;

	/**
	 * Present when the plugin's version constant is defined.
	 *
	 * @return bool
	 */
	public function present(): bool {
		return defined( 'REDIRECTION_VERSION' );
	}

	/**
	 * Lookup.
	 *
	 * @param string $path Path.
	 * @return string|null
	 */
	protected function lookup( string $path ): ?string {
		return $this->reader()->redirection_target( $path );
	}
}
