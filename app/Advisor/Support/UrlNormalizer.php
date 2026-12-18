<?php
/**
 * URL normalisation for page_map lookups (SRS 03 DAT-080/081).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Produces the canonical lookup form of a URL and its sha1 hash.
 * Resolution to posts (DAT-082..) is not done here.
 */
final class UrlNormalizer {

	public const DEFAULT_TRACKING = array( 'utm_*', 'gclid', 'fbclid', 'msclkid', 'mc_cid', 'mc_eid', 'ref', '_ga', '_gl' );
	public const ALLOWED_QUERY    = array( 'p', 'page_id', 'attachment_id' );

	/**
	 * Home scheme (lower-case).
	 *
	 * @var string
	 */
	private string $home_scheme;

	/**
	 * Home host (lower-case).
	 *
	 * @var string
	 */
	private string $home_host;

	/**
	 * Permalink structure.
	 *
	 * @var string
	 */
	private string $structure;

	/**
	 * Tracking parameter patterns ('*' suffix = prefix match).
	 *
	 * @var string[]
	 */
	private array $tracking;

	/**
	 * Whether a language plugin uses the ?lang= parameter mode.
	 *
	 * @var bool
	 */
	private bool $lang_param_mode;

	/**
	 * Constructor.
	 *
	 * @param string $home_url            Site home URL.
	 * @param string $permalink_structure Value of the permalink_structure option.
	 * @param array  $tracking_params     Tracking parameter patterns.
	 * @param bool   $lang_param_mode     Keep the 'lang' argument.
	 */
	public function __construct( string $home_url, string $permalink_structure, array $tracking_params = array(), bool $lang_param_mode = false ) {
		$parts                 = self::parse( $home_url );
		$this->home_scheme     = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$this->home_host       = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$this->structure       = $permalink_structure;
		$this->tracking        = array_values( array_map( 'strval', $tracking_params ? $tracking_params : self::DEFAULT_TRACKING ) );
		$this->lang_param_mode = $lang_param_mode;
	}

	/**
	 * Builds a normaliser from the WordPress environment.
	 *
	 * @return self
	 */
	public static function from_wp(): self {
		/**
		 * Filters the tracking parameters removed from URLs (DAT-080 step 5).
		 *
		 * @param string[] $params Parameter names; a trailing '*' matches a prefix.
		 */
		$tracking = (array) apply_filters( 'dpwap_ai_url_tracking_params', self::DEFAULT_TRACKING );
		return new self( (string) home_url(), (string) get_option( 'permalink_structure', '' ), $tracking );
	}

	/**
	 * Normalises a raw URL (DAT-080 steps 1-8).
	 *
	 * @param string $raw Raw URL.
	 * @return array{status:string,url:string,hash:string} status ok|foreign|invalid.
	 */
	public function normalise( string $raw ): array {
		$invalid = array(
			'status' => 'invalid',
			'url'    => '',
			'hash'   => '',
		);

		// (1) Parse; reject non-http(s).
		$parts = self::parse( trim( $raw ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $invalid;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return $invalid;
		}

		// (2) Lower-case; map www/scheme variants of the home host; other hosts are foreign.
		$host = strtolower( $parts['host'] );
		if ( self::strip_www( $host ) !== self::strip_www( $this->home_host ) ) {
			return array(
				'status' => 'foreign',
				'url'    => '',
				'hash'   => '',
			);
		}
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		$scheme = $this->home_scheme;
		$host   = $this->home_host;

		// (3) Default ports and the fragment are dropped.
		if ( 80 === $port || 443 === $port ) {
			$port = 0;
		}

		// (4) Percent-encoding normalised.
		$path = isset( $parts['path'] ) ? self::normalise_percent( $parts['path'] ) : '';
		if ( '' === $path ) {
			$path = '/';
		}

		// (5) Tracking and non-allow-listed args removed; the rest sorted.
		$query = isset( $parts['query'] ) ? $this->filter_query( $parts['query'] ) : '';

		// (6) Leading /index.php segment when the structure uses PATHINFO permalinks.
		if ( 0 === strpos( $this->structure, '/index.php/' ) ) {
			if ( '/index.php' === $path ) {
				$path = '/';
			} elseif ( 0 === strpos( $path, '/index.php/' ) ) {
				$path = substr( $path, strlen( '/index.php' ) );
			}
		}

		// (7) Trailing slash follows the permalink structure; file URLs have none.
		if ( '/' !== $path ) {
			$trimmed = rtrim( $path, '/' );
			if ( '' === $trimmed ) {
				$path = '/';
			} elseif ( preg_match( '~/[^/]+\.[A-Za-z0-9]{1,5}$~', $trimmed ) ) {
				$path = $trimmed;
			} elseif ( '/' === substr( $this->structure, -1 ) ) {
				$path = $trimmed . '/';
			} else {
				$path = $trimmed;
			}
		}

		$url = $scheme . '://' . $host . ( $port ? ':' . $port : '' ) . $path . ( '' !== $query ? '?' . $query : '' );

		// (8) Hash.
		return array(
			'status' => 'ok',
			'url'    => $url,
			'hash'   => Hasher::url_hash( $url ),
		);
	}

	/**
	 * Parses a URL (wp_parse_url when WordPress is loaded).
	 *
	 * @param string $url URL.
	 * @return array|false
	 */
	private static function parse( string $url ) {
		if ( function_exists( 'wp_parse_url' ) ) {
			return wp_parse_url( $url );
		}
		return parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- fallback when WordPress is not loaded (unit tests)
	}

	/**
	 * Host without a leading 'www.' (registrable-host approximation, A-03-8).
	 *
	 * @param string $host Host.
	 * @return string
	 */
	private static function strip_www( string $host ): string {
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Decodes percent-encoded unreserved characters and upper-cases the hex of the rest.
	 *
	 * @param string $s Path or query component.
	 * @return string
	 */
	private static function normalise_percent( string $s ): string {
		return (string) preg_replace_callback(
			'/%([0-9A-Fa-f]{2})/',
			static function ( array $m ): string {
				$chr = chr( (int) hexdec( $m[1] ) );
				if ( preg_match( '/^[A-Za-z0-9\-._~]$/', $chr ) ) {
					return $chr;
				}
				return '%' . strtoupper( $m[1] );
			},
			$s
		);
	}

	/**
	 * Filters and sorts a query string.
	 *
	 * @param string $query Raw query string.
	 * @return string
	 */
	private function filter_query( string $query ): string {
		$allowed = self::ALLOWED_QUERY;
		if ( $this->lang_param_mode ) {
			$allowed[] = 'lang';
		}
		$keep = array();
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$kv   = explode( '=', $pair, 2 );
			$name = strtolower( rawurldecode( $kv[0] ) );
			if ( $this->is_tracking( $name ) || ! in_array( $name, $allowed, true ) ) {
				continue;
			}
			$value  = isset( $kv[1] ) ? self::normalise_percent( $kv[1] ) : '';
			$keep[] = array( $name, $value );
		}
		usort(
			$keep,
			static function ( array $a, array $b ): int {
				return strcmp( $a[0] . '=' . $a[1], $b[0] . '=' . $b[1] );
			}
		);
		$out = array();
		foreach ( $keep as $kv ) {
			$out[] = $kv[0] . '=' . $kv[1];
		}
		return implode( '&', $out );
	}

	/**
	 * Whether a parameter name is a tracking parameter.
	 *
	 * @param string $name Lower-case parameter name.
	 * @return bool
	 */
	private function is_tracking( string $name ): bool {
		foreach ( $this->tracking as $pattern ) {
			$pattern = strtolower( $pattern );
			if ( '*' === substr( $pattern, -1 ) ) {
				if ( 0 === strpos( $name, substr( $pattern, 0, -1 ) ) ) {
					return true;
				}
			} elseif ( $name === $pattern ) {
				return true;
			}
		}
		return false;
	}
}
