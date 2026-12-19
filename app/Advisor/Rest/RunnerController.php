<?php
/**
 * Admin step route POST /bbai/v1/runs/{id}/step (SRS 08 JOB-133, JOB-170..172; A-12-9).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Jobs\Runner;
use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One bounded tick for the no-loopback fallback. WP-17 folds this into RunsController (same path).
 */
final class RunnerController {

	public const RATE_LIMIT  = 60;
	public const RATE_WINDOW = 60;
	public const RETRY_AFTER = 3;

	/**
	 * Test seam: runner.
	 *
	 * @var Runner|null
	 */
	private static ?Runner $runner = null;

	/**
	 * Registers the route (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			BaseController::NAMESPACE_V1,
			'/runs/(?P<id>\d+)/step',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'step' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Test seam.
	 *
	 * @param Runner|null $runner Runner.
	 * @return void
	 */
	public static function set_runner( ?Runner $runner ): void {
		self::$runner = $runner;
	}

	/**
	 * Through the shared guard (WP-21d, F-12: module switch, login, `bbai_manage`, safe mode), then the
	 * cookie + nonce rule; Application Passwords refused.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$guard = BaseController::guard( $request, Capabilities::MANAGE, false );
		if ( true !== $guard ) {
			return $guard;
		}
		$cookie = Permissions::cookie( $request, false ); // Unchanged: this route never honoured bbai_allow_external_clients.
		return null === $cookie ? true : $cookie;
	}

	/**
	 * One slice of the active run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function step( $request ) {
		$limited = BaseController::limit( 'step', get_current_user_id(), self::RATE_LIMIT, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		$runner = self::runner();
		$runs   = self::runs();
		if ( null === $runner || null === $runs ) {
			return new \WP_Error( 'bbai_internal', __( 'The runner isn\'t available.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 500 ) );
		}
		$id  = (int) $request['id'];
		$run = $runs->find( $id );
		if ( null === $run ) {
			return new \WP_Error( 'bbai_not_found', __( 'That run doesn\'t exist.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 404 ) );
		}
		$active = $runs->active();
		if ( null === $active || (int) $active['id'] !== $id ) {
			return new \WP_Error( 'bbai_run_not_active', __( 'That run isn\'t active.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 409 ) );
		}
		$host   = Bootstrap::container() && Bootstrap::container()->has( 'jobs.host' ) ? Bootstrap::container()->get( 'jobs.host' ) : null;
		$budget = null === $host ? null : (float) $host->web_budget_s();
		$t      = $runner->tick( 'admin_step', $budget );
		if ( $t->lock_held() ) {
			$r = new \WP_REST_Response(
				array(
					'code'    => 'bbai_locked',
					'message' => __( 'Another step is running. Try again in a few seconds.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'data'    => array( 'status' => 423 ),
				),
				423
			);
			$r->header( 'Retry-After', (string) self::RETRY_AFTER );
			return $r;
		}
		return rest_ensure_response( $t->to_array() );
	}

	/**
	 * Runner.
	 *
	 * @return Runner|null
	 */
	private static function runner(): ?Runner {
		if ( null !== self::$runner ) {
			return self::$runner;
		}
		$c = Bootstrap::container();
		$r = null !== $c && $c->has( 'runner' ) ? $c->get( 'runner' ) : null;
		return $r instanceof Runner ? $r : null;
	}

	/**
	 * Runs repository.
	 *
	 * @return \BuddyBot\Advisor\Storage\Repository\RunRepository|null
	 */
	private static function runs() {
		$c = Bootstrap::container();
		return null !== $c ? $c->get( 'repo.runs' ) : new \BuddyBot\Advisor\Storage\Repository\RunRepository();
	}
}
