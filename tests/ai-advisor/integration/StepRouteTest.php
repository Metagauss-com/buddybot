<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RunnerTestCase.php';

use BuddyBot\Advisor\Jobs\Runner;
use BuddyBot\Advisor\Rest\RunnerController;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * Admin step route (TST-045, JOB-133, JOB-170..172).
 *
 * @covers-req TST-045
 * @covers-req JOB-170
 * @covers-req JOB-171
 * @covers-req JOB-133
 */
class StepRouteTest extends RunnerTestCase {

	private $admin;
	private $kit;

	public function set_up() {
		parent::set_up();
		NetworkGuard::reset();
		$this->kit = $this->kit( array( 'digest' => $this->items( 'p', 30 ) ) );
		RunnerController::set_runner( $this->kit->runner );
		$GLOBALS['wp_rest_server'] = null;
		add_action( 'rest_api_init', array( RunnerController::class, 'register_routes' ) );
		do_action( 'rest_api_init', rest_get_server() );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		unset( $GLOBALS['wp_rest_application_password_status'] );
	}

	public function tear_down() {
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
		RunnerController::set_runner( null );
		remove_action( 'rest_api_init', array( RunnerController::class, 'register_routes' ) );
		unset( $GLOBALS['wp_rest_application_password_status'] );
		parent::tear_down();
	}

	private function step( $id, $nonce = true ) {
		$r = new \WP_REST_Request( 'POST', '/dpwap-ai/v1/runs/' . $id . '/step' );
		if ( $nonce ) {
			$r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		return rest_do_request( $r );
	}

	public function test_permission_matrix() {
		$run = $this->kit->run( 'analysis' );
		wp_set_current_user( 0 );
		$this->assertContains( $this->step( $run['id'] )->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->step( $run['id'] )->get_status() );
		wp_set_current_user( $this->admin );
		$res = $this->step( $run['id'], false );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'dpwap_ai_cookie_required', $res->as_error()->get_error_code() );
		$GLOBALS['wp_rest_application_password_status'] = wp_get_current_user();
		$this->assertSame( 403, $this->step( $run['id'] )->get_status(), 'application password refused' );
	}

	public function test_answer_shape_and_wrong_run() {
		wp_set_current_user( $this->admin );
		$this->assertSame( 404, $this->step( 999999 )->get_status() );
		$run = $this->kit->run( 'analysis' );
		$old = $this->kit->runs->create( array( 'trigger_type' => 'manual', 'mode' => 'refresh', 'status' => 'completed' ) );
		$res = $this->step( $old['id'] );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'dpwap_ai_run_not_active', $res->as_error()->get_error_code() );
		$res = $this->step( $run['id'] );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		foreach ( array( 'status', 'run_id', 'stage', 'jobs_done', 'jobs_total', 'lock_held', 'slice_ms' ) as $k ) {
			$this->assertArrayHasKey( $k, $data );
		}
		$this->assertSame( (int) $run['id'], $data['run_id'] );
	}

	public function test_lock_held_answers_423_with_retry_after() {
		wp_set_current_user( $this->admin );
		$run = $this->kit->run( 'analysis' );
		$h   = $this->kit->lock->try_acquire( Runner::LOCK, 60 );
		$res = $this->step( $run['id'] );
		$this->assertSame( 423, $res->get_status() );
		$this->assertSame( 'dpwap_ai_locked', $res->get_data()['code'] );
		$this->assertSame( '3', $res->get_headers()['Retry-After'] );
		$this->kit->lock->release( $h );
	}

	public function test_rate_limit_sixty_per_minute() {
		wp_set_current_user( $this->admin );
		$run = $this->kit->run( 'analysis' );
		$h   = $this->kit->lock->try_acquire( Runner::LOCK, 600 );
		for ( $i = 0; $i < 60; $i++ ) {
			$this->assertSame( 423, $this->step( $run['id'] )->get_status() );
		}
		$this->assertSame( 429, $this->step( $run['id'] )->get_status() );
		$this->kit->lock->release( $h );
	}
}
