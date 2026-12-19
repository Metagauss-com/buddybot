<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * WP-20d: the readme External services section is generated from one data file and checked (NFR-053, NFR-058, TST-082, LIC-041).
 *
 * @covers-req NFR-053
 * @covers-req NFR-058
 * @covers-req TST-082
 * @covers-req LIC-041
 */
class ExternalServicesTest extends TestCase {

	/** @var string */
	private $root;

	/** @var string */
	private $tmp;

	public function set_up() {
		parent::set_up();
		$this->root = dirname( __DIR__, 3 );
		$this->tmp  = sys_get_temp_dir() . '/bbai-es-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp . '/Providers', 0777, true );
	}

	public function tear_down() {
		foreach ( (array) glob( $this->tmp . '/Providers/*' ) as $f ) {
			unlink( $f );
		}
		foreach ( (array) glob( $this->tmp . '/*' ) as $f ) {
			is_dir( $f ) ? rmdir( $f ) : unlink( $f );
		}
		@rmdir( $this->tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- test cleanup.
		parent::tear_down();
	}

	private function run_check( $extra = '', &$out = null ) {
		exec( 'php ' . escapeshellarg( $this->root . '/bin/readme-external-services.php' ) . ' --check ' . $extra . ' 2>&1', $out, $rc );
		$out = implode( "\n", $out );
		return $rc;
	}

	private function data() {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/' );
		}
		return require $this->root . '/app/Advisor/external-services.php';
	}

	public function test_real_tree_passes() {
		$this->assertSame( 0, $this->run_check( '', $out ), $out );
		$this->assertStringContainsString( '6 provider classes', $out );
	}

	public function test_planted_extra_provider_class_fails() {
		foreach ( glob( $this->root . '/app/Advisor/Providers/*_Provider.php' ) as $f ) {
			copy( $f, $this->tmp . '/Providers/' . basename( $f ) );
		}
		copy( $this->root . '/app/Advisor/Providers/Gemini_Provider.php', $this->tmp . '/Providers/Planted_Provider.php' );
		$this->assertSame( 1, $this->run_check( '--providers=' . escapeshellarg( $this->tmp . '/Providers' ), $out ) );
		$this->assertStringContainsString( 'provider class Planted_Provider has no entry', $out );
	}

	public function test_entry_without_a_class_fails() {
		copy( $this->root . '/app/Advisor/Providers/Gemini_Provider.php', $this->tmp . '/Providers/Gemini_Provider.php' );
		$this->assertSame( 1, $this->run_check( '--providers=' . escapeshellarg( $this->tmp . '/Providers' ), $out ) );
		$this->assertStringContainsString( 'entry Anthropic_Provider in external-services.php has no provider class', $out );
	}

	public function test_edited_readme_line_fails_and_names_the_difference() {
		$readme = (string) file_get_contents( $this->root . '/readme.txt' );
		$edited = str_replace( '* Terms: https://www.anthropic.com/legal/commercial-terms', '* Terms: https://example.com/edited', $readme );
		$this->assertNotSame( $readme, $edited );
		file_put_contents( $this->tmp . '/readme.txt', $edited );
		$this->assertSame( 1, $this->run_check( '--readme=' . escapeshellarg( $this->tmp . '/readme.txt' ), $out ) );
		$this->assertStringContainsString( 'differs from the data file', $out );
		$this->assertStringContainsString( 'example.com/edited', $out );
	}

	public function test_freemius_entry_states_what_is_sent_and_when() {
		$f = $this->data()['services']['freemius'];
		foreach ( array( 'site address', 'licence key', 'opt in', 'skip' ) as $needle ) {
			$this->assertStringContainsString( $needle, strtolower( $f['sent'] ), $needle );
		}
		$this->assertSame( 'https://freemius.com/terms/', $f['terms'] );
		$this->assertSame( 'https://freemius.com/privacy/', $f['privacy'] );
	}

	/**
	 * Every remote host in the plugin PHP is named in the data file (or is a schema, licence or profile link).
	 */
	public function test_every_remote_host_in_php_is_in_the_data_file() {
		$data  = $this->data();
		$known = array( 'json-schema.org', 'www.gnu.org', 'profiles.wordpress.org', 'getbuddybot.com' );
		foreach ( $data['providers'] as $e ) {
			$known = array_merge( $known, isset( $e['hosts'] ) ? $e['hosts'] : array() );
		}
		foreach ( $data['services'] as $e ) {
			$known = array_merge( $known, $e['hosts'] );
		}
		$files = array( $this->root . '/buddybot.php', $this->root . '/uninstall.php' );
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root . '/app/Advisor', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			$p = $f->getPathname();
			if ( $f->isFile() && 'php' === $f->getExtension() && false === strpos( $p, '/Licensing/freemius/' ) && false === strpos( $p, '/node_modules/' ) && false === strpos( $p, '/assets/' ) && basename( $p ) !== 'external-services.php' ) {
				$files[] = $p;
			}
		}
		$bad = array();
		foreach ( $files as $file ) {
			foreach ( token_get_all( (string) file_get_contents( $file ) ) as $t ) {
				if ( is_array( $t ) && T_CONSTANT_ENCAPSED_STRING === $t[0] && preg_match_all( '#https?://([A-Za-z0-9.-]+)#', $t[1], $m ) ) {
					foreach ( $m[1] as $host ) {
						if ( ! in_array( $host, $known, true ) ) {
							$bad[] = substr( $file, strlen( $this->root ) + 1 ) . ':' . $t[2] . ' ' . $host;
						}
					}
				}
			}
		}
		$this->assertSame( array(), $bad );
	}
}
