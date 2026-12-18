<?php
/**
 * Yoast SEO Premium redirects adapter (option `wpseo-premium-redirects-base`; VERIFY unread, ships disabled).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Analytics\Redirects;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plain redirects stored by Yoast Premium in one option (origin => {url, type}).
 */
final class YoastPremium_Adapter extends Redirect_Adapter {

	public const VERIFIED = false;
	public const OPTION   = 'wpseo-premium-redirects-base';

	/**
	 * Present when Yoast Premium's version constant is defined.
	 *
	 * @return bool
	 */
	public function present(): bool {
		return defined( 'WPSEO_PREMIUM_VERSION' );
	}

	/**
	 * Lookup.
	 *
	 * @param string $path Path.
	 * @return string|null
	 */
	protected function lookup( string $path ): ?string {
		$map = get_option( self::OPTION, array() );
		if ( ! is_array( $map ) ) {
			return null;
		}
		foreach ( array( ltrim( $path, '/' ), untrailingslashit( ltrim( $path, '/' ) ) ) as $key ) {
			if ( isset( $map[ $key ]['url'] ) && is_string( $map[ $key ]['url'] ) && '' !== $map[ $key ]['url'] ) {
				$u = $map[ $key ]['url'];
				return 1 === preg_match( '#^https?://#i', $u ) ? $u : home_url( '/' . ltrim( $u, '/' ) );
			}
		}
		return null;
	}
}
