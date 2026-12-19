<?php
/**
 * WP-CLI registration path (D-102): `wp bbai purge` must resolve without the module
 * autoloader, and no command name may be both a leaf and a group.
 *
 * @package BuddyBot\Advisor\Tests
 */

namespace BuddyBot\Advisor\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @covers-req ARC-143
 */
final class CliRegistrationTest extends TestCase {

	/**
	 * Defines a recording WP_CLI double that applies WP-CLI's own two registration rules.
	 *
	 * @return void
	 */
	private static function fake_wp_cli() {
		if ( ! defined( 'WP_CLI' ) ) {
			define( 'WP_CLI', true );
		}
		if ( ! class_exists( '\WP_CLI', false ) ) {
			require dirname( __DIR__ ) . '/fixtures/cli/fake-wp-cli.php';
		}
	}

	/**
	 * Loader::register() runs before any autoloader exists: the purge callable must be a loaded class.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_purge_registers_without_autoloader() {
		self::fake_wp_cli();
		$ref = new \ReflectionProperty( \BuddyBot\Advisor\Loader::class, 'registered' );
		$ref->setAccessible( true );
		$ref->setValue( null, false );
		\BuddyBot\Advisor\Loader::register();

		$this->assertSame( array(), \WP_CLI::$errors );
		$this->assertArrayHasKey( 'bbai purge', \WP_CLI::$commands );
		$cb = \WP_CLI::$commands['bbai purge'];
		$this->assertSame( \BuddyBot\Advisor\Loader::class, ltrim( $cb[0], '\\' ) );
		$this->assertTrue( method_exists( $cb[0], $cb[1] ) );
	}

	/**
	 * Every Bootstrap command registers; no leaf/group clash (`bbai plan` is a group).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_bootstrap_commands_have_no_leaf_group_clash() {
		self::fake_wp_cli();
		class_exists( \BuddyBot\Advisor\Cli\Commands::class );
		class_exists( \BuddyBot\Advisor\Cli\Runner_Commands::class );
		class_exists( \BuddyBot\Advisor\Cli\Pipeline_Commands::class );
		class_exists( \BuddyBot\Advisor\Cli\Suggestion_Commands::class );
		class_exists( \BuddyBot\Advisor\Cli\DemoCommand::class );
		\WP_CLI::add_command( 'bbai purge', array( \BuddyBot\Advisor\Loader::class, 'cli_purge' ) );
		\BuddyBot\Advisor\Bootstrap::register_cli_commands();

		$this->assertSame( array(), \WP_CLI::$errors );
		$this->assertArrayNotHasKey( 'bbai plan', \WP_CLI::$commands );
		$this->assertArrayHasKey( 'bbai plan status', \WP_CLI::$commands );
		foreach ( array( 'bbai pipeline plan', 'bbai candidates run', 'bbai candidates instant', 'bbai fingerprint', 'bbai demo seed', 'bbai demo clear' ) as $name ) {
			$this->assertArrayHasKey( $name, \WP_CLI::$commands );
		}
		foreach ( \WP_CLI::$commands as $name => $cb ) {
			$this->assertTrue( is_callable( $cb ), $name );
		}
	}

	/**
	 * WP-21d (F-04): every command except purge carries a before_invoke kill switch hook.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_every_command_but_purge_has_the_kill_switch_hook() {
		self::fake_wp_cli();
		class_exists( \BuddyBot\Advisor\Cli\Commands::class );
		class_exists( \BuddyBot\Advisor\Cli\Runner_Commands::class );
		class_exists( \BuddyBot\Advisor\Cli\Pipeline_Commands::class );
		class_exists( \BuddyBot\Advisor\Cli\Suggestion_Commands::class );
		class_exists( \BuddyBot\Advisor\Cli\DemoCommand::class );
		\WP_CLI::add_command( 'bbai purge', array( \BuddyBot\Advisor\Loader::class, 'cli_purge' ) );
		\BuddyBot\Advisor\Bootstrap::register_cli_commands();

		$this->assertGreaterThan( 40, count( \WP_CLI::$commands ) );
		foreach ( array_keys( \WP_CLI::$commands ) as $name ) {
			if ( 'bbai purge' === $name ) {
				$this->assertArrayNotHasKey( 'before_invoke:bbai purge', \WP_CLI::$hooks, 'purge must keep working when the module is off' );
				continue;
			}
			$this->assertSame( array( array( \BuddyBot\Advisor\Bootstrap::class, 'cli_kill_switch' ) ), \WP_CLI::$hooks[ 'before_invoke:' . $name ], $name );
		}
	}

	/**
	 * WP-21d (F-04): the hook refuses once the filter is added after load, and passes otherwise.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_kill_switch_hook_refuses_after_a_late_filter_and_passes_otherwise() {
		self::fake_wp_cli();
		\BuddyBot\Advisor\Bootstrap::cli_kill_switch();
		$this->assertTrue( true, 'enabled: no error' );
		$GLOBALS['bbai_test_filter_returns']['bbai_enabled'] = false;
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'BuddyBot is switched off' );
		\BuddyBot\Advisor\Bootstrap::cli_kill_switch();
	}
}
