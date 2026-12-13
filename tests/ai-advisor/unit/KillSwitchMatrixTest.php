<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * TST-047: each kill-switch case loads the plugin in a fresh PHP process.
 */
class KillSwitchMatrixTest extends TestCase {

	private $tmp_dirs = array();

	protected function tear_down() {
		foreach ( $this->tmp_dirs as $dir ) {
			if ( is_dir( $dir ) && 0 === strpos( $dir, sys_get_temp_dir() ) ) {
				exec( 'rm -rf ' . escapeshellarg( $dir ) );
			}
		}
		$this->tmp_dirs = array();
		parent::tear_down();
	}

	private static function root() {
		return dirname( __DIR__, 3 );
	}

	/**
	 * Copies the parts of the plugin that load at boot (main file, app/, vendor/) to a temp dir.
	 */
	private function copy_plugin() {
		$dir = sys_get_temp_dir() . '/dpwap-ks-' . uniqid( '', true );
		mkdir( $dir );
		$this->tmp_dirs[] = $dir;
		foreach ( array( 'download-plugin.php', 'app', 'vendor' ) as $part ) {
			exec( 'cp -R ' . escapeshellarg( self::root() . '/' . $part ) . ' ' . escapeshellarg( $dir . '/' ), $o, $rc );
			$this->assertSame( 0, $rc );
		}
		return $dir;
	}

	/**
	 * Runs the loader script; returns [ decoded json, stderr ].
	 */
	private function run_case( array $env ) {
		$err_file = tempnam( sys_get_temp_dir(), 'dpwap-ks-err' );
		$prefix   = '';
		foreach ( $env as $k => $v ) {
			$prefix .= $k . '=' . escapeshellarg( $v ) . ' ';
		}
		$script = self::root() . '/tests/ai-advisor/scripts/load-plugin.php';
		$out    = array();
		exec( 'env ' . $prefix . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' 2>' . escapeshellarg( $err_file ), $out, $rc );
		$stderr = (string) file_get_contents( $err_file );
		unlink( $err_file );
		$this->assertSame( 0, $rc, $stderr . implode( "\n", $out ) );
		$json = json_decode( (string) end( $out ), true );
		$this->assertIsArray( $json, implode( "\n", $out ) . $stderr );
		return array( $json, $stderr );
	}

	private function assert_core_only( array $json, $stderr ) {
		$this->assertSame( '', trim( $stderr ) );
		$this->assertTrue( $json['main_hooks_present'] );
		$this->assertFalse( $json['loader_registered'] );
	}

	public function test_baseline_module_registered() {
		list( $json, $stderr ) = $this->run_case( array() );
		$this->assertSame( '', trim( $stderr ) );
		$this->assertTrue( $json['main_hooks_present'] );
		$this->assertTrue( $json['loader_registered'] );
	}

	public function test_commented_s1_line_core_still_boots() {
		$dir  = $this->copy_plugin();
		$file = $dir . '/download-plugin.php';
		$s1   = "class_exists( '\\DPWAP\\AIAdvisor\\Loader' ) && \\DPWAP\\AIAdvisor\\Loader::register();";
		$src  = file_get_contents( $file );
		$this->assertSame( 1, substr_count( $src, $s1 ) );
		file_put_contents( $file, str_replace( $s1, '// ' . $s1, $src ) );
		list( $json, $stderr ) = $this->run_case( array( 'DPWAP_TEST_PLUGIN_FILE' => $file, 'DPWAP_TEST_SOURCE' => $file ) );
		$this->assert_core_only( $json, $stderr );
	}

	public function test_deleted_module_folder_core_still_boots() {
		$dir = $this->copy_plugin();
		exec( 'rm -rf ' . escapeshellarg( $dir . '/app/AIAdvisor' ) );
		$this->assertDirectoryDoesNotExist( $dir . '/app/AIAdvisor' );
		$file = $dir . '/download-plugin.php';
		list( $json, $stderr ) = $this->run_case( array( 'DPWAP_TEST_PLUGIN_FILE' => $file, 'DPWAP_TEST_SOURCE' => $file ) );
		$this->assert_core_only( $json, $stderr );
	}

	public function test_constant_off_zero_module_hooks() {
		list( $json, $stderr ) = $this->run_case( array( 'DPWAP_TEST_PRESET' => json_encode( array( 'disable_constant' => true ) ) ) );
		$this->assert_core_only( $json, $stderr );
	}

	public function test_filter_off_zero_module_hooks() {
		list( $json, $stderr ) = $this->run_case( array( 'DPWAP_TEST_PRESET' => json_encode( array( 'filter_returns' => array( 'dpwap_ai_enabled' => false ) ) ) ) );
		$this->assert_core_only( $json, $stderr );
	}

	public function test_option_off_zero_module_hooks() {
		list( $json, $stderr ) = $this->run_case( array( 'DPWAP_TEST_PRESET' => json_encode( array( 'options' => array( 'dpwap_ai_module_enabled' => '0' ) ) ) ) );
		$this->assert_core_only( $json, $stderr );
	}
}
