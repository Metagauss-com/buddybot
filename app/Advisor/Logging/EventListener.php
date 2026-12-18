<?php
/**
 * Logs WP-04 security and HTTP events (SRS 10 LOG-063, 08 section 8.1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Logging;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Support\ErrorCatalogue;
use BuddyBot\Advisor\Support\Redactor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two add_action calls; the logger is resolved lazily on the first event.
 */
final class EventListener {

	/**
	 * Hooks the listeners (every context; cheap, no query).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'dpwap_ai_security_event', array( self::class, 'on_security_event' ), 10, 2 );
		add_action( 'dpwap_ai_http_response', array( self::class, 'on_http_response' ), 10, 1 );
	}

	/**
	 * Security event: warning on channel security, code mapped through the catalogue.
	 *
	 * @param mixed $code    Event code.
	 * @param mixed $context Event context.
	 * @return void
	 */
	public static function on_security_event( $code, $context = array() ): void {
		$logger = self::logger();
		if ( null === $logger ) {
			return;
		}
		$ctx            = is_array( $context ) ? $context : array();
		$ctx['event']   = is_scalar( $code ) ? (string) $code : '';
		$ctx['channel'] = 'security';
		$ctx['code']    = ErrorCatalogue::for_code( $ctx['event'] );
		$logger->warning( 'Security event: {event}', $ctx );
	}

	/**
	 * HTTP response metadata: debug on channel provider/google; transport failure (status 0) at warning.
	 * No headers and no body ever reach the log (LOG-063).
	 *
	 * @param mixed $event Event array (service, status, ms, url).
	 * @return void
	 */
	public static function on_http_response( $event ): void {
		$logger = self::logger();
		if ( null === $logger || ! is_array( $event ) ) {
			return;
		}
		$service = isset( $event['service'] ) ? (string) $event['service'] : '';
		$status  = isset( $event['status'] ) ? (int) $event['status'] : 0;
		$ctx     = array(
			'channel'     => 0 === strpos( $service, 'google_' ) ? 'google' : 'provider',
			'service'     => $service,
			'http_status' => $status,
			'duration_ms' => isset( $event['ms'] ) ? (int) $event['ms'] : 0,
			'url'         => Redactor::strip_query( isset( $event['url'] ) ? (string) $event['url'] : '' ),
		);
		if ( 0 === $status ) {
			$ctx['code'] = 'AI-AIP-011';
			$logger->warning( 'HTTP request to {service} failed', $ctx );
			return;
		}
		$logger->debug( 'HTTP {http_status} from {service} in {duration_ms} ms', $ctx );
	}

	/**
	 * Container logger, or null.
	 *
	 * @return \BuddyBot\Advisor\Contracts\Logger|null
	 */
	private static function logger(): ?\BuddyBot\Advisor\Contracts\Logger {
		try {
			$c = Bootstrap::container();
			if ( null === $c || ! $c->has( 'logger' ) ) {
				return null;
			}
			$logger = $c->get( 'logger' );
			return $logger instanceof \BuddyBot\Advisor\Contracts\Logger ? $logger : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
