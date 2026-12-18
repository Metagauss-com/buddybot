<?php
/**
 * Provider transport: retry and backoff over Http\Client (SRS 05 AIP-060, AIP-063; A-06-6).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Http\Client;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only path from a provider adapter to the network. Never throws; never sleeps longer than
 * MAX_SLEEP (a longer wait is returned as retry_after so the runner reschedules).
 */
final class Transport {

	public const ATTEMPTS        = 3;
	public const MAX_SLEEP       = 10;
	public const RETRY_AFTER_CAP = 60;
	public const BACKOFF_CAP     = 30;
	public const MAX_TIMEOUT     = 110;

	/**
	 * HTTP client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Sleeper: receives seconds (float).
	 *
	 * @var callable
	 */
	private $sleeper;

	/**
	 * Random jitter source: returns a float in [0, 1].
	 *
	 * @var callable
	 */
	private $random;

	/**
	 * Constructor.
	 *
	 * @param Client        $client  HTTP client.
	 * @param callable|null $sleeper Receives seconds; tests inject a spy.
	 * @param callable|null $random  Returns a float in [0, 1].
	 */
	public function __construct( Client $client, ?callable $sleeper = null, ?callable $random = null ) {
		$this->client  = $client;
		$this->sleeper = null === $sleeper ? array( self::class, 'sleep_seconds' ) : $sleeper;
		$this->random  = null === $random ? array( self::class, 'jitter' ) : $random;
	}

	/**
	 * Sends one request with retries.
	 *
	 * @param string        $provider Provider id (ConsentGate spelling).
	 * @param string        $method   HTTP method.
	 * @param string        $url      URL.
	 * @param array         $args     Request args (headers, body, timeout).
	 * @param array         $purpose  scopes, payload_level, allow_local (service and kind are forced).
	 * @param callable|null $classify fn( array $response, string $provider ): ?\WP_Error; default: 2xx ok, else Errors::from_http.
	 * @return array|\WP_Error array{status,headers,body} on success.
	 */
	public function send( string $provider, string $method, string $url, array $args, array $purpose, ?callable $classify = null ) {
		$purpose['kind']    = 'ai';
		$purpose['service'] = $provider;
		$args['timeout']    = min( self::MAX_TIMEOUT, max( 1, (int) ( $args['timeout'] ?? Client::DEFAULT_TIMEOUT ) ) );
		$classify           = null === $classify ? array( self::class, 'classify' ) : $classify;
		$transport_retries  = 0;
		$error              = null;

		for ( $attempt = 1; $attempt <= self::ATTEMPTS; $attempt++ ) {
			try {
				$response = $this->client->request( $method, $url, $args, $purpose );
				$error    = call_user_func( $classify, $response, $provider );
				if ( ! $error instanceof \WP_Error ) {
					return $response;
				}
			} catch ( \Throwable $e ) {
				$error = Errors::from_throwable( $e, $provider );
			}

			$code = $error->get_error_code();
			if ( ! Errors::is_retryable( $code ) || self::ATTEMPTS === $attempt ) {
				return $error;
			}
			if ( in_array( $code, array( Errors::TIMEOUT, Errors::NETWORK ), true ) ) {
				if ( $transport_retries >= 1 ) {
					return $error;
				}
				++$transport_retries;
			}
			$delay = $this->delay( $attempt, $error );
			if ( $delay > self::MAX_SLEEP ) {
				return $this->with_retry_after( $error, (int) ceil( $delay ) );
			}
			call_user_func( $this->sleeper, $delay );
		}
		return $error;
	}

	/**
	 * Default classification: 2xx is success, anything else goes through the generic status table.
	 *
	 * @param array  $response array{status,headers,body}.
	 * @param string $provider Provider id.
	 * @return \WP_Error|null
	 */
	public static function classify( array $response, string $provider ): ?\WP_Error {
		$status = (int) ( $response['status'] ?? 0 );
		if ( $status >= 200 && $status < 300 ) {
			return null;
		}
		return Errors::from_http( $status, (string) ( $response['body'] ?? '' ), (array) ( $response['headers'] ?? array() ), $provider );
	}

	/**
	 * Delay before the next attempt: Retry-After (capped at 60) or min( 30, 2^attempt + jitter ).
	 *
	 * @param int       $attempt Attempt just made (1-based).
	 * @param \WP_Error $error   Error.
	 * @return float Seconds.
	 */
	private function delay( int $attempt, \WP_Error $error ): float {
		$data = $error->get_error_data();
		$ra   = is_array( $data ) ? ( $data['retry_after'] ?? null ) : null;
		if ( null !== $ra ) {
			return (float) min( self::RETRY_AFTER_CAP, max( 0, (int) $ra ) );
		}
		$jitter = (float) call_user_func( $this->random );
		return (float) min( self::BACKOFF_CAP, ( 2 ** $attempt ) + max( 0.0, min( 1.0, $jitter ) ) );
	}

	/**
	 * Copy of an error with retry_after set.
	 *
	 * @param \WP_Error $error   Error.
	 * @param int       $seconds Seconds.
	 * @return \WP_Error
	 */
	private function with_retry_after( \WP_Error $error, int $seconds ): \WP_Error {
		$data                = $error->get_error_data();
		$data                = is_array( $data ) ? $data : array();
		$data['retry_after'] = $seconds;
		$data['retryable']   = true;
		return new \WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	/**
	 * Default sleeper (never above MAX_SLEEP).
	 *
	 * @param float $seconds Seconds.
	 * @return void
	 */
	public static function sleep_seconds( float $seconds ): void {
		usleep( (int) ( min( self::MAX_SLEEP, max( 0.0, $seconds ) ) * 1000000 ) );
	}

	/**
	 * Default jitter in [0, 1].
	 *
	 * @return float
	 */
	public static function jitter(): float {
		return random_int( 0, 1000 ) / 1000;
	}
}
