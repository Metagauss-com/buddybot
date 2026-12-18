<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\Clock;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class ClockTest extends TestCase {

	protected function tear_down() {
		Clock::freeze( null );
		parent::tear_down();
	}

	public function test_freeze_and_unfreeze() {
		Clock::freeze( 1765584000 ); // 2025-12-13 00:00:00 UTC.
		$this->assertSame( 1765584000, Clock::now() );
		$this->assertSame( '2025-12-13 00:00:00', Clock::now_gmt() );
		$this->assertSame( '2025-12-13 01:00:00', Clock::now_gmt( 3600 ) );
		$this->assertSame( '2025-12-12 23:59:59', Clock::now_gmt( -1 ) );
		$this->assertSame( '2025-12-13', Clock::today_gmt() );
		Clock::freeze( null );
		$this->assertEqualsWithDelta( time(), Clock::now(), 2 );
	}

	public function test_now_gmt_format() {
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', Clock::now_gmt() );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', Clock::today_gmt() );
	}
}
