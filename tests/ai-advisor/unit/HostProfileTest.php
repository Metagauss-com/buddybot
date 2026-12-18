<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Jobs\HostProfile;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Host profile and budgets (JOB-110, JOB-120, JOB-124).
 *
 * @covers-req JOB-110
 * @covers-req JOB-120
 * @covers-req JOB-124
 * @covers-req TST-160
 */
class HostProfileTest extends TestCase {

	/** @var array */
	private $ini = array( 'max_execution_time' => '0', 'memory_limit' => '256M', 'disable_functions' => '' );

	protected function set_up() {
		parent::set_up();
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
	}

	protected function tear_down() {
		$GLOBALS['dpwap_test_options']        = array();
		$GLOBALS['dpwap_test_filter_returns'] = array();
		parent::tear_down();
	}

	private function hp() {
		return new HostProfile(
			null,
			function () {
				return 1800000000;
			},
			function ( $k ) {
				return $this->ini[ $k ] ?? '';
			}
		);
	}

	public function test_defaults() {
		$p = $this->hp()->get();
		$this->assertSame( 20, $p['web_budget_s'] );
		$this->assertSame( 100, $p['cron_budget_s'] );
		$this->assertSame( 20.0, $this->hp()->time_budget() );
		$this->assertSame( 20, $this->hp()->call_budget_s( 'admin_step' ) );
		$this->assertSame( 100, $this->hp()->call_budget_s( 'cron' ) );
	}

	public function test_max_execution_time_limits() {
		$this->ini['max_execution_time'] = '30';
		$this->assertSame( 18.0, $this->hp()->time_budget(), '0.6 x 30' );
		$this->assertSame( 24, $this->hp()->cron_budget_s(), '0.8 x 30' );
		$this->ini['max_execution_time'] = '5';
		$this->assertSame( 5.0, $this->hp()->time_budget(), 'floor 5' );
	}

	public function test_gentle_profile_and_filter() {
		$GLOBALS['dpwap_test_options']['dpwap_ai_host_profile'] = array( 'profile' => 'gentle' );
		$this->assertSame( 10.0, $this->hp()->time_budget() );
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_time_budget'] = 7;
		$this->assertSame( 7.0, $this->hp()->time_budget() );
		$GLOBALS['dpwap_test_filter_returns']['dpwap_ai_host_profile'] = function ( $p ) {
			$p['web_budget_s'] = 12;
			return $p;
		};
		$this->assertSame( 12, $this->hp()->web_budget_s() );
	}

	public function test_ceiling_learning() {
		$hp = $this->hp();
		$hp->record_ceiling( 25.0 );
		$this->assertEquals( 20.0, $GLOBALS['dpwap_test_options']['dpwap_ai_host_profile']['observed_ceiling_s'] );
		$this->assertSame( 20, $hp->cron_budget_s() );
		$hp->record_ceiling( 50.0 );
		$this->assertEquals( 20.0, $GLOBALS['dpwap_test_options']['dpwap_ai_host_profile']['observed_ceiling_s'], 'never raised' );
		$hp->record_ceiling( 10.0 );
		$this->assertSame( 8, $hp->web_budget_s() );
	}

	public function test_measure_makes_no_external_call_and_stores() {
		$this->ini['max_execution_time'] = '60';
		$p = $this->hp()->measure();
		$this->assertSame( 48, $p['cron_budget_s'] );
		$this->assertSame( '2027-01-15 08:00:00', $p['measured_gmt'] );
		$this->assertArrayHasKey( 'dpwap_ai_host_profile', $GLOBALS['dpwap_test_options'] );
	}
}
