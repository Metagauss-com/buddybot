<?php
/**
 * Recording WP_CLI double applying WP-CLI's two registration rules (D-102):
 * the callable's class must already be loadable, and a name may not be both a leaf and a group.
 *
 * @package BuddyBot\Advisor\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, PEAR.NamingConventions.ValidClassName -- test double mirroring the WP-CLI class name.

/**
 * WP_CLI double.
 */
class WP_CLI {

	/**
	 * Registered commands.
	 *
	 * @var array
	 */
	public static $commands = array();

	/**
	 * Registration errors.
	 *
	 * @var array
	 */
	public static $errors = array();

	/**
	 * Registered hooks: name => callables.
	 *
	 * @var array
	 */
	public static $hooks = array();

	/**
	 * Records a hook (WP-CLI's `before_invoke:<command>` and friends).
	 *
	 * @param string   $when     Hook name.
	 * @param callable $callback Callback.
	 * @return void
	 */
	public static function add_hook( $when, $callback ) {
		self::$hooks[ $when ][] = $callback;
	}

	/**
	 * Records an error and stops like WP-CLI (an exception so tests can catch it).
	 *
	 * @param string $message Message.
	 * @return void
	 * @throws \RuntimeException Always.
	 */
	public static function error( $message ) {
		throw new \RuntimeException( (string) $message );
	}

	/**
	 * Records a command.
	 *
	 * @param string $name     Command.
	 * @param mixed  $callable Callable.
	 * @return bool
	 */
	public static function add_command( $name, $callable ) {
		if ( is_array( $callable ) && is_string( $callable[0] ) && ! class_exists( $callable[0], false ) ) {
			self::$errors[] = 'Callable for ' . $name . ' does not exist';
			return false;
		}
		foreach ( array_keys( self::$commands ) as $other ) {
			if ( 0 === strpos( $name, $other . ' ' ) || 0 === strpos( $other, $name . ' ' ) ) {
				self::$errors[] = $name . ' conflicts with ' . $other;
			}
		}
		self::$commands[ $name ] = $callable;
		return true;
	}
}
