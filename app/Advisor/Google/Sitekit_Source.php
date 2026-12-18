<?php
/**
 * Rung A: Site Kit by Google through its own REST routes, in-process (SRS 04 GOO-010..017; A-09-5, A-09-11).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Contracts\GoogleSource;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Http\ConsentRequired;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\PiiFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads Site Kit data with rest_do_request() as the stored owner user. Never reads Site Kit options, classes or files.
 * Every shape surprise fails closed to `sitekit_incompatible` (24 h cooldown).
 */
final class Sitekit_Source implements GoogleSource {

	public const ID          = 'sitekit';
	public const NS          = '/google-site-kit/v1';
	public const ROUTE_LIST  = '/core/modules/data/list';
	public const ROUTE_SA    = '/modules/search-console/data/searchanalytics';
	public const ROUTE_GSC_S = '/modules/search-console/data/settings';
	public const ROUTE_GA4_S = '/modules/analytics-4/data/settings';
	public const MAX_LIMIT   = 25000;
	public const PROBE_TTL   = 300;
	public const COOLDOWN    = DAY_IN_SECONDS;
	/** Security-layer refusals (not Site Kit's own permission callback). */
	public const BLOCK_CODES = array( 'rest_cannot_access', 'rest_login_required', 'rest_disabled', 'rest_not_logged_in', 'rest_authentication_required' );

	/**
	 * Detection override for tests: {installed: bool, namespace: bool}.
	 *
	 * @var array|null
	 */
	private static ?array $detection = null;

	/**
	 * Dispatcher ( \WP_REST_Request ) => \WP_REST_Response|\WP_Error.
	 *
	 * @var callable
	 */
	private $dispatch;

	/**
	 * Constructor.
	 *
	 * @param callable|null       $dispatch Dispatcher (default rest_do_request).
	 * @param Source_Manager|null $m        Manager (unused; reserved for GOO-017 self-test wiring).
	 */
	public function __construct( ?callable $dispatch = null, ?Source_Manager $m = null ) {
		unset( $m );
		$this->dispatch = null === $dispatch ? 'rest_do_request' : $dispatch;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Installed, namespace registered and last probe connected.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		if ( ! self::installed() || false !== get_transient( Options::TRANSIENT_SITEKIT_INCOMPATIBLE ) ) {
			return false;
		}
		$probe = wp_cache_get( 'sitekit_probe', 'dpwap_ai' );
		if ( ! is_array( $probe ) ) {
			$probe = $this->probe();
		}
		return 'connected' === ( $probe['state'] ?? '' );
	}

	/**
	 * Status (GOO-011).
	 *
	 * @return Source_Status
	 */
	public function status(): Source_Status {
		if ( ! self::installed() ) {
			return new Source_Status( self::ID, 'not_installed' );
		}
		if ( false !== get_transient( Options::TRANSIENT_SITEKIT_INCOMPATIBLE ) ) {
			return new Source_Status( self::ID, 'incompatible', array(), array(), 'sitekit_incompatible' );
		}
		$probe = $this->probe();
		return new Source_Status(
			self::ID,
			$probe['state'],
			$probe['families'],
			array(
				'query_page_pairs' => true,
				'granularity'      => 'aggregate',
			),
			$probe['code']
		);
	}

	/**
	 * Detection only (no dispatch, no consent needed): {installed, active, connected, modules[]}.
	 *
	 * @param bool $probe Whether to run the in-process probe (needs consent).
	 * @return array
	 */
	public function detect( bool $probe ): array {
		$installed = self::installed();
		$out       = array(
			'installed' => $installed,
			'active'    => $installed,
			'connected' => false,
			'modules'   => array(),
		);
		if ( $installed && $probe ) {
			$p                = $this->probe();
			$out['connected'] = 'connected' === $p['state'] || 'connected_no_gsc' === $p['state'];
			$out['modules']   = $p['modules'];
			$out['state']     = $p['state'];
		}
		return $out;
	}

	/**
	 * Search analytics (GOO-015): no paging (Site Kit exposes no startRow; A-09 step 1), truncated when the limit is hit.
	 *
	 * @param Window $w          Window.
	 * @param array  $dimensions page|query.
	 * @param int    $row_limit  Limit.
	 * @return Row_Set|\WP_Error
	 */
	public function fetch_search_analytics( Window $w, array $dimensions, int $row_limit ) {
		try {
			$dims  = array_values( array_intersect( $dimensions, array( 'page', 'query', 'date' ) ) );
			$limit = min( self::MAX_LIMIT, max( 1, $row_limit ) );
			$res   = $this->call(
				'GET',
				self::ROUTE_SA,
				array(
					'startDate'  => $w->start,
					'endDate'    => $w->end,
					'dimensions' => implode( ',', $dims ),
					'limit'      => $limit,
				),
				'gsc'
			);
			if ( $res instanceof \WP_Error ) {
				return $res;
			}
			if ( ! self::is_list( $res ) ) {
				return $this->incompatible( 'shape' );
			}
			$set = new Row_Set( self::ID, 'gsc' );
			$pii = 0;
			foreach ( $res as $r ) {
				if ( ! is_array( $r ) || ! isset( $r['keys'] ) || ! is_array( $r['keys'] ) || ! isset( $r['impressions'] ) || ! is_numeric( $r['impressions'] ) ) {
					return $this->incompatible( 'shape' );
				}
				if ( count( $r['keys'] ) < count( $dims ) ) {
					// GOO-015: pairs not obtainable from this Site Kit.
					$skip                       = new Row_Set( self::ID, 'gsc' );
					$skip->meta['skipped']      = 'no_pair_data';
					$skip->meta['capabilities'] = array( 'query_page_pairs' => false );
					return $skip;
				}
				$row  = array(
					'clicks'      => (int) ( $r['clicks'] ?? 0 ),
					'impressions' => (int) $r['impressions'],
					'ctr'         => (float) ( $r['ctr'] ?? 0 ),
					'position'    => (float) ( $r['position'] ?? 0 ),
				);
				$keys = array_values( $r['keys'] );
				foreach ( $dims as $i => $d ) {
					$v = (string) $keys[ $i ];
					if ( 'page' === $d ) {
						$row['page_url'] = $v;
					} elseif ( 'query' === $d ) {
						$row['query'] = $v;
					} else {
						$row['extra']['date'] = $v;
					}
				}
				if ( isset( $row['query'] ) && '' !== PiiFilter::reason( $row['query'] ) ) {
					++$pii;
					continue;
				}
				$set->add( $w, $row );
			}
			$set->truncated           = count( $res ) >= $limit;
			$set->meta['pii_dropped'] = $pii;
			if ( 0 === count( $res ) ) {
				return Errors::make( 'no_data', self::ID, 200, 0, 'empty' );
			}
			return $set;
		} catch ( \Throwable $e ) {
			return Errors::internal( self::ID );
		}
	}

	/**
	 * Not built: the analytics-4 `report` params were not confirmed from source (A-09-11).
	 *
	 * @param Window    $w Window.
	 * @param Ga4_Query $q Query.
	 * @return \WP_Error
	 */
	public function fetch_ga4_report( Window $w, Ga4_Query $q ) {
		unset( $w, $q );
		return Errors::not_supported( self::ID );
	}

	/**
	 * Properties from Site Kit's module settings.
	 *
	 * @return array|\WP_Error
	 */
	public function list_properties() {
		try {
			$out = array();
			$gsc = $this->call( 'GET', self::ROUTE_GSC_S, array(), 'gsc' );
			if ( $gsc instanceof \WP_Error ) {
				return $gsc;
			}
			if ( is_array( $gsc ) && isset( $gsc['propertyID'] ) && is_string( $gsc['propertyID'] ) && '' !== $gsc['propertyID'] ) {
				$out[] = array(
					'family'     => 'gsc',
					'id'         => $gsc['propertyID'],
					'label'      => $gsc['propertyID'],
					'permission' => 'sitekit',
				);
			}
			$ga4 = $this->call( 'GET', self::ROUTE_GA4_S, array(), 'ga4' );
			if ( is_array( $ga4 ) && isset( $ga4['propertyID'] ) && Service_Account_Source::valid_ga4_id( (string) $ga4['propertyID'] ) ) {
				$out[] = array(
					'family'     => 'ga4',
					'id'         => (string) $ga4['propertyID'],
					'label'      => (string) $ga4['propertyID'],
					'permission' => 'sitekit',
				);
			}
			return $out;
		} catch ( \Throwable $e ) {
			return Errors::internal( self::ID );
		}
	}

	/**
	 * Clears only our state (never touches Site Kit).
	 *
	 * @return void
	 */
	public function disconnect(): void {
		wp_cache_delete( 'sitekit_probe', 'dpwap_ai' );
		delete_option( Options::SITEKIT_OWNER );
		delete_transient( Options::TRANSIENT_GOOGLE_TEST_PREFIX . self::ID );
		Source_Manager::forget( self::ID );
	}

	/**
	 * Stores the owner user (GOO-012).
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function set_owner( int $user_id ): void {
		update_option( Options::SITEKIT_OWNER, $user_id, false );
	}

	/**
	 * Whether Site Kit is loaded and its REST namespace is registered.
	 *
	 * @return bool
	 */
	public static function installed(): bool {
		if ( null !== self::$detection ) {
			return ! empty( self::$detection['installed'] ) && ! empty( self::$detection['namespace'] );
		}
		if ( ! defined( 'GOOGLESITEKIT_VERSION' ) || ! function_exists( 'rest_get_server' ) ) {
			return false;
		}
		return in_array( ltrim( self::NS, '/' ), rest_get_server()->get_namespaces(), true );
	}

	/**
	 * Site Kit version (constant only).
	 *
	 * @return string
	 */
	public static function version(): string {
		if ( null !== self::$detection ) {
			return (string) ( self::$detection['version'] ?? 'test' );
		}
		return defined( 'GOOGLESITEKIT_VERSION' ) ? (string) constant( 'GOOGLESITEKIT_VERSION' ) : '';
	}

	/**
	 * Detection override.
	 *
	 * @internal tests only.
	 * @param array|null $d {installed, namespace, version} or null.
	 * @return void
	 */
	public static function override_detection_for_tests( ?array $d ): void {
		self::$detection = $d;
	}

	/**
	 * Probe of the modules list (5-minute cache): {state, code, families, modules}.
	 *
	 * @return array
	 */
	public function probe(): array {
		$cached = wp_cache_get( 'sitekit_probe', 'dpwap_ai' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$out = array(
			'state'    => 'not_connected',
			'code'     => '',
			'families' => array(),
			'modules'  => array(),
		);
		$res = $this->call( 'GET', self::ROUTE_LIST, array(), 'gsc' );
		if ( $res instanceof \WP_Error ) {
			$code         = Errors::code( $res );
			$out['code']  = $code;
			$map          = array(
				'sitekit_permission'   => 'needs_reauth',
				'sitekit_incompatible' => 'incompatible',
				'not_consented'        => 'not_configured',
			);
			$out['state'] = $map[ $code ] ?? 'error';
		} elseif ( ! self::is_list( $res ) ) {
			$this->incompatible( 'shape' );
			$out['state'] = 'incompatible';
			$out['code']  = 'sitekit_incompatible';
		} else {
			$mods = array();
			foreach ( $res as $m ) {
				if ( is_array( $m ) && isset( $m['slug'] ) && in_array( $m['slug'], array( 'search-console', 'analytics-4' ), true ) ) {
					$mods[ $m['slug'] ] = ! empty( $m['active'] ) && ! empty( $m['connected'] );
				}
			}
			$out['modules']  = array_keys( array_filter( $mods ) );
			$out['families'] = array(
				'gsc' => ! empty( $mods['search-console'] ),
				'ga4' => ! empty( $mods['analytics-4'] ),
			);
			if ( ! empty( $mods['search-console'] ) ) {
				$out['state'] = 'connected';
			} elseif ( ! empty( $mods['analytics-4'] ) ) {
				$out['state'] = 'connected_no_gsc';
			}
		}
		if ( 'not_configured' !== $out['state'] ) {
			wp_cache_set( 'sitekit_probe', $out, 'dpwap_ai', self::PROBE_TTL );
		}
		return $out;
	}

	/**
	 * One in-process request: consent FIRST, then as the owner user, restored in finally.
	 *
	 * @param string $method Method.
	 * @param string $route  Route below the namespace.
	 * @param array  $params Params.
	 * @param string $family gsc|ga4.
	 * @return mixed|\WP_Error Response data.
	 */
	private function call( string $method, string $route, array $params, string $family ) {
		try {
			ConsentGate::assert( 'google_' . $family, array( $family ) );
		} catch ( ConsentRequired $e ) {
			return Errors::make( 'not_consented', self::ID, 412, 0, 'consent' );
		}
		$owner = (int) get_option( Options::SITEKIT_OWNER, 0 );
		if ( $owner <= 0 || false === get_userdata( $owner ) ) {
			return Errors::make( 'sitekit_permission', self::ID, 0, 0, 'owner_missing' );
		}
		$previous = get_current_user_id();
		try {
			wp_set_current_user( $owner );
			$req = new \WP_REST_Request( $method, self::NS . $route );
			if ( 'GET' === $method ) {
				$req->set_query_params( $params );
			} else {
				$req->set_body_params( $params );
			}
			$res = call_user_func( $this->dispatch, $req );
		} finally {
			wp_set_current_user( $previous );
		}
		return $this->unwrap( $res );
	}

	/**
	 * Response data or a mapped error.
	 *
	 * @param mixed $res Response.
	 * @return mixed|\WP_Error
	 */
	private function unwrap( $res ) {
		$code   = '';
		$status = 200;
		if ( $res instanceof \WP_Error ) {
			$code   = (string) $res->get_error_code();
			$data   = $res->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		} elseif ( $res instanceof \WP_REST_Response ) {
			$status = (int) $res->get_status();
			$data   = $res->get_data();
			if ( $status >= 400 ) {
				$code = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
			} else {
				return $data;
			}
		} else {
			return $this->incompatible( 'not_a_response' );
		}
		if ( 404 === $status || 'rest_no_route' === $code ) {
			return $this->incompatible( 'rest_no_route' );
		}
		if ( in_array( $code, self::BLOCK_CODES, true ) ) {
			return Errors::make( 'rest_blocked', self::ID, $status, 0, $code );
		}
		if ( 401 === $status || 403 === $status ) {
			return Errors::make( 'sitekit_permission', self::ID, $status, 0, $code );
		}
		if ( 429 === $status ) {
			return Errors::make( 'google_rate_limit', self::ID, $status, 60, $code );
		}
		return Errors::make( 'google_server', self::ID, $status, 0, $code );
	}

	/**
	 * Sets the 24 h cooldown, logs a warning event and returns the error (GOO-013).
	 *
	 * @param string $why Reason.
	 * @return \WP_Error
	 */
	private function incompatible( string $why ): \WP_Error {
		set_transient(
			Options::TRANSIENT_SITEKIT_INCOMPATIBLE,
			array(
				'version' => self::version(),
				'code'    => $why,
				'gmt'     => Clock::now_gmt(),
			),
			self::COOLDOWN
		);
		wp_cache_delete( 'sitekit_probe', 'dpwap_ai' );
		$c = Bootstrap::container();
		if ( null !== $c && $c->has( 'logger' ) ) {
			$c->get( 'logger' )->warning(
				'sitekit_incompatible',
				array(
					'channel' => 'google',
					'code'    => 'sitekit_incompatible',
					'version' => self::version(),
					'reason'  => $why,
				)
			);
		}
		return Errors::make( 'sitekit_incompatible', self::ID, 0, 0, $why );
	}

	/**
	 * Whether a value is a list array.
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	private static function is_list( $v ): bool {
		return is_array( $v ) && ( array() === $v || array_keys( $v ) === range( 0, count( $v ) - 1 ) );
	}
}
