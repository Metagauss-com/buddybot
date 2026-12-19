<?php
/**
 * The module's only wp_mail caller (SRS 10 NTF-100, NTF-107..109; WP-17f).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends one plain-text (or optional HTML) mail to one user. Switches: constant `BBAI_NO_EMAIL`,
 * filter `bbai_email_enabled`; filters `bbai_email_subject` / `bbai_email_body`. The content type
 * filter is added and removed inside the call. A guard refuses bodies that look like post text,
 * prompts or keys. Failures: warning AI-NTF-001; after 3 in a row email is muted 7 days and one
 * health notice is raised. No retry happens here (the digest tick retries once).
 */
final class Mailer {

	public const MAX_FAILURES = 3;
	public const MUTE_DAYS    = 7;
	public const RUN_MAX      = 300;
	public const DENY         = array(
		'/(sk-[A-Za-z0-9_-]{8,}|AIza[0-9A-Za-z_-]{10,}|-----BEGIN[^-]*-----|ya29\.[0-9A-Za-z_-]+|Bearer\s+\S+)/',
		'/<\s*(script|img|iframe|style)\b/i',
		'/<\/?(system|user|assistant|instructions?)>|\b(SYSTEM|INSTRUCTION|META_DESCRIPTION|POST_CONTENT|PROMPT)\s*:|ignore (all |the )?(previous|above) instructions/i',
		'/(bit\.ly|utm[_][a-z]+=|tinyurl\.)/i',
	);

	/**
	 * Logger (Logging\Logger or a double with warning/info).
	 *
	 * @var object|null
	 */
	private $logger;

	/**
	 * Last error code seen by wp_mail_failed during a send.
	 *
	 * @var string
	 */
	private string $failed = '';

	/**
	 * Constructor.
	 *
	 * @param object|null $logger Logger.
	 */
	public function __construct( $logger = null ) {
		$this->logger = $logger;
	}

	/**
	 * Whether any mail may be sent (constant and filter).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		if ( defined( 'BBAI_NO_EMAIL' ) && constant( 'BBAI_NO_EMAIL' ) ) {
			return false;
		}
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time: no BuddyBot email once the module is off (WP-21d, F-04).
			return false;
		}
		return (bool) apply_filters( 'bbai_email_enabled', true );
	}

	/**
	 * Muted after repeated failures (NTF-107)?
	 *
	 * @return bool
	 */
	public static function muted(): bool {
		return (int) get_option( Options::EMAIL_MUTED_UNTIL, 0 ) > Clock::now();
	}

	/**
	 * Sends one mail. `$kind` is digest|critical|test (passed to the filters).
	 *
	 * @param \WP_User $user        Recipient.
	 * @param string   $kind        Kind.
	 * @param string   $subject     Subject (plain).
	 * @param string   $body        Body (plain text).
	 * @param bool     $ignore_mute Test email ignores the mute (a manual check after fixing SMTP).
	 * @return bool Sent.
	 */
	public function send( \WP_User $user, string $kind, string $subject, string $body, bool $ignore_mute = false ): bool {
		if ( ! self::enabled() || '' === (string) $user->user_email ) {
			return false;
		}
		if ( self::muted() && ! $ignore_mute ) {
			return false;
		}
		$subject = (string) apply_filters( 'bbai_email_subject', $subject, $kind, (int) $user->ID );
		$body    = (string) apply_filters( 'bbai_email_body', $body, $kind, (int) $user->ID );
		$subject = trim( (string) preg_replace( '/[\r\n]+/', ' ', $subject ) );
		if ( ! self::assert_safe( $body ) || ! self::assert_safe( $subject ) ) {
			$this->log( 'warning', 'Email refused by the content guard.', array( 'kind' => $kind ) );
			return false;
		}
		$html         = (bool) Settings::get( Options::SET_EMAIL_HTML, false );
		$type         = static function () use ( $html ) {
			return $html ? 'text/html' : 'text/plain';
		};
		$this->failed = '';
		$listen       = array( $this, 'on_failed' );
		add_filter( 'wp_mail_content_type', $type, 999 );
		add_action( 'wp_mail_failed', $listen );
		try {
			$ok = (bool) wp_mail( (string) $user->user_email, $subject, $html ? self::to_html( $body ) : $body );
		} finally {
			remove_filter( 'wp_mail_content_type', $type, 999 );
			remove_action( 'wp_mail_failed', $listen );
		}
		if ( $ok && '' === $this->failed ) {
			delete_option( Options::EMAIL_FAILURES );
			if ( $ignore_mute ) {
				delete_option( Options::EMAIL_MUTED_UNTIL );
			}
			return true;
		}
		$this->failure( '' !== $this->failed ? $this->failed : 'wp_mail_false', $kind );
		return false;
	}

	/**
	 * Renders a template of app/Advisor/Templates (digest|critical|test) -> [subject, body].
	 *
	 * @param string $name   Template name.
	 * @param array  $tokens Named tokens.
	 * @return array{0:string,1:string}
	 */
	public static function render( string $name, array $tokens ): array {
		$file = dirname( __DIR__ ) . '/Templates/' . sanitize_key( $name ) . '.txt.php';
		$fn   = is_readable( $file ) ? require $file : null;
		return is_callable( $fn ) ? $fn( $tokens ) : array( '', '' );
	}

	/**
	 * Common tokens: site (decoded, subject), site_name, settings_url, notifications_url, first_name.
	 *
	 * @param \WP_User $user Recipient.
	 * @return array
	 */
	public static function base_tokens( \WP_User $user ): array {
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$first = trim( (string) $user->first_name );
		return array(
			'site'              => $site,
			'site_name'         => $site,
			'first_name'        => '' !== $first ? $first : (string) $user->display_name,
			'settings_url'      => self::settings_url(),
			'notifications_url' => admin_url( 'admin.php?page=bbai&tab=notifications' ),
		);
	}

	/**
	 * Stable opt-out URL (NTF-106): Settings > Notifications of the `bbai` admin page (WP-18).
	 *
	 * @return string
	 */
	public static function settings_url(): string {
		return admin_url( 'admin.php?page=bbai&tab=settings&section=notifications' );
	}

	/**
	 * `wp_mail_failed` listener (only while a send is in progress).
	 *
	 * @param mixed $error WP_Error.
	 * @return void
	 */
	public function on_failed( $error ): void {
		$this->failed = $error instanceof \WP_Error ? sanitize_key( (string) $error->get_error_code() ) : 'wp_mail_failed';
		if ( '' === $this->failed ) {
			$this->failed = 'wp_mail_failed';
		}
	}

	/**
	 * Content guard: false when the text holds a key, markup, a prompt marker, a tracking/short link,
	 * an off-site URL or a run of more than 300 characters without a line break (post text).
	 *
	 * @param string $text Subject or body.
	 * @return bool
	 */
	public static function assert_safe( string $text ): bool {
		foreach ( self::DENY as $re ) {
			if ( preg_match( $re, $text ) ) {
				return false;
			}
		}
		if ( preg_match( '/[^\n]{' . ( self::RUN_MAX + 1 ) . ',}/u', $text ) ) {
			return false;
		}
		$admin = admin_url();
		if ( preg_match_all( '#https?://\S+#i', $text, $m ) ) {
			foreach ( $m[0] as $url ) {
				if ( 0 !== strpos( $url, $admin ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * HTML alternative (NTF-108): escaped lines, system fonts, inline styles, links with visible URLs, no images.
	 *
	 * @param string $text Plain body.
	 * @return string
	 */
	public static function to_html( string $text ): string {
		$lines = array();
		foreach ( explode( "\n", $text ) as $line ) {
			$safe    = esc_html( $line );
			$safe    = (string) preg_replace_callback(
				'#https?://[^\s<]+#i',
				static function ( $m ) {
					return '<a href="' . esc_url( html_entity_decode( $m[0], ENT_QUOTES ) ) . '" style="color:#1d4ed8;">' . $m[0] . '</a>';
				},
				$safe
			);
			$lines[] = '' === $safe ? '<br>' : '<p style="margin:0 0 8px;">' . $safe . '</p>';
		}
		return '<div style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.5;color:#1f2937;">' . implode( '', $lines ) . '</div>';
	}

	/**
	 * Failure bookkeeping (NTF-107): log, count, mute + one health notice at 3 in a row.
	 *
	 * @param string $code Error code (no message: provider errors stay out).
	 * @param string $kind Kind.
	 * @return void
	 */
	private function failure( string $code, string $kind ): void {
		$n = (int) get_option( Options::EMAIL_FAILURES, 0 ) + 1;
		$this->log(
			'warning',
			'An email could not be sent from this site.',
			array(
				'code'  => 'AI-NTF-001',
				'kind'  => $kind,
				'error' => $code,
				'count' => $n,
			)
		);
		if ( $n < self::MAX_FAILURES ) {
			update_option( Options::EMAIL_FAILURES, $n, false );
			return;
		}
		delete_option( Options::EMAIL_FAILURES );
		update_option( Options::EMAIL_MUTED_UNTIL, Clock::now() + self::MUTE_DAYS * DAY_IN_SECONDS, false );
		$c   = Bootstrap::container();
		$svc = null === $c ? null : $c->get( 'notifications' );
		if ( $svc instanceof NoticeService ) {
			$svc->raise(
				'health_issue',
				'health:email',
				array(
					'title' => __( 'Emails aren\'t leaving this site', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'body'  => __( 'Three emails in a row couldn\'t be sent, so BuddyBot paused email for 7 days. Check your site\'s email setup, then send a test email.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'link'  => admin_url( 'admin.php?page=bbai' ),
				)
			);
		}
	}

	/**
	 * Log through the module logger when present.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	private function log( string $level, string $message, array $context ): void {
		if ( is_object( $this->logger ) && method_exists( $this->logger, $level ) ) {
			$context['channel'] = 'email';
			$this->logger->{$level}( $message, $context );
		}
	}
}
