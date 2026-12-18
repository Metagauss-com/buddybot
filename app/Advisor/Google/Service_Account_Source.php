<?php
/**
 * Rung C-1: Google service account (SRS 04 GOO-020..026, GOO-083).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Contracts\GoogleSource;
use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Providers\Connection_Check;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Encryption;
use BuddyBot\Advisor\Support\PiiFilter;
use BuddyBot\Advisor\Support\Redactor;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Service-account JSON in Secret_Store (`google:sa`), JWT -> access token, then GSC / GA4 API calls via Google_Transport.
 */
final class Service_Account_Source implements GoogleSource {

	public const ID         = 'service_account';
	public const SECRET_ID  = 'google:sa';
	public const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	public const GSC_BASE   = 'https://www.googleapis.com/webmasters/v3';
	public const GA4_BASE   = 'https://analyticsdata.googleapis.com/v1beta';
	public const ADMIN_BASE = 'https://analyticsadmin.googleapis.com/v1beta';
	public const SCOPES     = array(
		'gsc' => 'https://www.googleapis.com/auth/webmasters.readonly',
		'ga4' => 'https://www.googleapis.com/auth/analytics.readonly',
	);
	public const KEEP       = array( 'type', 'client_email', 'private_key', 'token_uri', 'project_id' );
	public const GSC_MAX    = 25000;
	public const SKEW_LIMIT = 300;
	public const TEST_TTL   = 600;
	public const SITE_PERMS = array( 'siteOwner', 'siteFullUser', 'siteRestrictedUser' );

	/**
	 * Transport.
	 *
	 * @var Google_Transport|null
	 */
	private ?Google_Transport $transport;

	/**
	 * Secret store.
	 *
	 * @var Secret_Store
	 */
	private Secret_Store $secrets;

	/**
	 * Constructor.
	 *
	 * @param Google_Transport|null $transport Transport (default built lazily from the container).
	 * @param Secret_Store|null     $secrets   Secret store.
	 */
	public function __construct( ?Google_Transport $transport = null, ?Secret_Store $secrets = null ) {
		$this->transport = $transport;
		$this->secrets   = null === $secrets ? new Secret_Store() : $secrets;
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
	 * Credential present (no network).
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return in_array( $this->secrets->status( self::SECRET_ID ), array( 'constant', 'stored' ), true );
	}

	/**
	 * Status from the credential and the cached test (no network).
	 *
	 * @return Source_Status
	 */
	public function status(): Source_Status {
		$secret = $this->secrets->status( self::SECRET_ID );
		if ( ! in_array( $secret, array( 'constant', 'stored' ), true ) ) {
			return new Source_Status( self::ID, 'not_configured', array(), array(), 'unreadable' === $secret ? 'sa_invalid' : '' );
		}
		$caps   = array(
			'query_page_pairs' => true,
			'granularity'      => 'daily',
		);
		$fams   = array(
			'gsc' => true,
			'ga4' => true,
		);
		$cached = get_transient( Options::TRANSIENT_GOOGLE_TEST_PREFIX . self::ID );
		if ( is_array( $cached ) && isset( $cached['checks'] ) && is_array( $cached['checks'] ) ) {
			foreach ( $cached['checks'] as $c ) {
				if ( is_array( $c ) && 'fail' === ( $c['status'] ?? '' ) ) {
					$code  = (string) ( $c['code'] ?? '' );
					$state = in_array( $code, array( 'google_auth', 'google_invalid_grant' ), true ) ? 'needs_reauth' : ( 'google_forbidden' === $code ? 'permission_denied' : 'error' );
					return new Source_Status( self::ID, $state, $fams, $caps, $code );
				}
			}
		}
		return new Source_Status( self::ID, 'connected', $fams, $caps );
	}

	/**
	 * Validates pasted JSON and keeps only the needed fields (GOO-020/021).
	 *
	 * @param string $json JSON.
	 * @return string|\WP_Error Re-encoded JSON of the kept fields.
	 */
	public static function validate_json( string $json ) {
		if ( strlen( $json ) > Secret_Store::MAX_JSON_LENGTH ) {
			return Errors::make( 'sa_invalid', self::ID, 400, 0, 'too_long' );
		}
		$data = json_decode( $json, true, 5 );
		if ( ! is_array( $data ) ) {
			return Errors::make( 'sa_invalid', self::ID, 400, 0, 'not_json' );
		}
		$email = (string) ( $data['client_email'] ?? '' );
		$key   = (string) ( $data['private_key'] ?? '' );
		$fail  = '';
		if ( 'service_account' !== ( $data['type'] ?? '' ) ) {
			$fail = 'type';
		} elseif ( 1 !== preg_match( '/^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+\.iam\.gserviceaccount\.com$/', $email ) ) {
			$fail = 'client_email';
		} elseif ( false === strpos( $key, '-----BEGIN PRIVATE KEY-----' ) && false === strpos( $key, '-----BEGIN RSA PRIVATE KEY-----' ) ) {
			$fail = 'private_key';
		} elseif ( self::TOKEN_URL !== ( $data['token_uri'] ?? '' ) ) {
			$fail = 'token_uri';
		} elseif ( ! is_string( $data['project_id'] ?? null ) || '' === $data['project_id'] ) {
			$fail = 'project_id';
		}
		unset( $key );
		if ( '' !== $fail ) {
			return Errors::make( 'sa_invalid', self::ID, 400, 0, $fail );
		}
		$keep = array();
		foreach ( self::KEEP as $k ) {
			$keep[ $k ] = (string) $data[ $k ];
		}
		return (string) wp_json_encode( $keep );
	}

	/**
	 * Validates and stores the credential. Refused when a constant is in force.
	 *
	 * @param string $json JSON.
	 * @return true|\WP_Error
	 */
	public function save( string $json ) {
		if ( 'constant' === $this->secrets->status( self::SECRET_ID ) ) {
			return new \WP_Error(
				'dpwap_ai_invalid_param',
				__( 'This secret is set in wp-config.php and cannot be changed here.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
				array(
					'status' => 400,
					'param'  => 'json',
					'source' => 'constant',
				)
			);
		}
		$clean = self::validate_json( $json );
		if ( $clean instanceof \WP_Error ) {
			return $clean;
		}
		$res = $this->secrets->set( self::SECRET_ID, $clean );
		unset( $clean );
		if ( ! $res->ok ) {
			return new \WP_Error(
				'dpwap_ai_invalid_param',
				$res->message,
				array(
					'status' => 400,
					'param'  => 'json',
					'reason' => $res->status,
				)
			);
		}
		delete_transient( Options::TRANSIENT_SA_TOKEN );
		delete_transient( Options::TRANSIENT_GOOGLE_TEST_PREFIX . self::ID );
		return true;
	}

	/**
	 * Public connection data (never the key).
	 *
	 * @return array{client_email_masked:string,project_id:string}
	 */
	public function public_info(): array {
		$cred = $this->credential();
		if ( ! is_array( $cred ) ) {
			return array(
				'client_email_masked' => '',
				'project_id'          => '',
			);
		}
		$email = $cred['client_email'];
		$at    = strpos( $email, '@' );
		$local = false === $at ? $email : substr( $email, 0, $at );
		return array(
			'client_email_masked' => substr( $local, 0, 3 ) . '***' . ( false === $at ? '' : substr( $email, $at ) ),
			'project_id'          => $cred['project_id'],
		);
	}

	/**
	 * Access token for the families (cached encrypted; GOO-022/024, A-09-10).
	 *
	 * @param string[] $families gsc|ga4.
	 * @return string|\WP_Error
	 */
	public function token( array $families ) {
		$families = array_merge( $families, self::enabled_families() );
		$scopes   = array();
		foreach ( $families as $f ) {
			if ( isset( self::SCOPES[ $f ] ) ) {
				$scopes[] = self::SCOPES[ $f ];
			}
		}
		$scopes = array_values( array_unique( $scopes ) );
		sort( $scopes );
		if ( array() === $scopes ) {
			return Errors::make( 'google_unavailable', self::ID, 0, 0, 'no_family' );
		}
		$cached = $this->cached_token( $scopes );
		if ( null !== $cached ) {
			return $cached;
		}
		$cred = $this->credential();
		if ( ! is_array( $cred ) ) {
			return Errors::make( 'sa_invalid', self::ID, 0, 0, 'missing' );
		}
		$now = Clock::now();
		$jwt = Jwt::sign(
			array(
				'iss'   => $cred['client_email'],
				'scope' => implode( ' ', $scopes ),
				'aud'   => self::TOKEN_URL,
				'iat'   => $now,
				'exp'   => $now + 3600,
			),
			$cred['private_key']
		);
		unset( $cred );
		if ( $jwt instanceof \WP_Error ) {
			return $jwt;
		}
		Redactor::add_secret( $jwt );
		$family = in_array( 'gsc', $families, true ) ? 'gsc' : 'ga4';
		$res    = $this->transport()->send(
			'POST',
			self::TOKEN_URL,
			array(
				'form'   => true,
				'body'   => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
				'source' => self::ID,
			),
			'google_' . $family,
			array( $family )
		);
		unset( $jwt );
		if ( $res instanceof \WP_Error ) {
			return $this->skew_hint( $res );
		}
		$token = (string) ( $res['json']['access_token'] ?? '' );
		if ( '' === $token ) {
			return Errors::make( 'google_auth', self::ID, (int) $res['status'], 0, 'no_token' );
		}
		Redactor::add_secret( $token );
		$ttl = min( 3000, (int) ( $res['json']['expires_in'] ?? 3600 ) - 600 );
		if ( $ttl > 60 ) {
			try {
				$env = Encryption::encrypt(
					(string) wp_json_encode(
						array(
							'token'  => $token,
							'scopes' => $scopes,
							'exp'    => $now + $ttl,
						)
					),
					'google:sa_token'
				);
				set_transient( Options::TRANSIENT_SA_TOKEN, $env, $ttl );
			} catch ( \Throwable $e ) {
				// A-09-10: no encryption, no cache.
				delete_transient( Options::TRANSIENT_SA_TOKEN );
			}
		}
		return $token;
	}

	/**
	 * Families this source serves per the active map; both when none is set yet (first connection test).
	 *
	 * @return string[]
	 */
	public static function enabled_families(): array {
		$f = array_keys( Source_Manager::active_map(), self::ID, true );
		return array() === $f ? array( 'gsc', 'ga4' ) : $f;
	}

	/**
	 * Search analytics (GOO-025), paged with startRow.
	 *
	 * @param Window $w          Window.
	 * @param array  $dimensions page|query|date.
	 * @param int    $row_limit  Limit.
	 * @return Row_Set|\WP_Error
	 */
	public function fetch_search_analytics( Window $w, array $dimensions, int $row_limit ) {
		try {
			return $this->do_search_analytics( $w, $dimensions, $row_limit );
		} catch ( \Throwable $e ) {
			return Errors::internal( self::ID );
		}
	}

	/**
	 * GA4 runReport (GOO-083).
	 *
	 * @param Window    $w Window.
	 * @param Ga4_Query $q Query.
	 * @return Row_Set|\WP_Error
	 */
	public function fetch_ga4_report( Window $w, Ga4_Query $q ) {
		try {
			return $this->do_ga4( $w, $q );
		} catch ( \Throwable $e ) {
			return Errors::internal( self::ID );
		}
	}

	/**
	 * Properties (GOO-026).
	 *
	 * @return array|\WP_Error
	 */
	public function list_properties() {
		try {
			$sites = $this->gsc_sites();
			if ( $sites instanceof \WP_Error ) {
				return $sites;
			}
			$out = $sites;
			$ga4 = $this->ga4_properties();
			if ( $ga4 instanceof \WP_Error ) {
				if ( 'google_api_disabled' !== Errors::code( $ga4 ) && 'google_forbidden' !== Errors::code( $ga4 ) ) {
					return $ga4;
				}
				$out['ga4_manual'] = true;
			} else {
				$out = array_merge( $out, $ga4 );
			}
			return $out;
		} catch ( \Throwable $e ) {
			return Errors::internal( self::ID );
		}
	}

	/**
	 * Deletes the secret, token and test cache; removes the source from the active map. No revoke call.
	 *
	 * @return void
	 */
	public function disconnect(): void {
		$this->secrets->delete( self::SECRET_ID );
		delete_transient( Options::TRANSIENT_SA_TOKEN );
		delete_transient( Options::TRANSIENT_GOOGLE_TEST_PREFIX . self::ID );
		Source_Manager::forget( self::ID );
	}

	/**
	 * GOO-023 checks: token, gsc_sites, gsc_query, ga4_report. Cached 10 min.
	 *
	 * @param string[] $families Families to test.
	 * @return Connection_Check[]
	 */
	public function test_connection( array $families ): array {
		$families = array_values( array_intersect( array( 'gsc', 'ga4' ), $families ) );
		$checks   = array();
		$tok      = $this->token( $families );
		if ( $tok instanceof \WP_Error ) {
			$checks[] = self::fail( 'token', $tok );
			foreach ( array( 'gsc_sites', 'gsc_query', 'ga4_report' ) as $id ) {
				$checks[] = new Connection_Check( $id, 'skip' );
			}
			return $this->cache_test( $checks );
		}
		$checks[] = new Connection_Check( 'token', 'pass' );
		unset( $tok );
		$settings = self::settings();
		if ( in_array( 'gsc', $families, true ) ) {
			$sites = $this->gsc_sites();
			if ( $sites instanceof \WP_Error ) {
				$checks[] = self::fail( 'gsc_sites', $sites );
				$checks[] = new Connection_Check( 'gsc_query', 'skip' );
			} else {
				$ids      = array_column( $sites, 'id' );
				$prop     = (string) ( $settings['gsc_property'] ?? '' );
				$checks[] = '' !== $prop && in_array( $prop, $ids, true ) ? new Connection_Check( 'gsc_sites', 'pass' ) : new Connection_Check( 'gsc_sites', 'fail', 'google_forbidden', array( 'reason' => 'property_missing' ) );
				$end      = gmdate( 'Y-m-d', Clock::now() - 3 * DAY_IN_SECONDS );
				$q        = '' === $prop ? Errors::make( 'google_forbidden', self::ID, 0, 0, 'no_property' ) : $this->query_page( $prop, new Window( gmdate( 'Y-m-d', Clock::now() - 9 * DAY_IN_SECONDS ), $end ), array( 'page' ), 1, 0 );
				$checks[] = $q instanceof \WP_Error ? self::fail( 'gsc_query', $q ) : new Connection_Check( 'gsc_query', 'pass' );
			}
		} else {
			$checks[] = new Connection_Check( 'gsc_sites', 'skip' );
			$checks[] = new Connection_Check( 'gsc_query', 'skip' );
		}
		if ( in_array( 'ga4', $families, true ) ) {
			$y   = gmdate( 'Y-m-d', Clock::now() - DAY_IN_SECONDS );
			$res = $this->do_ga4( new Window( $y, $y ), new Ga4_Query( array(), array( 'sessions' ), 1 ) );
			if ( $res instanceof \WP_Error ) {
				$checks[] = self::fail( 'ga4_report', $res );
			} elseif ( 0 === (int) ( $res->meta['row_count'] ?? 0 ) ) {
				$checks[] = new Connection_Check( 'ga4_report', 'warn', 'no_data', array( 'hint' => 'add_service_account_to_ga4_property' ) );
			} else {
				$checks[] = new Connection_Check( 'ga4_report', 'pass' );
			}
		} else {
			$checks[] = new Connection_Check( 'ga4_report', 'skip' );
		}
		return $this->cache_test( $checks );
	}

	/**
	 * Stored property settings {gsc_property, ga4_property_id}.
	 *
	 * @return array
	 */
	public static function settings(): array {
		$s = get_option( Options::GOOGLE, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Valid GA4 property id.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function valid_ga4_id( string $id ): bool {
		return 1 === preg_match( '/^\d{1,20}$/', $id );
	}

	/**
	 * Search analytics body.
	 *
	 * @param Window $w          Window.
	 * @param array  $dimensions Dimensions.
	 * @param int    $row_limit  Limit.
	 * @return Row_Set|\WP_Error
	 */
	private function do_search_analytics( Window $w, array $dimensions, int $row_limit ) {
		$prop = (string) ( self::settings()['gsc_property'] ?? '' );
		if ( '' === $prop ) {
			return Errors::make( 'google_forbidden', self::ID, 0, 0, 'no_property' );
		}
		$dims = array_values( array_intersect( $dimensions, array( 'page', 'query', 'date' ) ) );
		$set  = new Row_Set( self::ID, 'gsc' );
		$left = max( 1, $row_limit );
		$at   = 0;
		$pii  = 0;
		while ( $left > 0 ) {
			$n    = min( self::GSC_MAX, $left );
			$page = $this->query_page( $prop, $w, $dims, $n, $at );
			if ( $page instanceof \WP_Error ) {
				return $page;
			}
			foreach ( $page as $r ) {
				$keys = array_values( (array) ( $r['keys'] ?? array() ) );
				$row  = array(
					'clicks'      => (int) ( $r['clicks'] ?? 0 ),
					'impressions' => (int) ( $r['impressions'] ?? 0 ),
					'ctr'         => (float) ( $r['ctr'] ?? 0 ),
					'position'    => (float) ( $r['position'] ?? 0 ),
				);
				foreach ( $dims as $i => $d ) {
					$v = (string) ( $keys[ $i ] ?? '' );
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
			$at   += count( $page );
			$left -= count( $page );
			if ( count( $page ) < $n ) {
				break;
			}
			if ( $left <= 0 ) {
				$set->truncated = true;
			}
		}
		$set->meta['pii_dropped'] = $pii;
		if ( 0 === $at ) {
			return Errors::make( 'no_data', self::ID, 200, 0, 'empty' );
		}
		return $set;
	}

	/**
	 * One searchAnalytics.query page.
	 *
	 * @param string $prop  Property (sc-domain: or URL).
	 * @param Window $w     Window.
	 * @param array  $dims  Dimensions.
	 * @param int    $limit Row limit.
	 * @param int    $start Start row.
	 * @return array|\WP_Error Rows.
	 */
	private function query_page( string $prop, Window $w, array $dims, int $limit, int $start ) {
		$tok = $this->token( array( 'gsc' ) );
		if ( $tok instanceof \WP_Error ) {
			return $tok;
		}
		$res = $this->transport()->send(
			'POST',
			self::GSC_BASE . '/sites/' . rawurlencode( $prop ) . '/searchAnalytics/query',
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $tok ),
				'body'    => array(
					'startDate'  => $w->start,
					'endDate'    => $w->end,
					'dimensions' => $dims,
					'rowLimit'   => min( self::GSC_MAX, max( 1, $limit ) ),
					'startRow'   => $start,
					'type'       => 'web',
					'dataState'  => 'final',
				),
				'source'  => self::ID,
			),
			'google_gsc',
			array( 'gsc' )
		);
		unset( $tok );
		if ( $res instanceof \WP_Error ) {
			return $res;
		}
		return isset( $res['json']['rows'] ) && is_array( $res['json']['rows'] ) ? $res['json']['rows'] : array();
	}

	/**
	 * GA4 report body.
	 *
	 * @param Window    $w Window.
	 * @param Ga4_Query $q Query.
	 * @return Row_Set|\WP_Error
	 */
	private function do_ga4( Window $w, Ga4_Query $q ) {
		$id = (string) ( self::settings()['ga4_property_id'] ?? '' );
		if ( ! self::valid_ga4_id( $id ) ) {
			return Errors::make( 'google_forbidden', self::ID, 0, 0, 'no_property' );
		}
		$tok = $this->token( array( 'ga4' ) );
		if ( $tok instanceof \WP_Error ) {
			return $tok;
		}
		$body = array(
			'dateRanges'          => array(
				array(
					'startDate' => $w->start,
					'endDate'   => $w->end,
				),
			),
			'dimensions'          => array_map(
				static function ( $d ) {
					return array( 'name' => $d );
				},
				$q->dimensions
			),
			'metrics'             => array_map(
				static function ( $m ) {
					return array( 'name' => $m );
				},
				$q->metrics
			),
			'limit'               => $q->limit,
			'offset'              => $q->offset,
			'keepEmptyRows'       => false,
			'returnPropertyQuota' => true,
		);
		if ( array() !== $q->filters ) {
			$body['dimensionFilter'] = $q->filters;
		}
		$res = $this->transport()->send(
			'POST',
			self::GA4_BASE . '/properties/' . $id . ':runReport',
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $tok ),
				'body'    => $body,
				'source'  => self::ID,
			),
			'google_ga4',
			array( 'ga4' )
		);
		unset( $tok );
		if ( $res instanceof \WP_Error ) {
			return $res;
		}
		$j    = $res['json'];
		$set  = new Row_Set( self::ID, 'ga4' );
		$dh   = array_column( (array) ( $j['dimensionHeaders'] ?? array() ), 'name' );
		$mh   = array_column( (array) ( $j['metricHeaders'] ?? array() ), 'name' );
		$rows = (array) ( $j['rows'] ?? array() );
		foreach ( $rows as $r ) {
			$extra = array();
			$url   = '';
			foreach ( (array) ( $r['dimensionValues'] ?? array() ) as $i => $v ) {
				$name = (string) ( $dh[ $i ] ?? 'd' . $i );
				if ( 'pagePath' === $name || 'pageLocation' === $name ) {
					$url = (string) ( $v['value'] ?? '' );
				} else {
					$extra[ $name ] = (string) ( $v['value'] ?? '' );
				}
			}
			foreach ( (array) ( $r['metricValues'] ?? array() ) as $i => $v ) {
				$extra[ (string) ( $mh[ $i ] ?? 'm' . $i ) ] = 0 + (float) ( $v['value'] ?? 0 );
			}
			$set->add(
				$w,
				array(
					'page_url' => $url,
					'extra'    => $extra,
				)
			);
		}
		$meta           = (array) ( $j['metadata'] ?? array() );
		$set->meta      = array(
			'row_count'               => (int) ( $j['rowCount'] ?? count( $rows ) ),
			'data_loss_other_row'     => ! empty( $meta['dataLossFromOtherRow'] ),
			'sampling'                => isset( $meta['samplingMetadatas'] ) ? (array) $meta['samplingMetadatas'] : array(),
			'subject_to_thresholding' => ! empty( $meta['subjectToThresholding'] ),
			'property_quota'          => isset( $j['propertyQuota'] ) ? (array) $j['propertyQuota'] : array(),
		);
		$set->truncated = $set->meta['row_count'] > $q->offset + count( $rows );
		return $set;
	}

	/**
	 * GSC sites for this site, domain properties first (GOO-026).
	 *
	 * @return array|\WP_Error
	 */
	private function gsc_sites() {
		$tok = $this->token( array( 'gsc' ) );
		if ( $tok instanceof \WP_Error ) {
			return $tok;
		}
		$res = $this->transport()->send(
			'GET',
			self::GSC_BASE . '/sites',
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $tok ),
				'source'  => self::ID,
			),
			'google_gsc',
			array( 'gsc' )
		);
		unset( $tok );
		if ( $res instanceof \WP_Error ) {
			return $res;
		}
		$home   = trailingslashit( strtolower( home_url( '/' ) ) );
		$host   = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$bare   = preg_replace( '/^www\./', '', $host );
		$domain = array();
		$prefix = array();
		foreach ( (array) ( $res['json']['siteEntry'] ?? array() ) as $s ) {
			$url  = (string) ( $s['siteUrl'] ?? '' );
			$perm = (string) ( $s['permissionLevel'] ?? '' );
			if ( ! in_array( $perm, self::SITE_PERMS, true ) ) {
				continue;
			}
			$item = array(
				'family'     => 'gsc',
				'id'         => $url,
				'label'      => $url,
				'permission' => $perm,
			);
			if ( 0 === strpos( $url, 'sc-domain:' ) ) {
				$d = strtolower( substr( $url, 10 ) );
				if ( $d === $host || $d === $bare || ( '' !== $d && substr( $host, -strlen( '.' . $d ) ) === '.' . $d ) ) {
					$domain[] = $item;
				}
			} elseif ( 0 === strpos( $home, trailingslashit( strtolower( $url ) ) ) ) {
				$prefix[] = $item;
			}
		}
		return array_merge( $domain, $prefix );
	}

	/**
	 * GA4 properties via Admin accountSummaries.
	 *
	 * @return array|\WP_Error
	 */
	private function ga4_properties() {
		$tok = $this->token( array( 'ga4' ) );
		if ( $tok instanceof \WP_Error ) {
			return $tok;
		}
		$res = $this->transport()->send(
			'GET',
			self::ADMIN_BASE . '/accountSummaries',
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $tok ),
				'source'  => self::ID,
			),
			'google_ga4',
			array( 'ga4' )
		);
		unset( $tok );
		if ( $res instanceof \WP_Error ) {
			return $res;
		}
		$out = array();
		foreach ( (array) ( $res['json']['accountSummaries'] ?? array() ) as $acc ) {
			foreach ( (array) ( $acc['propertySummaries'] ?? array() ) as $p ) {
				$id = (string) preg_replace( '#^properties/#', '', (string) ( $p['property'] ?? '' ) );
				if ( self::valid_ga4_id( $id ) ) {
					$out[] = array(
						'family'     => 'ga4',
						'id'         => $id,
						'label'      => sanitize_text_field( (string) ( $p['displayName'] ?? $id ) ),
						'permission' => 'read',
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Decoded credential (kept fields) or null.
	 *
	 * @return array|null
	 */
	private function credential(): ?array {
		$plain = $this->secrets->get( self::SECRET_ID );
		if ( null === $plain ) {
			return null;
		}
		$data = json_decode( $plain, true, 5 );
		unset( $plain );
		if ( ! is_array( $data ) || ! isset( $data['client_email'], $data['private_key'] ) ) {
			return null;
		}
		$out = array();
		foreach ( self::KEEP as $k ) {
			$out[ $k ] = (string) ( $data[ $k ] ?? '' );
		}
		return $out;
	}

	/**
	 * Cached token covering the scopes, or null.
	 *
	 * @param string[] $scopes Sorted scopes.
	 * @return string|null
	 */
	private function cached_token( array $scopes ): ?string {
		$env = get_transient( Options::TRANSIENT_SA_TOKEN );
		if ( ! is_string( $env ) || '' === $env ) {
			return null;
		}
		$plain = Encryption::decrypt( $env, 'google:sa_token' );
		$data  = null === $plain ? null : json_decode( $plain, true );
		if ( ! is_array( $data ) || (int) ( $data['exp'] ?? 0 ) <= Clock::now() || array() !== array_diff( $scopes, (array) ( $data['scopes'] ?? array() ) ) ) {
			return null;
		}
		$token = (string) ( $data['token'] ?? '' );
		if ( '' === $token ) {
			return null;
		}
		Redactor::add_secret( $token );
		return $token;
	}

	/**
	 * Adds the clock-skew hint to an invalid_grant error.
	 *
	 * @param \WP_Error $e Error.
	 * @return \WP_Error
	 */
	private function skew_hint( \WP_Error $e ): \WP_Error {
		if ( 'google_invalid_grant' !== Errors::code( $e ) ) {
			return $e;
		}
		$date = (string) ( $e->get_error_data()['date'] ?? '' );
		$ts   = '' === $date ? false : strtotime( $date );
		if ( false !== $ts && abs( $ts - Clock::now() ) > self::SKEW_LIMIT ) {
			$data             = (array) $e->get_error_data();
			$data['raw_code'] = 'clock_skew';
			$data['fix']      = 'check_server_time';
			$e->add_data( $data );
		}
		return $e;
	}

	/**
	 * Fail check from an error.
	 *
	 * @param string    $id Check id.
	 * @param \WP_Error $e  Error.
	 * @return Connection_Check
	 */
	private static function fail( string $id, \WP_Error $e ): Connection_Check {
		$data = (array) $e->get_error_data();
		return new Connection_Check(
			$id,
			'fail',
			Errors::code( $e ),
			array_intersect_key( $data, array_flip( array( 'raw_code', 'fix', 'status' ) ) )
		);
	}

	/**
	 * Caches test checks (10 min).
	 *
	 * @param Connection_Check[] $checks Checks.
	 * @return Connection_Check[]
	 */
	private function cache_test( array $checks ): array {
		set_transient(
			Options::TRANSIENT_GOOGLE_TEST_PREFIX . self::ID,
			array(
				'checked_gmt' => Clock::now_gmt(),
				'checks'      => array_map(
					static function ( Connection_Check $c ) {
						return $c->to_array();
					},
					$checks
				),
			),
			self::TEST_TTL
		);
		return $checks;
	}

	/**
	 * Transport (lazy).
	 *
	 * @return Google_Transport
	 */
	private function transport(): Google_Transport {
		if ( null === $this->transport ) {
			$c               = Bootstrap::container();
			$this->transport = null !== $c && $c->has( 'google.transport' ) ? $c->get( 'google.transport' ) : new Google_Transport( new Client() );
		}
		return $this->transport;
	}
}
