<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\Cache;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class CacheTest extends TestCase {

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_cache'] = array();
	}

	/**
	 * @covers-req DAT-042
	 */
	public function test_set_get_and_bump_invalidates() {
		Cache::set( 'runs', 'k', array( 1 ), 60 );
		$v = Cache::get( 'runs', 'k', $found );
		$this->assertTrue( $found );
		$this->assertSame( array( 1 ), $v );
		$key = Cache::key( 'runs', 'k' );
		usleep( 2 );
		Cache::bump( 'runs' );
		$this->assertNotSame( $key, Cache::key( 'runs', 'k' ) );
		Cache::get( 'runs', 'k', $found );
		$this->assertFalse( $found );
		$this->assertArrayHasKey( Cache::GROUP, $GLOBALS['dpwap_test_cache'] );
	}

	public function test_tables_are_independent() {
		Cache::set( 'jobs', 'k', 'a', 60 );
		Cache::bump( 'runs' );
		$this->assertSame( 'a', Cache::get( 'jobs', 'k', $found ) );
		$this->assertTrue( $found );
	}
}
