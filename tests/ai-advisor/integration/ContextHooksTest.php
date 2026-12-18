<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Jobs\Cron;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Jobs\Piggyback;
use BuddyBot\Advisor\Rest\RunnerController;
use BuddyBot\Advisor\Triggers\PostHooks;

/**
 * Context wiring of WP-12 (JOB-200..207, TST-041): every context gets the cron handlers, post hooks
 * and the step route bridge; a front boot constructs none of the runner services; admin adds upkeep.
 *
 * @covers-req JOB-201
 * @covers-req JOB-207
 * @covers-req TST-041
 */
class ContextHooksTest extends \WP_UnitTestCase {

	public function tear_down() {
		remove_action( 'admin_init', array( Cron::class, 'admin_upkeep' ), 20 );
		remove_action( 'admin_init', array( Piggyback::class, 'maybe_register' ), 30 );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		parent::tear_down();
	}

	public function test_front_registers_hooks_and_builds_nothing() {
		$ids   = array( 'lock', 'jobs.handlers', 'jobs.queue', 'jobs.backoff', 'jobs.host', 'jobs.exec', 'jobs.batch', 'jobs.throttle', 'jobs.advancer', 'runner', 'runs.factory', 'cron', 'cron.health', 'daily', 'triggers' );
		$built = array();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		$c = Bootstrap::container();
		foreach ( $ids as $id ) {
			$this->assertTrue( $c->has( $id ), $id );
			$c->set(
				$id,
				function () use ( $id, &$built ) {
					$built[] = $id;
					return null;
				}
			);
		}
		do_action( 'wp_loaded' );
		$this->assertSame( array(), $built );
		$this->assertNotFalse( has_action( CronQueue::TICK, array( Cron::class, 'on_tick' ) ) );
		$this->assertNotFalse( has_action( CronQueue::DAILY, array( Cron::class, 'on_daily' ) ) );
		$this->assertNotFalse( has_action( CronQueue::DIRTY, array( Cron::class, 'on_dirty' ) ) );
		$this->assertNotFalse( has_action( 'transition_post_status', array( PostHooks::class, 'on_transition' ) ) );
		$this->assertNotFalse( has_action( 'rest_api_init', array( RunnerController::class, 'register_routes' ) ) );
		$this->assertFalse( has_action( 'admin_init', array( Cron::class, 'admin_upkeep' ) ) );
		$this->assertFalse( has_action( 'admin_init', array( Piggyback::class, 'maybe_register' ) ) );
	}

	public function test_admin_adds_upkeep_and_piggyback() {
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'admin' );
		$this->assertNotFalse( has_action( 'admin_init', array( Cron::class, 'admin_upkeep' ) ) );
		$this->assertNotFalse( has_action( 'admin_init', array( Piggyback::class, 'maybe_register' ) ) );
	}

	public function test_runner_builds_from_container() {
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'cli' );
		$c = Bootstrap::container();
		$this->assertInstanceOf( \BuddyBot\Advisor\Jobs\Runner::class, $c->get( 'runner' ) );
		$this->assertInstanceOf( \BuddyBot\Advisor\Jobs\Daily_Dispatcher::class, $c->get( 'daily' ) );
		$this->assertInstanceOf( \BuddyBot\Advisor\Contracts\JobQueue::class, $c->get( 'jobs.queue' ) );
		$this->assertNotNull( $c->get( 'jobs.handlers' )->get( 'collect' ) );
	}
}
