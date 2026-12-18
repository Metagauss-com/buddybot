<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Jobs\Backoff;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Retry delays (JOB-140..142).
 *
 * @covers-req JOB-140
 * @covers-req JOB-141
 * @covers-req JOB-142
 */
class BackoffTest extends TestCase {

	/** @var float */
	private $j = 0.0;

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_filter_returns'] = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_filter_returns'] = array();
		parent::tear_down();
	}

	private function b() {
		return new Backoff(
			function () {
				return $this->j;
			},
			function () {
				return 1800000000;
			}
		);
	}

	public function test_exponential_with_cap() {
		$b = $this->b();
		$this->assertSame( array( 30, 60, 120, 240 ), array( $b->delay( 1, null, array() ), $b->delay( 2, null, array() ), $b->delay( 3, null, array() ), $b->delay( 4, null, array() ) ) );
		$this->assertSame( 3600, $b->delay( 12, null, array() ) );
	}

	public function test_jitter_bounds() {
		$b       = $this->b();
		$this->j = 0.2;
		$this->assertSame( 72, $b->delay( 2, null, array() ) );
		$this->j = -0.2;
		$this->assertSame( 48, $b->delay( 2, null, array() ) );
		$this->j = 5.0;
		$this->assertSame( 72, $b->delay( 2, null, array() ), 'clamped to 20 %' );
	}

	public function test_retry_after_seconds_and_http_date() {
		$b = $this->b();
		$this->assertSame( 17, $b->delay( 1, '17', array() ) );
		$this->assertSame( 120, $b->delay( 1, gmdate( 'D, d M Y H:i:s', 1800000000 + 120 ) . ' GMT', array() ) );
		$this->assertSame( 30, $b->delay( 1, 'garbage', array() ), 'unparseable falls back' );
	}

	public function test_long_retry_after_pauses_run() {
		$b = $this->b();
		$d = $b->delay( 1, '30000', array() );
		$this->assertTrue( $b->pauses_run( $d ) );
		$this->assertFalse( $b->pauses_run( 21600 ) );
	}

	public function test_filter_applied() {
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_backoff_delay'] = function ( $d, $job, $resp ) {
			return $d + $job['extra'] + $resp['add'];
		};
		$this->assertSame( 33, $this->b()->delay( 1, null, array( 'extra' => 1 ), array( 'add' => 2 ) ) );
	}

	public function test_max_attempts_per_stage() {
		$b = $this->b();
		$this->assertSame( array( 3, 3, 4, 4 ), array( $b->max_attempts( 'digest' ), $b->max_attempts( 'plan' ), $b->max_attempts( 'execute' ), $b->max_attempts( 'collect' ) ) );
	}
}
