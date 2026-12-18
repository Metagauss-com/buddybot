<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Tests\NetworkBlockedException;
use BuddyBot\Advisor\Tests\NetworkGuard;

class NetworkGuardTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		NetworkGuard::reset();
	}

	protected function tear_down() {
		NetworkGuard::reset();
		parent::tear_down();
	}

	public function test_wp_remote_get_is_blocked_and_recorded() {
		try {
			wp_remote_get( 'https://example.test/a' );
			$this->fail( 'Expected NetworkBlockedException' );
		} catch ( NetworkBlockedException $e ) {
			$this->assertSame( 'Network call blocked in tests: https://example.test/a', $e->getMessage() );
		}
		$this->assertSame( array( 'https://example.test/a' ), NetworkGuard::blocked_calls() );
	}

	public function test_wp_remote_post_is_blocked() {
		$this->expectException( NetworkBlockedException::class );
		wp_remote_post( 'https://example.test/b', array( 'body' => 'x' ) );
	}

	public function test_reset_clears_recorded_calls() {
		try {
			wp_safe_remote_get( 'https://example.test/c' );
		} catch ( NetworkBlockedException $e ) {
			$this->assertCount( 1, NetworkGuard::blocked_calls() );
		}
		NetworkGuard::reset();
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}
}
