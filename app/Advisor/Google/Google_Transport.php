<?php
/**
 * Google-side wrapper over Http\Client (SRS 04 GOO-005, GOO-084 in-request part, section 10; A-09-3, A-09-6).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Http\ConsentRequired;
use BuddyBot\Advisor\Http\Http_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends one Google request with consent first (inside Http\Client), maps errors, retries once at most.
 * No sleep: a longer Retry-After comes back as a retryable error with retry_after for WP-10.
 */
final class Google_Transport {

	public const TIMEOUT          = 30;
	public const MAX_INLINE_RETRY = 2;

	/**
	 * Client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Logger.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Client      $client Client.
	 * @param Logger|null $logger Logger.
	 */
	public function __construct( Client $client, ?Logger $logger = null ) {
		$this->client = $client;
		$this->logger = $logger;
	}

	/**
	 * Sends a request.
	 *
	 * @param string $method  GET|POST.
	 * @param string $url     URL.
	 * @param array  $args    headers, body (array => JSON unless 'form' => true), timeout.
	 * @param string $service google_gsc|google_ga4.
	 * @param array  $scopes  gsc|ga4.
	 * @return array|\WP_Error {status, headers, body, json}
	 */
	public function send( string $method, string $url, array $args, string $service, array $scopes ) {
		$headers = (array) ( $args['headers'] ?? array() );
		$body    = $args['body'] ?? null;
		if ( ! empty( $args['form'] ) && is_array( $body ) ) {
			$body                    = http_build_query( $body, '', '&' );
			$headers['Content-Type'] = 'application/x-www-form-urlencoded';
		} elseif ( is_array( $body ) ) {
			$body                    = (string) wp_json_encode( $body );
			$headers['Content-Type'] = 'application/json';
		}
		$req = array(
			'headers' => $headers,
			'timeout' => (int) ( $args['timeout'] ?? self::TIMEOUT ),
		);
		if ( null !== $body ) {
			$req['body'] = $body;
		}
		$purpose = array(
			'service'       => $service,
			'scopes'        => $scopes,
			'payload_level' => '',
			'kind'          => 'google',
		);
		$source  = (string) ( $args['source'] ?? 'google' );
		$retried = false;
		while ( true ) {
			$start = microtime( true );
			try {
				$res = $this->client->request( $method, $url, $req, $purpose );
			} catch ( ConsentRequired $e ) {
				return Errors::make( 'not_consented', $source, 412, 0, 'consent' );
			} catch ( Http_Error $e ) {
				$this->log( $method, $url, 0, $start );
				if ( 'transport' === $e->error_code ) {
					return Errors::make( 'google_server', $source, 0, 0, 'network' );
				}
				return Errors::make( 'google_unavailable', $source, 0, 0, $e->error_code );
			}
			$this->log( $method, $url, (int) $res['status'], $start );
			$json  = json_decode( (string) $res['body'], true );
			$json  = is_array( $json ) ? $json : array();
			$error = $this->classify( (int) $res['status'], $json, (array) $res['headers'] );
			if ( null === $error ) {
				$res['json'] = $json;
				return $res;
			}
			$data = (array) $error->get_error_data();
			$code = Errors::code( $error );
			if ( ! $retried && in_array( $code, Errors::TRANSIENT, true ) && (int) $res['status'] > 0 && isset( $data['retry_after_header'] ) && $data['retry_after_header'] <= self::MAX_INLINE_RETRY ) {
				$retried = true;
				continue;
			}
			unset( $data['retry_after_header'] );
			$data['source'] = $source;
			$error->add_data( $data );
			return $error;
		}
	}

	/**
	 * Maps a response to an error, or null on success (section 10).
	 *
	 * @param int   $status  HTTP status.
	 * @param array $body    Decoded body.
	 * @param array $headers Headers.
	 * @return \WP_Error|null
	 */
	public function classify( int $status, array $body, array $headers ): ?\WP_Error {
		if ( $status >= 200 && $status < 300 ) {
			return null;
		}
		$reasons = self::reasons( $body );
		$retry   = self::retry_after( $headers );
		$raw     = '' === ( $reasons[0] ?? '' ) ? (string) $status : $reasons[0];
		if ( in_array( 'invalid_grant', $reasons, true ) ) {
			$code = 'google_invalid_grant';
		} elseif ( 401 === $status || in_array( 'invalid_client', $reasons, true ) || in_array( 'UNAUTHENTICATED', $reasons, true ) ) {
			$code = 'google_auth';
		} elseif ( 429 === $status || array_intersect( array( 'rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded', 'RESOURCE_EXHAUSTED' ), $reasons ) ) {
			$code = 'google_rate_limit';
		} elseif ( array_intersect( array( 'accessNotConfigured', 'SERVICE_DISABLED' ), $reasons ) ) {
			$code = 'google_api_disabled';
		} elseif ( 403 === $status || 404 === $status || in_array( 'PERMISSION_DENIED', $reasons, true ) || in_array( 'forbidden', $reasons, true ) ) {
			$code = 'google_forbidden';
		} elseif ( $status >= 500 || in_array( 'backendError', $reasons, true ) ) {
			$code = 'google_server';
		} else {
			$code = 'google_unavailable';
		}
		$e    = Errors::make( $code, 'google', $status, null === $retry ? ( 'google_rate_limit' === $code ? 60 : 0 ) : $retry, $raw );
		$data = (array) $e->get_error_data();
		if ( null !== $retry ) {
			$data['retry_after_header'] = $retry;
		}
		if ( 'google_invalid_grant' === $code ) {
			foreach ( $headers as $k => $v ) {
				if ( 'date' === strtolower( (string) $k ) ) {
					$data['date'] = substr( (string) ( is_array( $v ) ? reset( $v ) : $v ), 0, 64 );
				}
			}
		}
		$e->add_data( $data );
		return $e;
	}

	/**
	 * Reason strings of a Google error body (token endpoint and API shapes).
	 *
	 * @param array $body Body.
	 * @return string[]
	 */
	public static function reasons( array $body ): array {
		$out = array();
		if ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
			$out[] = $body['error'];
		}
		$err = isset( $body['error'] ) && is_array( $body['error'] ) ? $body['error'] : array();
		if ( isset( $err['status'] ) && is_string( $err['status'] ) ) {
			$out[] = $err['status'];
		}
		foreach ( array( 'errors', 'details' ) as $k ) {
			foreach ( (array) ( $err[ $k ] ?? array() ) as $item ) {
				if ( is_array( $item ) && isset( $item['reason'] ) && is_string( $item['reason'] ) ) {
					$out[] = $item['reason'];
				}
			}
		}
		// Reasons first, the generic status last.
		usort(
			$out,
			static function ( $a, $b ) {
				return (int) ( strtoupper( $a ) === $a ) - (int) ( strtoupper( $b ) === $b );
			}
		);
		return array_values( array_unique( $out ) );
	}

	/**
	 * Retry-After seconds, or null.
	 *
	 * @param array $headers Headers.
	 * @return int|null
	 */
	public static function retry_after( array $headers ): ?int {
		foreach ( $headers as $k => $v ) {
			if ( 'retry-after' === strtolower( (string) $k ) ) {
				$v = is_array( $v ) ? reset( $v ) : $v;
				return is_numeric( $v ) ? max( 0, (int) $v ) : null;
			}
		}
		return null;
	}

	/**
	 * INFO line: method, host, path (no query, site segment masked), status, ms. Never headers or bodies.
	 *
	 * @param string $method Method.
	 * @param string $url    URL.
	 * @param int    $status Status.
	 * @param float  $start  Start time.
	 * @return void
	 */
	private function log( string $method, string $url, int $status, float $start ): void {
		if ( null === $this->logger ) {
			return;
		}
		$parts = wp_parse_url( $url );
		$path  = (string) preg_replace( '#/sites/[^/]+#', '/sites/{site}', (string) ( $parts['path'] ?? '' ) );
		$this->logger->info(
			'google_http',
			array(
				'channel' => 'google',
				'method'  => $method,
				'host'    => (string) ( $parts['host'] ?? '' ),
				'path'    => $path,
				'status'  => $status,
				'ms'      => (int) round( ( microtime( true ) - $start ) * 1000 ),
			)
		);
	}
}
