<?php
/**
 * Google connection routes (SRS 08 `/connections/google/*`, except relay/start; WP-09).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Google\Csv_Importer;
use BuddyBot\Advisor\Google\Errors;
use BuddyBot\Advisor\Google\Service_Account_Source;
use BuddyBot\Advisor\Google\Sitekit_Source;
use BuddyBot\Advisor\Google\Source_Manager;
use BuddyBot\Advisor\Google\Window;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Connection_Check;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detect, service-account save, CSV preview/commit, test, property and delete. Never echoes a key, token or path.
 */
final class GoogleConnectionsController {

	public const RATE_SAVE   = 12;
	public const RATE_TEST   = 10;
	public const RATE_WINDOW = 600;
	public const METHODS     = array( 'sitekit', 'service_account', 'csv' );
	public const METHOD_RE   = '(?P<method>sitekit|service_account|csv)';
	public const BASE        = '/connections/google';

	/**
	 * Registers the routes. relay/start is not registered (rung D disabled, A-09-14).
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		$ns     = ConsentController::NAMESPACE_V1;
		$manage = array( __CLASS__, 'permission_manage' );
		$secret = array( ConsentController::class, 'permission' );
		$routes = array(
			'/detect'             => array( 'POST', 'detect', $manage ),
			'/service-account'    => array( 'POST', 'service_account', $secret ),
			'/csv'                => array( 'POST', 'csv', $manage ),
			'/test'               => array( 'POST', 'test', $manage ),
			'/property'           => array( 'POST', 'property', $manage ),
			'/' . self::METHOD_RE => array( 'DELETE', 'delete', $secret ),
		);
		foreach ( $routes as $path => $r ) {
			register_rest_route(
				$ns,
				self::BASE . $path,
				array(
					'methods'             => $r[0],
					'callback'            => array( __CLASS__, $r[1] ),
					'permission_callback' => $r[2],
				)
			);
		}
	}

	/**
	 * `dpwap_ai_manage` plus the cookie/nonce rule of ConsentController::permission().
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function permission_manage( $request ) {
		if ( ! Capabilities::can( Capabilities::MANAGE ) ) {
			return false;
		}
		if ( (bool) apply_filters( 'dpwap_ai_allow_external_clients', false ) ) {
			return true;
		}
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( ConsentController::app_password_used() || '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error( 'dpwap_ai_cookie_required', __( 'This action needs a logged-in browser session.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Site Kit detection; the in-process probe runs only with Google consent. No Google call.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function detect( $request ) {
		unset( $request );
		$limited = ConsentController::limit( 'google_conn', get_current_user_id(), self::RATE_SAVE, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		$consented = true;
		try {
			ConsentGate::assert( 'google_gsc', array( 'gsc' ) );
		} catch ( \Throwable $e ) {
			$consented = false;
		}
		$sk = self::manager()->get( 'sitekit' );
		$d  = $sk instanceof Sitekit_Source ? $sk->detect( $consented ) : array(
			'installed' => false,
			'active'    => false,
			'connected' => false,
			'modules'   => array(),
		);
		return rest_ensure_response( array( 'site_kit' => $d ) );
	}

	/**
	 * Saves the service-account JSON (body `json` or a multipart `.json` file).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function service_account( $request ) {
		$limited = ConsentController::limit( 'google_conn', get_current_user_id(), self::RATE_SAVE, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		if ( array() !== array_intersect( array( 'json', 'private_key' ), array_keys( (array) $request->get_query_params() ) ) ) {
			return self::invalid( 'json' );
		}
		$body  = self::body( $request );
		$json  = null;
		$files = $request->get_file_params();
		if ( isset( $files['file'] ) && is_array( $files['file'] ) ) {
			$f = $files['file'];
			if ( ! empty( $f['error'] ) || ! is_uploaded_file( (string) ( $f['tmp_name'] ?? '' ) ) || (int) ( $f['size'] ?? 0 ) > Secret_Store::MAX_JSON_LENGTH ) {
				return self::invalid( 'file' );
			}
			$json = (string) file_get_contents( (string) $f['tmp_name'], false, null, 0, Secret_Store::MAX_JSON_LENGTH + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- small uploaded JSON, read once
		} elseif ( isset( $body['json'] ) && is_string( $body['json'] ) ) {
			$json = $body['json'];
		}
		if ( null === $json ) {
			return self::invalid( 'json' );
		}
		$src = self::sa();
		$ok  = $src->save( $json );
		unset( $json, $body );
		if ( $ok instanceof \WP_Error ) {
			return self::rest_error( $ok, 'json' );
		}
		do_action( 'dpwap_ai_security_event', 'google_sa_saved', array() );
		return rest_ensure_response( self::connection( 'service_account' ) );
	}

	/**
	 * CSV upload: mode=preview (default) or commit.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function csv( $request ) {
		$limited = ConsentController::limit( 'google_conn', get_current_user_id(), self::RATE_SAVE, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		$p    = self::body( $request );
		$mode = (string) ( $p['mode'] ?? 'preview' );
		if ( ! in_array( $mode, array( 'preview', 'commit' ), true ) ) {
			return self::invalid( 'mode' );
		}
		$user = get_current_user_id();
		if ( 'commit' === $mode ) {
			$res = Csv_Importer::commit_preview( $user );
			if ( $res instanceof \WP_Error ) {
				return $res;
			}
			return rest_ensure_response( $res );
		}
		$files = $request->get_file_params();
		if ( ! isset( $files['file'] ) || ! is_array( $files['file'] ) ) {
			return self::invalid( 'file' );
		}
		$range = null;
		if ( isset( $p['start'] ) || isset( $p['end'] ) ) {
			$range = Window::try_make( (string) ( $p['start'] ?? '' ), (string) ( $p['end'] ?? '' ) );
			if ( null === $range ) {
				return self::invalid( 'start' );
			}
		}
		$res = self::importer()->parse_upload( $files['file'], $range );
		if ( $res instanceof \WP_Error ) {
			return self::rest_error( $res, 'file' );
		}
		Csv_Importer::store_preview( $user, $res );
		return rest_ensure_response(
			array(
				'rows'     => count( $res['rows'] ),
				'period'   => $res['period'],
				'counts'   => $res['counts'],
				'preview'  => $res['preview'],
				'mapped'   => $res['mapped'],
				'unmapped' => $res['unmapped'],
			)
		);
	}

	/**
	 * Connection test (owner-run calls Google). HTTP 200 with ok=false on failure.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function test( $request ) {
		$limited = ConsentController::limit( 'google_test', get_current_user_id(), self::RATE_TEST, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		$method = (string) ( self::body( $request )['method'] ?? '' );
		if ( ! in_array( $method, array( 'sitekit', 'service_account' ), true ) ) {
			return self::invalid( 'method' );
		}
		$data = self::run_test( $method, get_current_user_id() );
		return rest_ensure_response( $data );
	}

	/**
	 * Test runner shared with the CLI.
	 *
	 * @param string $method  sitekit|service_account.
	 * @param int    $user_id Acting user (Site Kit owner when none is stored).
	 * @return array {ok, checks[], properties[]}
	 */
	public static function run_test( string $method, int $user_id ): array {
		$props = array();
		if ( 'service_account' === $method ) {
			$checks = self::sa()->test_connection( array( 'gsc', 'ga4' ) );
			if ( 'pass' === $checks[0]->status ) {
				$l     = self::sa()->list_properties();
				$props = is_array( $l ) ? $l : array();
			}
		} else {
			if ( (int) get_option( Options::SITEKIT_OWNER, 0 ) <= 0 && $user_id > 0 ) {
				Sitekit_Source::set_owner( $user_id );
			}
			$sk     = self::manager()->get( 'sitekit' );
			$st     = $sk->status();
			$checks = array( new Connection_Check( 'sitekit', 'connected' === $st->state ? 'pass' : ( 'connected_no_gsc' === $st->state ? 'warn' : 'fail' ), $st->message_code, array( 'state' => $st->state ) ) );
			if ( 'connected' === $st->state ) {
				$l     = $sk->list_properties();
				$props = is_array( $l ) ? $l : array();
			}
			set_transient(
				Options::TRANSIENT_GOOGLE_TEST_PREFIX . 'sitekit',
				array(
					'checked_gmt' => gmdate( 'Y-m-d H:i:s' ),
					'checks'      => array( $checks[0]->to_array() ),
				),
				600
			);
		}
		$ok = true;
		foreach ( $checks as $c ) {
			if ( 'fail' === $c->status ) {
				$ok = false;
			}
		}
		return array(
			'ok'         => $ok,
			'checks'     => array_map(
				static function ( Connection_Check $c ) {
					return $c->to_array();
				},
				$checks
			),
			'properties' => $props,
		);
	}

	/**
	 * Saves the chosen properties and the active source.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function property( $request ) {
		$limited = ConsentController::limit( 'google_conn', get_current_user_id(), self::RATE_SAVE, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		$p        = self::body( $request );
		$settings = Service_Account_Source::settings();
		$method   = (string) ( $p['method'] ?? 'service_account' );
		if ( ! in_array( $method, self::METHODS, true ) ) {
			return self::invalid( 'method' );
		}
		$src   = self::manager()->get( $method );
		$known = null;
		$ga4s  = array();
		if ( null !== $src && 'csv' !== $method && $src->is_available() ) {
			$l = $src->list_properties();
			if ( is_array( $l ) ) {
				$known = array();
				foreach ( $l as $item ) {
					if ( is_array( $item ) && isset( $item['family'], $item['id'] ) ) {
						if ( 'ga4' === $item['family'] ) {
							$ga4s[] = (string) $item['id'];
						} else {
							$known[] = (string) $item['id'];
						}
					}
				}
			}
		}
		if ( array_key_exists( 'gsc_property', $p ) ) {
			$g = is_string( $p['gsc_property'] ) ? trim( $p['gsc_property'] ) : '';
			$f = 1 === preg_match( '/^sc-domain:[a-z0-9.-]{1,253}$/i', $g ) || ( 0 === strpos( $g, 'https://' ) && false !== wp_http_validate_url( $g ) ) || ( 0 === strpos( $g, 'http://' ) && strlen( $g ) < 300 );
			if ( ! $f || ( ! empty( $known ) && ! in_array( $g, $known, true ) ) ) {
				return self::invalid( 'gsc_property' );
			}
			$settings['gsc_property'] = $g;
		}
		if ( array_key_exists( 'ga4_property_id', $p ) ) {
			$g = is_scalar( $p['ga4_property_id'] ) ? (string) $p['ga4_property_id'] : '';
			if ( ! Service_Account_Source::valid_ga4_id( $g ) || ( array() !== $ga4s && ! in_array( $g, $ga4s, true ) ) ) {
				return self::invalid( 'ga4_property_id' );
			}
			$settings['ga4_property_id'] = $g;
		}
		update_option( Options::GOOGLE, $settings, false );
		foreach ( array(
			'gsc' => 'gsc_property',
			'ga4' => 'ga4_property_id',
		) as $fam => $k ) {
			if ( isset( $p[ $k ] ) && 'csv' !== $method ) {
				self::manager()->set_active( $fam, $method );
			}
		}
		return rest_ensure_response( self::connection( $method ) );
	}

	/**
	 * Disconnects a method (no revoke call exists without the relay).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete( $request ) {
		$limited = ConsentController::limit( 'google_conn', get_current_user_id(), self::RATE_SAVE, self::RATE_WINDOW );
		if ( null !== $limited ) {
			return $limited;
		}
		$method = (string) $request['method'];
		$src    = self::manager()->get( $method );
		if ( null === $src ) {
			return new \WP_Error( 'dpwap_ai_not_found', __( 'This connection method is not available.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 404 ) );
		}
		$src->disconnect();
		if ( 'service_account' === $method ) {
			do_action( 'dpwap_ai_security_event', 'google_sa_deleted', array() );
		}
		return rest_ensure_response(
			array(
				'deleted' => true,
				'revoked' => false,
			)
		);
	}

	/**
	 * Connection payload (never the key).
	 *
	 * @param string $method Method.
	 * @return array
	 */
	public static function connection( string $method ): array {
		$src = self::manager()->get( $method );
		$out = array(
			'method' => $method,
			'status' => null === $src ? 'not_configured' : $src->status()->state,
			'active' => array_keys( Source_Manager::active_map(), $method, true ),
		);
		if ( 'service_account' === $method ) {
			$out          += self::sa()->public_info();
			$out['source'] = ( new Secret_Store() )->status( Service_Account_Source::SECRET_ID );
		}
		return $out;
	}

	/**
	 * Maps a Google error to a REST error (08 names), without echoing input.
	 *
	 * @param \WP_Error $e     Error.
	 * @param string    $param Param.
	 * @return \WP_Error
	 */
	private static function rest_error( \WP_Error $e, string $param ): \WP_Error {
		$code = Errors::code( $e );
		$data = (array) $e->get_error_data();
		if ( 'file_too_large' === $code ) {
			return new \WP_Error( 'dpwap_ai_file_too_large', $e->get_error_message(), array( 'status' => 413 ) );
		}
		if ( in_array( $code, array( 'sa_invalid', 'csv_invalid' ), true ) ) {
			return new \WP_Error(
				'dpwap_ai_invalid_param',
				$e->get_error_message(),
				array(
					'status' => 400,
					'param'  => $param,
					'reason' => (string) ( $data['raw_code'] ?? '' ),
					'code'   => $code,
				)
			);
		}
		if ( 'invalid_param' === $code ) {
			return $e;
		}
		return new \WP_Error( 'dpwap_ai_google_unavailable', $e->get_error_message(), array( 'status' => 502 ) );
	}

	/**
	 * Body params (JSON, else form); never query args.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private static function body( $request ): array {
		$json = $request->get_json_params();
		if ( is_array( $json ) ) {
			return $json;
		}
		$form = $request->get_body_params();
		return is_array( $form ) ? $form : array();
	}

	/**
	 * Invalid-param error.
	 *
	 * @param string $param Param.
	 * @return \WP_Error
	 */
	private static function invalid( string $param ): \WP_Error {
		return new \WP_Error(
			'dpwap_ai_invalid_param',
			/* translators: %s: request field name. */
			sprintf( __( 'Invalid or unexpected field: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), sanitize_key( $param ) ),
			array(
				'status' => 400,
				'param'  => sanitize_key( $param ),
			)
		);
	}

	/**
	 * Manager from the container.
	 *
	 * @return Source_Manager
	 */
	private static function manager(): Source_Manager {
		$c = Bootstrap::container();
		return null !== $c && $c->has( 'google.sources' ) ? $c->get( 'google.sources' ) : new Source_Manager();
	}

	/**
	 * Service-account source.
	 *
	 * @return Service_Account_Source
	 */
	private static function sa(): Service_Account_Source {
		$s = self::manager()->get( 'service_account' );
		return $s instanceof Service_Account_Source ? $s : new Service_Account_Source();
	}

	/**
	 * CSV importer from the container.
	 *
	 * @return Csv_Importer
	 */
	private static function importer(): Csv_Importer {
		$c = Bootstrap::container();
		return null !== $c && $c->has( 'google.csv' ) ? $c->get( 'google.csv' ) : new Csv_Importer();
	}
}
