<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Providers\OpenAI_Compatible_Provider;

/**
 * Base URL rules of the OpenAI-compatible adapter (AIP-011; A-08-3).
 *
 * @covers-req AIP-011
 * @covers-req NFR-013
 */
class CompatUrlValidationTest extends \WP_UnitTestCase {

	private function reason( $url, $local ) {
		$r = OpenAI_Compatible_Provider::validate_base_url( $url, $local );
		return true === $r ? 'ok' : $r->get_error_data()['raw_code'];
	}

	public function test_https_required_for_remote_hosts() {
		$this->assertSame( 'ok', $this->reason( 'https://8.8.8.8/v1', false ) );
		$this->assertSame( 'base_url_insecure', $this->reason( 'http://8.8.8.8/v1', false ) );
		$this->assertSame( 'base_url_insecure', $this->reason( 'http://8.8.8.8/v1', true ), 'local flag does not open http to remote hosts' );
	}

	public function test_local_hosts_over_http_only_with_local_server() {
		foreach ( array( 'http://localhost:11434/v1', 'http://127.0.0.1:1234/v1', 'http://[::1]:8080/v1' ) as $url ) {
			$this->assertSame( 'ok', $this->reason( $url, true ), $url );
			$this->assertSame( 'base_url_insecure', $this->reason( $url, false ), $url );
		}
	}

	public function test_dot_local_names_are_not_local() {
		$this->assertSame( 'base_url_insecure', $this->reason( 'http://ollama.local:11434/v1', true ) );
	}

	public function test_blocked_ip_literals_even_with_local_server() {
		foreach ( array( 'http://169.254.169.254/v1', 'https://169.254.1.1/v1', 'http://0.0.0.0/v1', 'https://[fd00::1]/v1', 'https://[fe80::1]/v1', 'https://[::]/v1' ) as $url ) {
			$this->assertSame( 'base_url_blocked_ip', $this->reason( $url, true ), $url );
		}
	}

	public function test_private_ranges_refused_for_remote() {
		$this->assertSame( 'base_url_unsafe', $this->reason( 'https://10.0.0.5/v1', false ) );
		$this->assertSame( 'base_url_unsafe', $this->reason( 'https://192.168.1.10/v1', true ) );
	}

	public function test_userinfo_query_and_fragment_refused() {
		$this->assertSame( 'base_url_parts', $this->reason( 'https://user:pw@8.8.8.8/v1', false ) );
		$this->assertSame( 'base_url_parts', $this->reason( 'https://8.8.8.8/v1?x=1', false ) );
		$this->assertSame( 'base_url_parts', $this->reason( 'https://8.8.8.8/v1#f', false ) );
		$this->assertSame( 'base_url_missing', $this->reason( '', false ) );
		$this->assertSame( 'base_url_invalid', $this->reason( 'not a url', false ) );
	}
}
