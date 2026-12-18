<?php
/**
 * PSR-4 autoloader for the module namespace (ARC-180..182).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps BuddyBot\Advisor\ classes to files under the module folder.
 */
final class Autoloader {

	const PREFIX = 'BuddyBot\\Advisor\\';

	/**
	 * Module base directory; '' until registered.
	 *
	 * @var string
	 */
	private static string $base = '';

	/**
	 * Registers the autoloader once (prepended, ARC-181).
	 *
	 * @param string $base_dir Module base directory.
	 * @return void
	 */
	public static function register( string $base_dir ): void {
		if ( '' !== self::$base ) {
			return;
		}
		self::$base = rtrim( $base_dir, '/\\' );
		spl_autoload_register( array( self::class, 'load' ), true, true );
	}

	/**
	 * Loads a module class file, ignoring other prefixes.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( string $class_name ): void {
		if ( '' === self::$base || 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( self::PREFIX ) );
		$file     = self::$base . '/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
