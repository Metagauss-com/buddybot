<?php
/**
 * Logging helper for the provider layer (channel `provider`).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Contracts\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes through the container logger when one exists; never throws, never logs secrets (the logger redacts).
 */
final class Provider_Log {

	/**
	 * Messages logged once per request.
	 *
	 * @var array<string,bool>
	 */
	private static array $once = array();

	/**
	 * Logs one line.
	 *
	 * @param string      $level   Level.
	 * @param string      $message Message.
	 * @param array       $context Context (code, original_code, ...).
	 * @param Logger|null $logger  Logger; null = container logger.
	 * @return void
	 */
	public static function write( string $level, string $message, array $context = array(), ?Logger $logger = null ): void {
		try {
			if ( null === $logger ) {
				$c = Bootstrap::container();
				if ( null === $c || ! $c->has( 'logger' ) ) {
					return;
				}
				$logger = $c->get( 'logger' );
			}
			if ( $logger instanceof Logger ) {
				$logger->log( $level, $message, array( 'channel' => 'provider' ) + $context );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Logging never changes a provider result.
		}
	}

	/**
	 * Logs a warning once per request per key.
	 *
	 * @param string $key     Dedupe key.
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	public static function warn_once( string $key, string $message, array $context = array() ): void {
		if ( isset( self::$once[ $key ] ) ) {
			return;
		}
		self::$once[ $key ] = true;
		self::write( 'warning', $message, $context );
	}

	/**
	 * Clears the once-cache.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function reset(): void {
		self::$once = array();
	}
}
