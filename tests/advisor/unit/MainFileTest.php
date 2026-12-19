<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Standalone main file and uninstall.php (replaces the Download Plugin seam tests, D-076).
 */
class MainFileTest extends TestCase {

	const SLUG = 'buddybot-ai-custom-ai-assistant-and-chat-agent';

	private static function root() {
		return dirname( __DIR__, 3 );
	}

	/**
	 * Code statements of a PHP file (comments, whitespace and the open tag removed).
	 */
	private static function statements( $rel ) {
		$out = '';
		foreach ( token_get_all( file_get_contents( self::root() . '/' . $rel ) ) as $t ) {
			if ( is_array( $t ) && in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG ), true ) ) {
				continue;
			}
			$out .= is_array( $t ) ? $t[1] : $t;
		}
		return array_values( array_filter( explode( ';', $out ) ) );
	}

	public function test_main_file_name_is_unchanged() {
		$this->assertFileExists( self::root() . '/buddybot.php' );
		$this->assertSame( self::SLUG, basename( self::root() ) );
	}

	public function test_header_values() {
		$src = file_get_contents( self::root() . '/buddybot.php' );
		$expected = array(
			'Plugin Name'       => 'BuddyBot AI - Custom AI Assistant and Chat Agent',
			'Version'           => '2.0.0',
			'Requires at least' => '6.6',
			'Requires PHP'      => '7.4',
			'Author URI'        => 'https://profiles.wordpress.org/buddybot/',
			'License'           => 'GPL v2 or later',
			'Text Domain'       => self::SLUG,
		);
		foreach ( $expected as $key => $value ) {
			$this->assertSame( 1, preg_match( '/^ \* ' . preg_quote( $key, '/' ) . ':\s+(.+)$/m', $src, $m ), $key );
			$this->assertSame( $value, trim( $m[1] ), $key );
		}
		foreach ( array( 'Requires Plugins', 'Domain Path', 'Network' ) as $absent ) {
			$this->assertSame( 0, preg_match( '/^ \* ' . $absent . ':/m', $src ), $absent );
		}
	}

	/**
	 * @covers-req ARC-120
	 */
	public function test_main_file_has_exactly_four_statements() {
		$this->assertSame(
			array(
				"defined('ABSPATH')||exit",
				"defined('BBAI_PLUGIN_FILE')||define('BBAI_PLUGIN_FILE',__FILE__)",
				"require_once__DIR__.'/app/Advisor/Loader.php'",
				'\\BuddyBot\\Advisor\\Loader::register()',
			),
			self::statements( 'buddybot.php' )
		);
	}

	/**
	 * @covers-req ARC-120
	 */
	public function test_loader_files_use_no_syntax_newer_than_php_5_6() {
		foreach ( array( 'buddybot.php', 'uninstall.php', 'app/Advisor/Loader.php', 'app/Advisor/Uninstaller.php' ) as $rel ) {
			$src = file_get_contents( self::root() . '/' . $rel );
			$this->assertDoesNotMatchRegularExpression( '/\?\?|\bfn\s*\(|\)\s*:\s*\??[a-z]+\s*\{|^\s*(public|private|protected)\s+(?!static\b|function\b|const\b)\??[a-z]+\s+\$/mi', $src, $rel );
		}
	}

	/**
	 * @covers-req ARC-172
	 */
	public function test_uninstall_php_content() {
		$this->assertSame(
			array(
				"defined('WP_UNINSTALL_PLUGIN')||exit",
				"require_once__DIR__.'/app/Advisor/Uninstaller.php'",
				'\\BuddyBot\\Advisor\\Uninstaller::run()',
			),
			self::statements( 'uninstall.php' )
		);
	}

	public function test_main_file_registers_only_module_boot_and_no_lifecycle_hooks() {
		$boot = 0;
		foreach ( $GLOBALS['bbai_test_hooks'] as $h ) {
			$this->assertNotContains( $h[0], array( 'activation', 'deactivation', 'uninstall' ) );
			if ( 'plugins_loaded' === $h[1] && array( 'BuddyBot\Advisor\Loader', 'boot' ) === $h[2] ) {
				++$boot;
			}
		}
		$this->assertLessThanOrEqual( 1, $boot );
	}

	public function test_module_registers_no_activation_hook() {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::root() . '/app/Advisor', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'php' !== $f->getExtension() || false !== strpos( $f->getPathname(), '/Licensing/freemius/' ) ) {
				continue; // The vendored Freemius SDK registers its own hooks (WP-20a, recorded).
			}
			$src = file_get_contents( $f->getPathname() );
			$this->assertSame( 0, preg_match( '/register_(activation|deactivation|uninstall)_hook|uninstall_\{?\$?plugin/', $src ), $f->getPathname() );
		}
	}

	public function test_standalone_check_passes() {
		$out = array();
		$rc  = 0;
		exec( escapeshellarg( self::root() . '/bin/check-standalone.sh' ) . ' 2>&1', $out, $rc );
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
	}
}
