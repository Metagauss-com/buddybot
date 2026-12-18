<?php
namespace BuddyBot\Advisor\Tests;

require_once __DIR__ . '/NetworkBlockedException.php';

/**
 * Blocks all outbound HTTP in tests (TST-004).
 *
 * Unit (stubbed) process: defines the wp_remote_* functions, which record the URL and throw.
 * Real WordPress process: hooks pre_http_request at priority 1 and returns a WP_Error unless
 * a responder registered with respond() matches the URL.
 */
final class NetworkGuard {

	/** @var array */
	private static $blocked = array();

	/** @var array */
	private static $responders = array();

	public static function install(): void {
		if ( function_exists( 'add_filter' ) && class_exists( 'WP_Http' ) ) {
			add_filter( 'pre_http_request', array( __CLASS__, 'filter_pre_http' ), 1, 3 );
			return;
		}
		require_once __DIR__ . '/network-functions.php';
	}

	/**
	 * Register a canned response for URLs matching the regex (real WP mode only).
	 *
	 * @param string $url_regex Regex matched against the URL.
	 * @param array  $response  WP HTTP response array.
	 */
	public static function respond( string $url_regex, array $response ): void {
		self::$responders[ $url_regex ] = $response;
	}

	public static function record( string $url ): void {
		self::$blocked[] = $url;
	}

	public static function blocked_calls(): array {
		return self::$blocked;
	}

	public static function reset(): void {
		self::$blocked    = array();
		self::$responders = array();
	}

	/**
	 * pre_http_request callback.
	 *
	 * @param mixed  $pre  Preempted value.
	 * @param array  $args Request args.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public static function filter_pre_http( $pre, $args, $url ) {
		foreach ( self::$responders as $regex => $response ) {
			if ( preg_match( $regex, $url ) ) {
				return $response;
			}
		}
		self::record( $url );
		return new \WP_Error( 'dpwap_ai_test_network_blocked', 'Network call blocked in tests: ' . $url );
	}
}
