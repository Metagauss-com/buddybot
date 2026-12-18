<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Jobs\Exec_Mode;
use BuddyBot\Advisor\Jobs\HostProfile;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Execution modes (JOB-121..126; D-047, D-089).
 *
 * @covers-req JOB-121
 * @covers-req JOB-122
 * @covers-req JOB-123
 * @covers-req JOB-126
 * @covers-req TST-160
 */
class ExecModeTest extends TestCase {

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

	private function em() {
		return new Exec_Mode(
			new HostProfile(
				null,
				null,
				function ( $k ) {
					return 'max_execution_time' === $k ? '0' : '';
				}
			)
		);
	}

	private function job( $seconds, $stage = 'digest', $mode = 'sync' ) {
		return array( 'expected_seconds' => $seconds, 'stage' => $stage, 'exec_mode' => $mode );
	}

	public function test_sync_when_1_3_x_fits() {
		$em = $this->em();
		$this->assertSame( 'sync', $em->choose( $this->job( 15 ), 'admin_step', true, false ), '19.5 <= 20' );
		$this->assertSame( 'batch', $em->choose( $this->job( 16 ), 'admin_step', true, false ), '20.8 > 20' );
		$this->assertSame( 'sync', $em->choose( $this->job( 76 ), 'cron', true, true ), '98.8 <= 100' );
	}

	public function test_batch_only_for_digest_on_batch_provider() {
		$em = $this->em();
		$this->assertSame( 'split', $em->choose( $this->job( 90, 'execute' ), 'cron', true, true ) );
		$this->assertSame( 'split', $em->choose( $this->job( 90, 'digest' ), 'cron', false, true ), 'compat / wp_client never batch' );
		$this->assertSame( 'batch', $em->choose( $this->job( 90, 'digest' ), 'cron', true, true ) );
	}

	public function test_web_context_defers_to_cron() {
		$this->assertSame( 'defer', $this->em()->choose( $this->job( 40, 'execute' ), 'admin_step', false, false ) );
		$this->assertSame( 'split', $this->em()->choose( $this->job( 90, 'execute' ), 'admin_step', false, false ), 'too long for cron too' );
	}

	public function test_lowered_job_never_sync_again() {
		$this->assertSame( 'split', $this->em()->choose( $this->job( 1, 'execute', 'split' ), 'cron', false, true ) );
		$this->assertSame( 'batch', $this->em()->choose( $this->job( 1, 'digest', 'split' ), 'cron', true, true ) );
	}

	public function test_lease_and_expected_defaults() {
		$this->assertSame( 75, Exec_Mode::lease( $this->job( 15 ) ) );
		$this->assertSame( 23, $this->em()->expected_seconds( 'anthropic', 'm', 800 ), '3 + 800/40' );
	}
}
