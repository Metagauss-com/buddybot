<?php
/**
 * Base of the built-in redirect-plugin adapters (SRS 03 DAT-082 step 5; A-10-16).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Analytics\Redirects;

use BuddyBot\Advisor\Storage\Repository\ThirdPartyRedirects;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks `dpwap_ai_resolve_redirect` only when the adapter is verified and its plugin is present.
 * Unverified adapters ship disabled (constant VERIFIED false); the filter stays open to third parties.
 */
abstract class Redirect_Adapter {

	public const VERIFIED = false;

	/**
	 * Reader.
	 *
	 * @var ThirdPartyRedirects|null
	 */
	protected ?ThirdPartyRedirects $reader = null;

	/**
	 * Whether the plugin is present (function/class/option guard only; no table read).
	 *
	 * @return bool
	 */
	abstract public function present(): bool;

	/**
	 * Target URL for a request path, or null.
	 *
	 * @param string $path Path (with query when any).
	 * @return string|null
	 */
	abstract protected function lookup( string $path ): ?string;

	/**
	 * Whether this adapter may run.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return true === static::VERIFIED && $this->present();
	}

	/**
	 * Hooks the filter when enabled.
	 *
	 * @return bool Whether hooked.
	 */
	public function register(): bool {
		if ( ! $this->enabled() ) {
			return false;
		}
		add_filter( 'dpwap_ai_resolve_redirect', array( $this, 'filter' ), 20, 2 );
		return true;
	}

	/**
	 * Filter callback: keeps an earlier answer.
	 *
	 * @param mixed  $target Earlier target or null.
	 * @param string $url    Normalised URL.
	 * @return mixed
	 */
	public function filter( $target, $url ) {
		if ( is_string( $target ) && '' !== $target ) {
			return $target;
		}
		$parts = (array) wp_parse_url( (string) $url );
		$path  = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		$t     = $this->lookup( $path );
		return null === $t ? $target : $t;
	}

	/**
	 * Reader (lazy).
	 *
	 * @return ThirdPartyRedirects
	 */
	protected function reader(): ThirdPartyRedirects {
		if ( null === $this->reader ) {
			$this->reader = new ThirdPartyRedirects();
		}
		return $this->reader;
	}

	/**
	 * Built-in adapters.
	 *
	 * @return Redirect_Adapter[]
	 */
	public static function all(): array {
		return array( new Redirection_Adapter(), new RankMath_Adapter(), new YoastPremium_Adapter() );
	}
}
