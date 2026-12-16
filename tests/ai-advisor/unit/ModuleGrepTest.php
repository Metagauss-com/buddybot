<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req TST-036
 * @covers-req NFR-011
 */
class ModuleGrepTest extends TestCase {

	private function files() {
		$root = dirname( __DIR__, 3 );
		$it   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/app/AIAdvisor', \FilesystemIterator::SKIP_DOTS ) );
		$out  = array();
		foreach ( $it as $f ) {
			if ( 'php' === $f->getExtension() ) {
				$out[ substr( $f->getPathname(), strlen( $root ) + 1 ) ] = file_get_contents( $f->getPathname() );
			}
		}
		ksort( $out );
		return $out;
	}

	public function test_single_network_path() {
		$hits = array();
		foreach ( $this->files() as $rel => $src ) {
			$n = preg_match_all( '/\bwp_remote_request\s*\(/', $src );
			if ( $n ) {
				$hits[ $rel ] = $n;
			}
			$this->assertDoesNotMatchRegularExpression( '/\b(wp_remote_(get|post|head)|wp_safe_remote_\w+|curl_\w+|fsockopen)\s*\(|file_get_contents\(\s*[\'"]http/', $src, $rel );
		}
		$this->assertSame( array( 'app/AIAdvisor/Http/Client.php' => 1 ), $hits );
	}

	public function test_secret_options_read_only_in_secret_store() {
		foreach ( $this->files() as $rel => $src ) {
			if ( in_array( $rel, array( 'app/AIAdvisor/Support/Secret_Store.php', 'app/AIAdvisor/Uninstaller.php', 'app/AIAdvisor/Storage/Options.php' ), true ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/get_option\(\s*(Options::(PROVIDER_KEYS|GOOGLE_SA|GOOGLE_RELAY)\b|[\'"]dpwap_ai_(provider_keys|google_sa|google_relay)[\'"])/', $src, $rel );
		}
	}

	public function test_no_return_true_and_base64_decode_only_in_encryption() {
		foreach ( $this->files() as $rel => $src ) {
			$this->assertStringNotContainsString( '__return_true', $src, $rel );
			if ( 'app/AIAdvisor/Support/Encryption.php' !== $rel ) {
				$this->assertDoesNotMatchRegularExpression( '/\bbase64_decode\s*\(/', $src, $rel );
			}
		}
	}

	/**
	 * @covers-req LOG-021
	 */
	public function test_no_error_log_or_network_in_logging_health_diagnostics() {
		foreach ( $this->files() as $rel => $src ) {
			if ( ! preg_match( '#^app/AIAdvisor/(Logging|Health|Diagnostics)/|^app/AIAdvisor/Support/ErrorCatalogue\.php$#', $rel ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/\b(error_log|wp_remote_\w+|curl_\w+|fsockopen)\s*\(/', $src, $rel );
		}
	}

	/**
	 * @covers-req AIP-001
	 * @covers-req AIP-003
	 * @covers-req NFR-020
	 */
	public function test_providers_folder_rules() {
		$n = 0;
		foreach ( $this->files() as $rel => $src ) {
			if ( 0 !== strpos( $rel, 'app/AIAdvisor/Providers/' ) ) {
				continue;
			}
			++$n;
			$this->assertDoesNotMatchRegularExpression( '/\bwp_remote_|\bcurl_|\bfsockopen|\berror_log\(|\bvendor\/|Anthropic\\\\|OpenAI\\\\|Google\\\\Cloud/', $src, $rel );
			$this->assertDoesNotMatchRegularExpression( '/CoreBridge|DPWAP\\\\Main\b/', $src, $rel );
			$this->assertDoesNotMatchRegularExpression( '/\bsleep\s*\(/', $src, $rel );
		}
		$this->assertGreaterThan( 20, $n );
		foreach ( $this->files() as $rel => $src ) {
			if ( 'app/AIAdvisor/Providers/Provider_Registry.php' === $rel ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/new\s+[A-Za-z_\\\\]*_Provider\s*\(/', $src, $rel . ' constructs a provider outside the registry' );
		}
	}
}
