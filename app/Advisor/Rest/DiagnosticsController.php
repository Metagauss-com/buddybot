<?php
/**
 * Diagnostics routes of bbai/v1: GET /diagnostics/health, GET /diagnostics/bundle,
 * POST /diagnostics/repair (SRS 08 5.2, 10 6/7; WP-17c).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Jobs\CronQueue;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Providers\Provider_Ids;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LockRepository;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The bundle is built in memory, re-checked by the Redactor (BundleBuilder) and sent as the
 * response body: nothing is written to disk (A-17c-3).
 */
final class DiagnosticsController {

	public const REPAIRS = array( 'recreate_tables', 'reset_locks', 'reschedule_cron', 'reset_circuit' );

	/**
	 * Route config: key => [method, path, cap, cookie, [max, window], callback].
	 */
	public const ROUTES = array(
		'health' => array( 'GET', '/diagnostics/health', Capabilities::MANAGE, false, array( 30, 60 ), 'health' ),
		'bundle' => array( 'GET', '/diagnostics/bundle', Capabilities::SECRETS, true, array( 3, 3600 ), 'bundle' ),
		'repair' => array( 'POST', '/diagnostics/repair', Capabilities::MANAGE, true, array( 12, 3600 ), 'repair' ),
	);

	/**
	 * Registers the routes (rest_api_init).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		foreach ( self::ROUTES as $key => $r ) {
			register_rest_route(
				BaseController::NAMESPACE_V1,
				$r[1],
				array(
					array(
						'methods'             => $r[0],
						'callback'            => array( self::class, 'dispatch' ),
						'permission_callback' => array( self::class, 'permission' ),
						'args'                => 'health' === $key ? array( 'force' => array( 'type' => 'boolean' ) ) : array(),
						'bbai_route'          => $key,
					),
				)
			);
		}
	}

	/**
	 * Capability per route; cookie + nonce for the bundle and repair.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$key = self::key( $request );
		if ( '' === $key ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		$guard = BaseController::guard( $request, self::ROUTES[ $key ][2], self::ROUTES[ $key ][3] );
		if ( true !== $guard ) {
			return $guard;
		}
		$cap = BaseController::body_cap( $request, BaseController::BODY_DECISION );
		return null === $cap ? true : $cap;
	}

	/**
	 * Limiter, then the callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function dispatch( $request ) {
		$key = self::key( $request );
		$r   = self::ROUTES[ $key ];
		$lim = BaseController::limit( 'diag_' . $key, get_current_user_id(), $r[4][0], $r[4][1] );
		if ( null !== $lim ) {
			return $lim;
		}
		$out = call_user_func( array( self::class, $r[5] ), $request );
		return $out instanceof \WP_Error || $out instanceof \WP_REST_Response ? $out : rest_ensure_response( $out );
	}

	/**
	 * GET /diagnostics/health: checklist `[{id, status, message_key, fix_key, message, fix}]`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	public static function health( $request ) {
		return self::health_rows( (bool) $request['force'] );
	}

	/**
	 * Health rows (shared with the parity test).
	 *
	 * @param bool $force Bypass the 5 minute cache.
	 * @return array[]
	 */
	public static function health_rows( bool $force ): array {
		$out = array();
		foreach ( Bootstrap::container()->get( 'health' )->run( $force ) as $r ) {
			$problem = in_array( $r->status, array( 'warn', 'fail' ), true ) && '' !== $r->code;
			$entry   = '' !== $r->code ? ErrorCatalogue::get( $r->code ) : null;
			$out[]   = array(
				'id'          => $r->id,
				'status'      => $r->status,
				'message_key' => $r->code,
				'fix_key'     => $problem ? $r->code : '',
				'message'     => null === $entry ? '' : (string) $entry['admin_message'],
				'fix'         => $problem && null !== $entry ? (string) $entry['fix_action'] : '',
			);
		}
		return $out;
	}

	/**
	 * GET /diagnostics/bundle: redacted JSON as a download; never written to disk.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function bundle( $request ) {
		unset( $request );
		$builder = Bootstrap::container()->get( 'bundle' );
		try {
			$bundle = $builder->build();
			foreach ( (array) ( $bundle['log'] ?? array() ) as $i => $row ) {
				if ( is_array( $row ) && isset( $row['context'] ) ) {
					$bundle['log'][ $i ]['context'] = LogsController::hide_text( $row['context'] ); // No prompt or post text in the bundle (BundleBuilder keeps debug context).
				}
			}
			$json = $builder->to_json( $bundle );
		} catch ( \Throwable $e ) {
			unset( $e );
			return BaseController::error( 'redaction_failed' );
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return BaseController::error( 'redaction_failed' );
		}
		$logger = Bootstrap::container()->get( 'logger' );
		$logger->audit(
			'Diagnostics bundle downloaded.',
			array(
				'channel' => 'rest',
				'user_id' => get_current_user_id(),
			)
		);
		$logger->flush();
		$response = new \WP_REST_Response( $data, 200 );
		$response->header( 'Content-Disposition', 'attachment; filename="bbai-diagnostics-' . gmdate( 'Ymd-His' ) . '.json"' );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * POST /diagnostics/repair: `{ action, confirm:true [, id] }`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function repair( $request ) {
		$body = BaseController::body( $request, array( 'action', 'confirm', 'id' ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$action = isset( $body['action'] ) && is_string( $body['action'] ) ? $body['action'] : '';
		if ( ! in_array( $action, self::REPAIRS, true ) ) {
			return BaseController::invalid( 'action' );
		}
		$confirm = BaseController::confirm( $body );
		if ( null !== $confirm ) {
			return $confirm;
		}
		$c = Bootstrap::container();
		switch ( $action ) {
			case 'recreate_tables':
				$result = array( 'ok' => Migrator::ensure() );
				break;
			case 'reset_locks':
				$result = array( 'released' => self::release_expired_locks( $c->get( 'lock' ) ) );
				break;
			case 'reschedule_cron':
				$queue  = $c->get( 'jobs.queue' ); // Cron::ensure_scheduled() refuses the REST context; same queue call.
				$result = array( 'ok' => $queue instanceof CronQueue && $queue->ensure_daily() );
				break;
			default:
				$ids = array_merge( Provider_Ids::ALL, array( 'google' ) );
				if ( isset( $body['id'] ) ) {
					if ( ! is_string( $body['id'] ) || ! in_array( $body['id'], $ids, true ) ) {
						return BaseController::invalid( 'id' );
					}
					$ids = array( $body['id'] );
				}
				foreach ( $ids as $id ) {
					$c->get( 'circuit' )->close( $id );
				}
				$result = array( 'closed' => array_values( $ids ) );
		}
		delete_transient( Options::TRANSIENT_HEALTH );
		$c->get( 'logger' )->audit(
			'Diagnostics repair run.',
			array(
				'channel' => 'rest',
				'action'  => $action,
				'user_id' => get_current_user_id(),
			)
		);
		$c->get( 'logger' )->flush();
		return array( 'action' => $action ) + $result;
	}

	/**
	 * Releases expired module locks only (a live lock belongs to a running step).
	 *
	 * @param mixed $lock Lock service.
	 * @return int
	 */
	private static function release_expired_locks( $lock ): int {
		$repo = new LockRepository();
		$n    = 0;
		foreach ( $repo->list_prefixed( Options::LOCK_PREFIX, 200 ) as $row ) {
			if ( $lock instanceof Lock && $lock->is_expired( (string) $row['value'] ) && $repo->compare_and_delete( (string) $row['name'], (string) $row['value'] ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Route key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function key( $request ): string {
		$attr = $request->get_attributes();
		$key  = is_array( $attr ) ? (string) ( $attr['bbai_route'] ?? '' ) : '';
		return isset( self::ROUTES[ $key ] ) ? $key : '';
	}
}
