<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PlanTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Jobs\Run_Factory;
use BuddyBot\Advisor\Pipeline\Candidate_Builder;
use BuddyBot\Advisor\Rest\Settings_Schema;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Settings;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;

/**
 * Owner decision F-01: no plan limits how much or how often BuddyBot works. A free-plan run is never refused
 * for count or frequency, and the per-run safety caps and history retention are plain settings on every plan.
 *
 * @covers-req LIC-080
 */
class NoPlanCapsTest extends PlanTestCase {

	/**
	 * Forces a plan through the documented filter so the container's entitlements resolve it.
	 */
	private function as_plan( string $plan ): void {
		remove_all_filters( 'bbai_effective_plan' );
		add_filter(
			'bbai_effective_plan',
			static function () use ( $plan ) {
				return $plan;
			}
		);
		Bootstrap::container()->get( 'entitlements' )->reset_cache();
	}

	public function tear_down() {
		remove_all_filters( 'bbai_effective_plan' );
		remove_all_filters( 'bbai_max_new_posts_per_run' );
		parent::tear_down();
	}

	public function test_a_free_run_is_never_refused_for_count_or_frequency() {
		$this->as_plan( 'free' );
		$this->assertSame( 'free', Bootstrap::container()->get( 'entitlements' )->plan_key() );
		$runs    = new RunRepository();
		$factory = new Run_Factory(
			$runs,
			new CronQueue(),
			new NullLogger(),
			static function () {
				return array(
					'consent' => true,
					'ai'      => true,
					'data'    => true,
				);
			}
		);
		for ( $i = 1; $i <= 12; $i++ ) { // Far above any old free monthly count, one right after the other.
			$run = $factory->create( 'manual', 'analysis', array( 'n' => $i ) );
			$this->assertIsArray( $run, 'run ' . $i . ' was refused: ' . ( is_wp_error( $run ) ? $run->get_error_code() : '' ) );
			$runs->transition( (int) $run['id'], 'queued', 'completed', array( 'started_gmt' => gmdate( 'Y-m-d H:i:s' ), 'finished_gmt' => gmdate( 'Y-m-d H:i:s' ) ) );
		}
		$this->assertSame( 12, $runs->count_rows() );
		( new CronQueue() )->cancel_ticks();
	}

	public function test_per_run_caps_follow_settings_and_not_the_plan() {
		$this->seed_posts( 1 );
		$st = $this->part2( array() );
		foreach ( array( 'free', 'plus', 'pro', 'agency' ) as $plan ) {
			$this->as_plan( $plan );
			delete_option( Options::SETTINGS );
			$this->assertSame( array( 'new' => 5, 'edits' => 25 ), $st->plan->caps(), $plan . ' defaults' );
			update_option( Options::SETTINGS, array( Options::SET_MAX_NEW_POSTS => 2, Options::SET_MAX_CANDIDATES => 7 ) );
			$this->assertSame( array( 'new' => 2, 'edits' => 7 ), $st->plan->caps(), $plan . ' set' );
			update_option( Options::SETTINGS, array( Options::SET_MAX_NEW_POSTS => 99, Options::SET_MAX_CANDIDATES => 999 ) );
			$this->assertSame( array( 'new' => 10, 'edits' => 30 ), $st->plan->caps(), $plan . ' upper clamp' );
			update_option( Options::SETTINGS, array( Options::SET_MAX_NEW_POSTS => -3, Options::SET_MAX_CANDIDATES => 0 ) );
			$this->assertSame( array( 'new' => 0, 'edits' => 1 ), $st->plan->caps(), $plan . ' lower clamp' );
		}
	}

	public function test_history_retention_is_a_setting_with_default_90_clamped_7_to_730() {
		foreach ( array( 'free', 'plus', 'pro', 'agency' ) as $plan ) {
			$this->as_plan( $plan );
			delete_option( Options::SETTINGS );
			$this->assertSame( 90, Settings::history_retention_days(), $plan );
			update_option( Options::SETTINGS, array( Options::SET_HISTORY_RETENTION => 3 ) );
			$this->assertSame( 7, Settings::history_retention_days(), $plan );
			update_option( Options::SETTINGS, array( Options::SET_HISTORY_RETENTION => 5000 ) );
			$this->assertSame( 730, Settings::history_retention_days(), $plan );
			update_option( Options::SETTINGS, array( Options::SET_HISTORY_RETENTION => 45 ) );
			$this->assertSame( 45, Settings::history_retention_days(), $plan );
		}
		$def = Settings_Schema::keys()[ Options::SET_HISTORY_RETENTION ];
		$this->assertSame( array( 90, 7, 730, false ), array( $def['default'], $def['minimum'], $def['maximum'], ! empty( $def['readonly'] ) ) );
		$def = Settings_Schema::keys()[ Options::SET_MAX_CANDIDATES ];
		$this->assertSame( array( 25, 1, 30 ), array( $def['default'], $def['minimum'], $def['maximum'] ) );
	}

	public function test_candidate_caps_do_not_read_the_plan() {
		$this->as_plan( 'free' );
		delete_option( Options::SETTINGS );
		$free = ( Bootstrap::container()->get( 'pipeline.candidates' ) )->caps();
		$this->as_plan( 'agency' );
		$this->assertSame( $free, ( Bootstrap::container()->get( 'pipeline.candidates' ) )->caps() );
		$this->assertSame( Candidate_Builder::DEFAULT_MAX, $free['n'] );
	}
}
