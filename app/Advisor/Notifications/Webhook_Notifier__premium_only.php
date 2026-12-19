<?php
/**
 * Webhook notifier: posts a new notice to an admin-set HTTPS address (SRS 10, SRS 11 LIC-037; WP-20b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Http\Http_Error;
use BuddyBot\Advisor\Premium\Premium_Loader;
use BuddyBot\Advisor\Support\Redactor;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends `{type, level, title, link}` of each new notice as JSON (Slack incoming webhooks get their
 * `{text}` shape). No post text, no body, no prompt, no key: the title is catalogue text or a cleaned
 * one-liner and the link must stay on this site. HTTPS only, through the module HTTP client (the only
 * network path), one attempt, a short timeout. Any 4xx or 5xx or transport error is logged as a
 * warning (AI-NTF-003) and dropped: no retry, so a broken address can never cause a request storm.
 */
final class Webhook_Notifier {

	public const SETTING   = 'notify.webhook_url';
	public const TIMEOUT   = 8;
	public const TITLE_MAX = 120;

	/**
	 * HTTP client.
	 *
	 * @var Client
	 */
	private Client $http;

	/**
	 * Logger (warning method) or null.
	 *
	 * @var object|null
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param Client      $http   Module HTTP client.
	 * @param object|null $logger Logger.
	 */
	public function __construct( Client $http, $logger = null ) {
		$this->http   = $http;
		$this->logger = $logger;
	}

	/**
	 * `bbai_notice_created` listener.
	 *
	 * @param mixed $notice Notice row.
	 * @return void
	 */
	public static function on_notice( $notice ): void {
		if ( ! is_array( $notice ) ) {
			return;
		}
		$service = Premium_Loader::service( 'webhook_notifications' );
		if ( $service instanceof self ) {
			$service->send( $notice );
		}
	}

	/**
	 * Container-built notifier.
	 *
	 * @return self|null
	 */
	public static function make(): ?self {
		$c = Bootstrap::container();
		return null === $c ? null : new self( $c->get( 'http' ), $c->get( 'logger' ) );
	}

	/**
	 * The stored address, or '' when none is set or it is not HTTPS.
	 *
	 * @return string
	 */
	public static function url(): string {
		$c     = Bootstrap::container();
		$store = null !== $c && $c->has( 'secrets' ) ? $c->get( 'secrets' ) : new Secret_Store();
		$store->adopt_legacy( 'notify:webhook', self::SETTING );
		$url = trim( (string) $store->get( 'notify:webhook' ) );
		if ( '' === $url || 0 !== stripos( $url, 'https://' ) ) {
			return '';
		}
		Redactor::add_secret( $url ); // Never in a log line.
		return $url;
	}

	/**
	 * The closed payload of a notice: four fields, nothing else.
	 *
	 * @param array $notice Notice row.
	 * @return array{type:string,level:string,title:string,link:string}
	 */
	public static function payload( array $notice ): array {
		$title = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $notice['title'] ?? '' ) ) ) );
		$title = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( array( '#https?://\S+#i', Mailer::DENY[0] ), '', $title ) ) );
		$title = function_exists( 'mb_substr' ) ? mb_substr( $title, 0, self::TITLE_MAX ) : substr( $title, 0, self::TITLE_MAX );
		$link  = (string) ( $notice['link'] ?? '' );
		return array(
			'type'  => sanitize_key( (string) ( $notice['type'] ?? '' ) ),
			'level' => sanitize_key( (string) ( $notice['level'] ?? 'info' ) ),
			'title' => $title,
			'link'  => 0 === strpos( $link, admin_url() ) || 0 === strpos( $link, home_url( '/' ) ) ? $link : '',
		);
	}

	/**
	 * The request body for an address: Slack incoming webhooks take `{text}`, everything else the payload.
	 *
	 * @param string $url     Address.
	 * @param array  $payload Closed payload.
	 * @return array
	 */
	public static function body( string $url, array $payload ): array {
		return 'hooks.slack.com' === strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ? array( 'text' => self::slack_text( $payload ) ) : $payload;
	}

	/**
	 * Sends one notice.
	 *
	 * @param array $notice Notice row.
	 * @return bool Delivered (2xx).
	 */
	public function send( array $notice ): bool {
		$url = self::url();
		if ( '' === $url ) {
			return false;
		}
		$body = self::body( $url, self::payload( $notice ) );
		try {
			$res = $this->http->request(
				'POST',
				$url,
				array(
					'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
					'body'    => (string) wp_json_encode( $body ),
					'timeout' => self::TIMEOUT,
				),
				array(
					'service' => 'webhook',
					'kind'    => 'webhook',
				)
			);
		} catch ( \Throwable $e ) {
			$this->warn( $e instanceof Http_Error ? $e->error_code : 'error', 0 );
			return false;
		}
		if ( $res['status'] < 200 || $res['status'] > 299 ) {
			$this->warn( 'http_status', (int) $res['status'] );
			return false;
		}
		return true;
	}

	/**
	 * Slack text: bold title and the link.
	 *
	 * @param array $p Payload.
	 * @return string
	 */
	private static function slack_text( array $p ): string {
		$text = '*' . str_replace( array( '*', '<', '>', '&' ), '', $p['title'] ) . '*';
		return '' === $p['link'] ? $text : $text . "\n" . $p['link'];
	}

	/**
	 * One warning, no address, no body.
	 *
	 * @param string $code   Short reason.
	 * @param int    $status HTTP status (0 = none).
	 * @return void
	 */
	private function warn( string $code, int $status ): void {
		if ( is_object( $this->logger ) && method_exists( $this->logger, 'warning' ) ) {
			$this->logger->warning(
				'A webhook message couldn\'t be delivered.',
				array(
					'channel' => 'notifications',
					'code'    => 'AI-NTF-003',
					'reason'  => sanitize_key( $code ),
					'status'  => $status,
				)
			);
		}
	}
}
