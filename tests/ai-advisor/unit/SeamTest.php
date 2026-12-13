<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use DPWAP\AIAdvisor\Uninstaller;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class SeamTest extends TestCase {

	const S1 = "class_exists( '\\DPWAP\\AIAdvisor\\Loader' ) && \\DPWAP\\AIAdvisor\\Loader::register();";
	const S1U = "class_exists( '\\DPWAP\\AIAdvisor\\Uninstaller' ) && \\DPWAP\\AIAdvisor\\Uninstaller::run();";
	const S3 = "do_action( 'dpwap_after_download',";

	private static function root() {
		return dirname( __DIR__, 3 );
	}

	private static function lines( $rel ) {
		return array_map( 'trim', file( self::root() . '/' . $rel, FILE_IGNORE_NEW_LINES ) );
	}

	private static function index_of( array $lines, $needle, $start = 0 ) {
		foreach ( $lines as $i => $l ) {
			if ( $i >= $start && 0 === strpos( $l, $needle ) ) {
				return $i;
			}
		}
		return -1;
	}

	public function test_s1_line_present_exactly_once_and_before_gate() {
		$lines = self::lines( 'download-plugin.php' );
		$this->assertSame( 1, count( array_keys( $lines, self::S1, true ) ) );
		$s1   = array_search( self::S1, $lines, true );
		$auto = self::index_of( $lines, "require_once dirname( DPWAP_PLUGIN_FILE ) . '/vendor/autoload.php';" );
		$gate = self::index_of( $lines, 'if ( ! is_admin() ) {' );
		$act  = self::index_of( $lines, 'register_activation_hook(' );
		$this->assertGreaterThan( $auto, $s1 );
		$this->assertGreaterThan( $s1, $gate );
		$this->assertGreaterThan( $gate, $act );
		$this->assertSame( '// AI Content Automator module (removable), see app/AIAdvisor/README-MODULE.md.', $lines[ $s1 - 1 ] );
	}

	public function test_old_inline_gate_removed() {
		$src = file_get_contents( self::root() . '/download-plugin.php' );
		$this->assertStringNotContainsString( 'if( !is_admin() ) return;', $src );
		$this->assertSame( 1, substr_count( $src, 'if ( ! is_admin() ) {' ) );
		$this->assertStringContainsString( "if ( ! defined( 'DPWAP_VERSION' ) ) {", $src );
	}

	public function test_s1u_is_first_statement_of_dpwap_func_uninstall() {
		$lines = self::lines( 'download-plugin.php' );
		$fn    = self::index_of( $lines, 'function dpwap_func_uninstall() {' );
		$this->assertGreaterThan( -1, $fn );
		$this->assertSame( self::S1U, $lines[ $fn + 1 ] );
		$this->assertSame( 1, count( array_keys( $lines, self::S1U, true ) ) );
	}

	public function test_uninstall_function_calls_module_uninstaller_once() {
		if ( file_exists( DPWAP_PLUGINS_TEMP ) ) {
			$this->markTestSkipped( DPWAP_PLUGINS_TEMP . ' exists; dpwap_func_uninstall() would delete its files.' );
		}
		$this->assertTrue( function_exists( 'dpwap_func_uninstall' ) );
		$before = Uninstaller::run_count();
		dpwap_func_uninstall();
		$this->assertSame( $before + 1, Uninstaller::run_count() );
	}

	public static function s3_sites() {
		// File => list of [ expected next non-blank line prefix ].
		return array(
			'app/Plugins/Base.php' => array( '\\DPWAP\\Main::dpwap_record_free_download();', '\\DPWAP\\Main::dpwap_record_free_download();' ),
			'app/Themes/Base.php'  => array( '\\DPWAP\\Main::dpwap_record_free_download();' ),
			'download-plugin.php'  => array( 'dpwap_export_bulk_csv($data,$filename);', '}' ),
		);
	}

	public function test_s3_lines_match_documented_call_sites() {
		foreach ( self::s3_sites() as $file => $expected_next ) {
			$lines = self::lines( $file );
			$found = array();
			foreach ( $lines as $i => $l ) {
				if ( 0 === strpos( $l, self::S3 ) ) {
					$found[] = $lines[ $i + 1 ];
				}
			}
			$this->assertSame( $expected_next, $found, $file );
		}
		// The bulk post export fires inside the per-post loop.
		$lines = self::lines( 'download-plugin.php' );
		$fn    = self::index_of( $lines, 'function dpwap_handle_bulk_download(' );
		$s3    = self::index_of( $lines, self::S3, $fn );
		$this->assertSame( '$data[] = [\'post\' => $post, \'meta\' => $meta_data];', $lines[ $s3 - 1 ] );
	}

	public function test_no_uninstall_php_in_plugin_root() {
		$this->assertFileDoesNotExist( self::root() . '/uninstall.php' );
	}

	public function test_no_module_reference_in_core_outside_seams() {
		$out = array();
		$rc  = 0;
		exec( escapeshellarg( self::root() . '/bin/check-coupling.sh' ) . ' 2>&1', $out, $rc );
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
	}

	public function test_module_registers_no_activation_hook() {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::root() . '/app/AIAdvisor', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'php' !== $f->getExtension() ) {
				continue;
			}
			$src = file_get_contents( $f->getPathname() );
			$this->assertSame( 0, preg_match( '/register_(activation|deactivation|uninstall)_hook|uninstall_\{?\$?plugin/', $src ), $f->getPathname() );
		}
	}
}
