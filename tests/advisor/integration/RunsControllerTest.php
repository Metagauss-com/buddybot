<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Jobs\Run_Factory;
use BuddyBot\Advisor\Jobs\Throttle_Gate;
use BuddyBot\Advisor\Rest\RunsController;
use BuddyBot\Advisor\Rest\Schema;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Tests\Doubles\FakeEntitlement;

/**
 * Run routes (WP-17b): list/active/show shapes, create, dry run, refusals, admin control.
 *
 * @covers-req JOB-051
 * @covers-req JOB-105
 * @covers-req JOB-153
 * @covers-req JOB-300
 */
class RunsControllerTest extends RestTestCase {

	/** @var RunRepository */
	private $runs;

	private $ent;

	private $ready = array(
		'consent' => true,
		'ai'      => true,
		'data'    => true,
	);

	public function set_up() {
		parent::set_up();
		update_option( \BuddyBot\Advisor\Storage\Options::PROVIDER_SETTINGS, array( 'active' => 'openai' ) );
		$this->runs = new RunRepository();
		$ready      = function () {
			return $this->ready;
		};
		$this->ent  = new FakeEntitlement();
		$factory    = new Run_Factory( $this->runs, new Throttle_Gate( $this->ent, $this->runs, $this->log ), new CronQueue(), $this->log, $ready );
		RunsController::set_services( $factory, null, $ready );
		delete_option( 'bbai_budget' );
	}

	public function tear_down() {
		delete_option( \BuddyBot\Advisor\Storage\Options::PROVIDER_SETTINGS );
		RunsController::set_services( null );
		( new CronQueue() )->cancel_ticks();
		delete_option( 'bbai_budget' );
		parent::tear_down();
	}

	private function run_row( $status = 'running', array $set = array() ) {
		$run = $this->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis' ) );
		if ( 'queued' !== $status ) {
			$this->runs->transition( $run['id'], 'queued', $status, $set + ( 'paused' === $status ? array( 'pause_reason' => 'admin' ) : array() ) );
		}
		return $this->runs->find( $run['id'] );
	}

	/**
	 * Estimate id from a dry run (JOB-051), issued to the current user.
	 */
	private function est( $quality = null ) {
		$body = array( 'mode' => 'dry_run' );
		if ( null !== $quality ) {
			$body['quality'] = $quality;
		}
		return $this->req( 'POST', '/runs', $body )->get_data()['estimate_id'];
	}

	private function assert_shape( $name, array $data ) {
		$props = Schema::get( $name )['properties'];
		foreach ( array_keys( $data ) as $k ) {
			$this->assertArrayHasKey( $k, $props, "$name.$k" );
		}
	}

	public function test_list_active_and_show_shapes() {
		$a = $this->run_row( 'completed' );
		$b = $this->run_row( 'running' );
		$this->runs->merge_stats( $b['id'], array( 'counts' => array( 'failed' => 1 ), 'plan' => array( 'secret' => 'x' ) ) );
		$res = $this->req( 'GET', '/runs', null, false, array( 'status' => array( 'running' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '1', $res->get_headers()['X-WP-Total'] );
		$row = $res->get_data()[0];
		$this->assertSame( $b['id'], $row['id'] );
		$this->assertSame( array( 'failed' => 1 ), $row['counts'] );
		$this->assertArrayNotHasKey( 'stats_json', $row );
		$this->assertArrayNotHasKey( 'tokens_in', $row );
		$this->assert_shape( 'Run', $row );
		$this->assertSame( '2', $this->req( 'GET', '/runs' )->get_headers()['X-WP-Total'] );

		$active = $this->req( 'GET', '/runs/active' )->get_data();
		$this->assert_shape( 'RunStatus', $active );
		$this->assertSame( $b['id'], $active['id'] );
		foreach ( array( 'cron_stale', 'lock_held', 'next_scheduled_gmt', 'message_key' ) as $k ) {
			$this->assertArrayHasKey( $k, $active );
		}
		$this->assertFalse( $active['lock_held'] );

		$show = $this->req( 'GET', '/runs/' . $a['id'] );
		$this->assertSame( 200, $show->get_status() );
		$this->assertArrayHasKey( 'stage_counts', $show->get_data() );
		$this->assert_shape( 'Run', $show->get_data() );
		$this->assertSame( 404, $this->req( 'GET', '/runs/999999' )->get_status() );
		$this->assertSame( 'bbai_not_found', $this->code( $this->req( 'GET', '/runs/999999' ) ) );
	}

	public function test_idle_status_when_no_run() {
		$data = $this->req( 'GET', '/runs/active' )->get_data();
		$this->assertSame( 0, $data['id'] );
		$this->assertSame( 'run.idle', $data['message_key'] );
	}

	public function test_create_analysis_returns_201_and_dry_run_creates_no_row() {
		$dry = $this->req( 'POST', '/runs', array( 'mode' => 'dry_run' ) );
		$this->assertSame( 200, $dry->get_status() );
		$this->assertSame( 0, $dry->get_data()['ai_calls'] );
		$this->assertSame( array( 'economy', 'balanced', 'premium' ), array_keys( $dry->get_data()['levels'] ) );
		$this->assertSame( 0, $this->runs->count_rows() );

		$res = $this->req( 'POST', '/runs', array( 'mode' => 'analysis', 'estimate_id' => $this->est(), 'scope' => array( 'max_new_posts' => 2 ) ) );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( 'queued', $res->get_data()['status'] );
		$this->assertSame( 'manual', $res->get_data()['trigger_type'] );
		$this->assertSame( 1, $this->runs->count_rows() );
		$this->assertSame( 2, $this->runs->find( $res->get_data()['id'] )['settings_json']['max_new_posts_per_run'] );
	}

	public function test_create_validation() {
		$this->assertSame( 400, $this->req( 'POST', '/runs', array( 'mode' => 'refresh' ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', '/runs', array( 'mode' => 'analysis', 'extra' => 1 ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', '/runs', array( 'mode' => 'analysis', 'scope' => array( 'bogus' => 1 ) ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', '/runs', array( 'mode' => 'analysis', 'scope' => array( 'max_suggestions' => 99 ) ) )->get_status() );
		$this->assertSame( 0, $this->runs->count_rows() );
	}

	public function test_refusal_codes() {
		$cases = array(
			array( array( 'data' => false ), 412, 'bbai_no_data_source' ),
			array( array( 'consent' => false ), 412, 'bbai_consent_required' ),
			array( array( 'ai' => false ), 412, 'bbai_no_provider' ),
		);
		foreach ( $cases as list( $over, $status, $code ) ) {
			$this->ready = array_merge(
				array(
					'consent' => true,
					'ai'      => true,
					'data'    => true,
				),
				$over
			);
			$res = $this->req( 'POST', '/runs', array( 'mode' => 'analysis', 'estimate_id' => $this->est() ) );
			$this->assertSame( $status, $res->get_status(), $code );
			$this->assertSame( $code, $this->code( $res ) );
		}
		$this->ready = array(
			'consent' => true,
			'ai'      => true,
			'data'    => true,
		);
		update_option( 'bbai_budget', array( 'day_cap_micros' => 0 ) );
		$res = $this->req( 'POST', '/runs', array( 'mode' => 'analysis' ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'bbai_budget_exceeded', $this->code( $res ) );
		$this->assertSame( 'day', $res->get_data()['data']['scope'] );
		delete_option( 'bbai_budget' );

		$active = $this->run_row( 'running' );
		$res    = $this->req( 'POST', '/runs', array( 'mode' => 'analysis', 'estimate_id' => $this->est() ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'bbai_run_active', $this->code( $res ) );
		$this->assertSame( $active['id'], $res->get_data()['data']['run_id'] );

		// D-007: a plan interval limit answers throttled 429, never entitlement_required.
		$this->runs->transition( $active['id'], 'running', 'completed', array( 'started_gmt' => gmdate( 'Y-m-d H:i:s', Clock::now() - 3600 ), 'finished_gmt' => Clock::now_gmt() ) );
		$this->ent->grant['runs'] = 0;
		$res = $this->req( 'POST', '/runs', array( 'mode' => 'analysis', 'estimate_id' => $this->est() ) );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 'bbai_throttled', $this->code( $res ) );
		$this->assertArrayHasKey( 'resets_gmt', $res->get_data()['data'] );
		$this->assertSame( 1, $this->runs->count_rows() );
	}

	public function test_control_transitions_legal_and_illegal() {
		$run = $this->run_row( 'running' );
		$seen = array();
		$cb   = function ( $id, $to, $from ) use ( &$seen ) {
			$seen[] = "$from>$to";
		};
		add_action( 'bbai_run_status_changed', $cb, 10, 3 );

		$res = $this->req( 'POST', '/runs/' . $run['id'] . '/pause' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'paused', $res->get_data()['status'] );
		$this->assertSame( 'admin', $res->get_data()['pause_reason'] );
		$this->assertSame( 'bbai_invalid_transition', $this->code( $this->req( 'POST', '/runs/' . $run['id'] . '/pause' ) ) );

		$res = $this->req( 'POST', '/runs/' . $run['id'] . '/resume' );
		$this->assertSame( 'running', $res->get_data()['status'] );
		$this->assertTrue( ( new CronQueue() )->has_pending_tick( $run['id'] ) );
		$this->assertSame( 409, $this->req( 'POST', '/runs/' . $run['id'] . '/resume' )->get_status() );

		$res = $this->req( 'POST', '/runs/' . $run['id'] . '/finish' );
		$this->assertSame( 'completed_with_errors', $res->get_data()['status'] );
		$this->assertFalse( ( new CronQueue() )->has_pending_tick( $run['id'] ) );
		foreach ( array( 'pause', 'resume', 'cancel', 'retry-failed', 'finish' ) as $a ) {
			$r = $this->req( 'POST', '/runs/' . $run['id'] . '/' . $a );
			$this->assertSame( 409, $r->get_status(), $a );
			$this->assertSame( 'bbai_invalid_transition', $this->code( $r ), $a );
		}
		$this->assertSame( 404, $this->req( 'POST', '/runs/999999/pause' )->get_status() );
		$this->assertSame( array( 'running>paused', 'paused>running', 'running>completed_with_errors' ), $seen );
		remove_action( 'bbai_run_status_changed', $cb, 10 );
	}

	public function test_cancel_keeps_ready_rows_and_never_deletes() {
		list( , $sid ) = $this->simple();
		$run           = $this->run_row( 'running' );
		$this->repo->set_fields( $sid, array( 'run_id' => $run['id'] ) );
		$this->assertSame( 400, $this->req( 'POST', '/runs/' . $run['id'] . '/cancel', array( 'keep_ready' => 'yes' ) )->get_status() );
		$res = $this->req( 'POST', '/runs/' . $run['id'] . '/cancel', array( 'keep_ready' => true ) );
		$this->assertSame( 'cancelled', $res->get_data()['status'] );
		$this->assertSame( 'proposed', $this->repo->find( $sid )['status'] );

		$run2 = $this->run_row( 'paused' );
		$this->repo->set_fields( $sid, array( 'run_id' => $run2['id'] ) );
		$res = $this->req( 'POST', '/runs/' . $run2['id'] . '/cancel', array( 'keep_ready' => false ) );
		$this->assertSame( 'cancelled', $res->get_data()['status'] );
		$this->assertNotNull( $this->repo->find( $sid ) );
		$this->assertSame( 'expired', $this->repo->find( $sid )['status'] );
	}

	public function test_retry_failed_requeues_failed_jobs_only() {
		global $wpdb;
		$run  = $this->run_row( 'running' );
		$jobs = new JobRepository();
		$jobs->enqueue_many(
			$run['id'],
			'digest',
			array(
				array( 'item_key' => 'a' ),
				array( 'item_key' => 'b' ),
				array( 'item_key' => 'c' ),
			)
		);
		$table = $wpdb->prefix . 'bbai_jobs';
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed', attempts = 3 WHERE run_id = %d AND item_key = 'a'", $run['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'succeeded' WHERE run_id = %d AND item_key = 'b'", $run['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$res = $this->req( 'POST', '/runs/' . $run['id'] . '/retry-failed' );
		$this->assertSame( 200, $res->get_status() );
		$counts = $jobs->counts_by_status( $run['id'] );
		$this->assertSame( 2, (int) $counts['pending'] );
		$this->assertSame( 1, (int) $counts['succeeded'] );
		$this->assertArrayNotHasKey( 'failed', array_filter( $counts ) );
		$this->assertSame( 409, $this->req( 'POST', '/runs/' . $run['id'] . '/retry-failed' )->get_status() );
	}

	public function test_resume_refused_when_budget_reached() {
		$run = $this->run_row( 'paused' );
		update_option( 'bbai_budget', array( 'month_cap_micros' => 0 ) );
		$res = $this->req( 'POST', '/runs/' . $run['id'] . '/resume' );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'bbai_budget_exceeded', $this->code( $res ) );
		$this->assertSame( 'paused', $this->runs->find( $run['id'] )['status'] );
	}

	/**
	 * H-01 / JOB-051: dry run with a fixed scope; returns the ticket and the balanced maximum.
	 */
	private function dry( array $scope = array( 'post_ids' => array( 1, 2, 3, 4, 5, 6, 7, 8 ) ) ) {
		$d = $this->req( 'POST', '/runs', array( 'mode' => 'dry_run', 'scope' => $scope ) )->get_data();
		return array( $d['estimate_id'], (int) $d['levels']['balanced']['max_micros'] );
	}

	private function analysis( $id, array $extra = array() ) {
		return $this->req( 'POST', '/runs', array( 'mode' => 'analysis', 'scope' => array( 'post_ids' => array( 1, 2, 3, 4, 5, 6, 7, 8 ) ) ) + ( null === $id ? array() : array( 'estimate_id' => $id ) ) + $extra );
	}

	public function test_h01_run_needs_an_estimate_id() {
		$this->assertSame( 0, $this->runs->count_rows() );
		foreach ( array( null, '', 'est_unknown', 'est_' . str_repeat( 'a', 24 ), "est_'; DROP" ) as $id ) {
			$res = $this->analysis( $id );
			$this->assertSame( 412, $res->get_status() );
			$this->assertSame( 'bbai_estimate_required', $this->code( $res ) );
			$this->assertSame( 'estimate_id', $res->get_data()['data']['field'] );
		}
		$this->assertSame( 400, $this->analysis( 5 )->get_status() );
		$this->assertSame( 0, $this->runs->count_rows() );
	}

	public function test_h01_estimate_expires_after_sixty_minutes_and_is_single_use() {
		list( $id ) = $this->dry();
		Clock::freeze( Clock::now() + 3599 );
		$ok = $this->analysis( $id );
		$this->assertSame( 201, $ok->get_status() );
		$this->assertSame( 412, $this->analysis( $id )->get_status(), 'one run per estimate' );
		$this->assertSame( 1, $this->runs->count_rows() );
		$this->runs->transition( $ok->get_data()['id'], 'queued', 'cancelled' );

		list( $old ) = $this->dry();
		Clock::freeze( Clock::now() + 3601 );
		$res = $this->analysis( $old );
		Clock::freeze( null );
		$this->assertSame( 'bbai_estimate_required', $this->code( $res ) );
		$this->assertSame( 1, $this->runs->count_rows() );
	}

	public function test_h01_estimate_of_another_user_is_refused() {
		list( $id ) = $this->dry();
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $other );
		}
		wp_set_current_user( $other );
		$res = $this->analysis( $id );
		$this->assertSame( 'bbai_estimate_required', $this->code( $res ) );
		wp_set_current_user( $this->admin );
		$this->assertSame( 201, $this->analysis( $id )->get_status(), 'still valid for its owner' );
	}

	public function test_h01_roles_cannot_create_runs() {
		list( $id ) = $this->dry();
		foreach ( array( 'editor', 'subscriber' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( 403, $this->analysis( $id )->get_status(), $role );
		}
		wp_set_current_user( 0 );
		$this->assertContains( $this->analysis( $id )->get_status(), array( 401, 403 ) );
		$this->assertSame( 0, $this->runs->count_rows() );
	}

	public function test_h01_run_cap_boundary() {
		list( $id, $max ) = $this->dry();
		$this->assertGreaterThan( 1, $max, 'fixture estimate is priced' );
		$res = $this->analysis( $id, array( 'budget_cap_micros' => $max - 1 ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'bbai_budget_exceeded', $this->code( $res ) );
		$this->assertSame( 'run', $res->get_data()['data']['scope'] );
		$this->assertStringContainsString( 'didn\'t start', $res->get_data()['message'] );
		$this->assertSame( 'This run could go over your spending limit, so BuddyBot didn\'t start it. Raise the limit or run a smaller set of posts.', $res->get_data()['message'], 'WP-21b wording: cost is said only where the bill is attributed' );
		$this->assertSame( 0, $this->runs->count_rows(), 'no row on refusal' );
		$this->assertSame( 201, $this->analysis( $id, array( 'budget_cap_micros' => $max ) )->get_status(), 'exactly at the limit is allowed' );
	}

	public function test_h01_day_and_month_remaining_boundary() {
		list( $id, $max ) = $this->dry();
		foreach ( array( 'day', 'month' ) as $c ) {
			update_option( 'bbai_budget', array( $c . '_cap_micros' => $max - 1 ) );
			$res = $this->analysis( $id );
			$this->assertSame( 409, $res->get_status(), $c );
			$this->assertSame( $c, $res->get_data()['data']['scope'] );
			$this->assertSame( 0, $this->runs->count_rows() );
		}
		update_option( 'bbai_budget', array( 'day_cap_micros' => $max, 'month_cap_micros' => $max, 'run_cap_micros' => $max ) );
		$this->assertSame( 201, $this->analysis( $id )->get_status() );
	}

	public function test_h01_dry_run_makes_no_row_and_issues_distinct_ids() {
		list( $a ) = $this->dry();
		list( $b ) = $this->dry();
		$this->assertNotSame( $a, $b );
		$this->assertSame( 0, $this->runs->count_rows() );
		$this->assertSame( 0, $this->req( 'POST', '/estimate', array() )->get_data()['ai_calls'] );
		$this->assertMatchesRegularExpression( '/^est_[a-f0-9]{24}$/', $this->req( 'POST', '/estimate', array() )->get_data()['estimate_id'] );
	}

	public function test_h02_finish_route_completes_once_and_cancelled_run_is_unchanged() {
		$fired = 0;
		add_action(
			'bbai_run_completed',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$run = $this->run_row( 'running' );
		$res = $this->req( 'POST', '/runs/' . $run['id'] . '/finish' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'completed_with_errors', $res->get_data()['status'] );
		$this->assertSame( 1, $fired );
		$this->assertSame( 409, $this->req( 'POST', '/runs/' . $run['id'] . '/finish' )->get_status() );
		$this->assertSame( 1, $fired, 'a second finish does nothing' );

		$other = $this->run_row( 'running' );
		$this->assertSame( 200, $this->req( 'POST', '/runs/' . $other['id'] . '/cancel' )->get_status() );
		$this->assertSame( 409, $this->req( 'POST', '/runs/' . $other['id'] . '/finish' )->get_status() );
		$this->assertSame( 'cancelled', $this->runs->find( $other['id'] )['status'] );
		$this->assertSame( 1, $fired );
	}

	public function test_write_routes_need_manage_and_nonce() {
		$run = $this->run_row( 'running' );
		$this->assertSame( 'bbai_cookie_required', $this->code( $this->req( 'POST', '/runs/' . $run['id'] . '/pause', null, false ) ) );
		$this->assertSame( 'bbai_cookie_required', $this->code( $this->req( 'POST', '/runs', array( 'mode' => 'analysis' ), false ) ) );
		$this->assertSame( 'running', $this->runs->find( $run['id'] )['status'] );
	}
}
