<?php
/**
 * The module's only outbound HTTP path (SRS 12 NFR-011, NFR-020, NFR-026; SRS 05 AIP-081).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Http;

use BuddyBot\Advisor\Support\Redactor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps the WordPress HTTP API behind the consent gate, URL checks, a tools guard and forced safe args.
 * No caching and no retries here (SRS 05 owns retry policy).
 */
final class Client {

	public const MAX_RESPONSE_BYTES = 4194304;
	public const DEFAULT_TIMEOUT    = 30;
	public const MAX_TIMEOUT        = 120;
	public const METHODS            = array( 'GET', 'POST', 'PUT', 'DELETE' );
	public const LOCAL_HOSTS        = array( 'localhost', '127.0.0.1', '::1' );
	public const FORBIDDEN_KEYS     = array( 'tools', 'tool_choice', 'functions', 'function_call', 'web_search', 'web_search_options', 'plugins', 'retrieval', 'file_search' );

	/**
	 * Redactor for error messages.
	 *
	 * @var Redactor
	 */
	private Redactor $redactor;

	/**
	 * Transport override.
	 *
	 * @internal tests only; production never passes it.
	 * @var callable|null
	 */
	private $transport;

	/**
	 * Constructor.
	 *
	 * @param Redactor|null $redactor  Redactor.
	 * @param callable|null $transport Test-only transport with the wp_remote_request signature.
	 */
	public function __construct( ?Redactor $redactor = null, ?callable $transport = null ) {
		$this->redactor  = null === $redactor ? new Redactor() : $redactor;
		$this->transport = $transport;
	}

	/**
	 * Sends one request. Every check throws before any network call.
	 *
	 * @param string $method  GET, POST, PUT or DELETE.
	 * @param string $url     URL.
	 * @param array  $args    wp_remote_request args (headers, body, timeout).
	 * @param array  $purpose service, scopes, payload_level, kind (ai|google|test|webhook), allow_local.
	 * @return array{status:int,headers:array,body:string} Also lets ConsentRequired from the gate through.
	 * @throws Http_Error On a refused request or transport failure.
	 */
	public function request( string $method, string $url, array $args, array $purpose ): array {
		if ( 'webhook' === ( $purpose['kind'] ?? '' ) ) {
			ConsentGate::assert_enabled(); // WP-20b: the admin's own webhook address; the payload holds no site content.
		} else {
			ConsentGate::assert( (string) ( $purpose['service'] ?? '' ), (array) ( $purpose['scopes'] ?? array() ), (string) ( $purpose['payload_level'] ?? '' ) );
		}

		if ( ! in_array( $method, self::METHODS, true ) ) {
			throw new Http_Error( 'bad_method' );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			throw new Http_Error( 'bad_url' );
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( trim( $parts['host'], '[]' ) );
		$local  = ! empty( $purpose['allow_local'] ) && in_array( $host, self::LOCAL_HOSTS, true ) && in_array( $scheme, array( 'http', 'https' ), true );
		if ( ! $local && ( 'https' !== $scheme || ! wp_http_validate_url( $url ) ) ) {
			throw new Http_Error( 'insecure_url' );
		}

		if ( 'ai' === ( $purpose['kind'] ?? '' ) && self::has_forbidden_tools( $args['body'] ?? null ) ) {
			throw new Http_Error( 'forbidden_tools' );
		}

		$args['method']              = $method;
		$args['redirection']         = 0;
		$args['reject_unsafe_urls']  = ! $local;
		$args['limit_response_size'] = self::MAX_RESPONSE_BYTES;
		$args['user-agent']          = self::user_agent();
		$args['sslverify']           = true;
		$args['timeout']             = min( max( 1, (int) ( $args['timeout'] ?? self::DEFAULT_TIMEOUT ) ), self::MAX_TIMEOUT );
		unset( $args['stream'], $args['filename'] );

		$start = microtime( true );
		if ( null === $this->transport ) {
			$response = wp_remote_request( $url, $args );
		} else {
			$response = call_user_func( $this->transport, $url, $args );
		}
		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			$this->event( $purpose, 0, $ms, $url );
			$message = (string) preg_replace_callback(
				'#https?://[^\s"\'<>]+#i',
				static function ( $m ) {
					return Redactor::strip_query( $m[0] );
				},
				$response->get_error_message()
			);
			throw new Http_Error( 'transport', 0, esc_html( $this->redactor->redact_string( $message ) ) );
		}

		$status  = (int) ( $response['response']['code'] ?? 0 );
		$headers = $response['headers'] ?? array();
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}
		$this->event( $purpose, $status, $ms, $url );
		return array(
			'status'  => $status,
			'headers' => is_array( $headers ) ? $headers : array(),
			'body'    => (string) ( $response['body'] ?? '' ),
		);
	}

	/**
	 * User agent (NFR-011).
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return 'BuddyBot/' . ( defined( 'BBAI_VERSION' ) ? BBAI_VERSION : '0' );
	}

	/**
	 * NFR-026: whether an AI body asks for tools, browsing or retrieval (top-level keys only).
	 *
	 * @param mixed $body Array or JSON string body.
	 * @return bool
	 */
	public static function has_forbidden_tools( $body ): bool {
		if ( is_string( $body ) ) {
			$body = json_decode( $body, true );
		}
		if ( ! is_array( $body ) ) {
			return false;
		}
		foreach ( array_keys( $body ) as $key ) {
			$key = strtolower( (string) $key );
			if ( in_array( $key, self::FORBIDDEN_KEYS, true ) || false !== strpos( $key, 'browse' ) || false !== strpos( $key, 'fetch' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fires the response event (no headers, no body, no query string; LOG-063).
	 *
	 * @param array  $purpose Purpose.
	 * @param int    $status  Status.
	 * @param int    $ms      Duration.
	 * @param string $url     URL.
	 * @return void
	 */
	private function event( array $purpose, int $status, int $ms, string $url ): void {
		do_action(
			'bbai_http_response',
			array(
				'service' => (string) ( $purpose['service'] ?? '' ),
				'status'  => $status,
				'ms'      => $ms,
				'url'     => Redactor::strip_query( $url ),
			)
		);
	}
}
