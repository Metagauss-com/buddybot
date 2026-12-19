<?php
/**
 * Critical emails on raise of a critical-class notice (SRS 10 NTF-102, NTF-104, NTF-120; WP-17f).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications\Email;

use BuddyBot\Advisor\Notifications\Mailer;
use BuddyBot\Advisor\Notifications\Types;
use BuddyBot\Advisor\Storage\Repository\NoticeRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\ErrorCatalogue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Listener of `bbai_notice_critical( $notice, $is_new )`. Per recipient (critical pref on): one mail
 * per dedupe key per 7 days; at most 3 critical mails per 24 h and per rolling 7 days; a mail over
 * a cap is folded into the next digest and logged info AI-NTF-002. Resolving sends nothing.
 */
final class CriticalMailer {

	public const KEY_COOLDOWN = 7 * DAY_IN_SECONDS;
	public const MAX_PER_DAY  = 3;
	public const MAX_PER_WEEK = 3;

	/**
	 * Recipients.
	 *
	 * @var Recipients
	 */
	private Recipients $recipients;

	/**
	 * Mailer.
	 *
	 * @var Mailer
	 */
	private Mailer $mailer;

	/**
	 * Notices.
	 *
	 * @var NoticeRepository
	 */
	private NoticeRepository $notices;

	/**
	 * Logger.
	 *
	 * @var object|null
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param Recipients       $recipients Recipients.
	 * @param Mailer           $mailer     Mailer.
	 * @param NoticeRepository $notices    Notices.
	 * @param object|null      $logger     Logger.
	 */
	public function __construct( Recipients $recipients, Mailer $mailer, NoticeRepository $notices, $logger = null ) {
		$this->recipients = $recipients;
		$this->mailer     = $mailer;
		$this->notices    = $notices;
		$this->logger     = $logger;
	}

	/**
	 * Handles one raise. Returns the number of mails sent.
	 *
	 * @param array $notice Stored notice row.
	 * @return int
	 */
	public function handle( array $notice ): int {
		$type = (string) ( $notice['type'] ?? '' );
		$key  = (string) ( $notice['dedupe_key'] ?? '' );
		if ( Types::EMAIL_CRITICAL !== Types::email_class( $type ) || '' === $key || ! Mailer::enabled() || Mailer::muted() ) {
			return 0;
		}
		$now  = Clock::now();
		$sent = 0;
		foreach ( $this->recipients->ids() as $uid ) {
			if ( 0 !== (int) ( $notice['user_id'] ?? 0 ) && (int) $notice['user_id'] !== $uid ) {
				continue;
			}
			if ( ! $this->recipients->prefs( $uid )['critical'] ) {
				continue;
			}
			$st = $this->recipients->state( $uid );
			if ( isset( $st['keys'][ $key ] ) && $now - (int) $st['keys'][ $key ] < self::KEY_COOLDOWN ) {
				continue;
			}
			$st['keys'][ $key ] = $now;
			if ( Recipients::within( $st['crit'], DAY_IN_SECONDS ) >= self::MAX_PER_DAY || Recipients::within( $st['crit'], 7 * DAY_IN_SECONDS ) >= self::MAX_PER_WEEK ) {
				++$st['folded'];
				$this->recipients->save_state( $uid, $st );
				$this->log_fold( $uid, 'critical' );
				continue;
			}
			$user = get_userdata( $uid );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			list( $subject, $body ) = Mailer::render( 'critical', Mailer::base_tokens( $user ) + self::tokens( $notice ) );
			if ( $this->mailer->send( $user, 'critical', $subject, $body ) ) {
				$st['crit'][] = $now;
				++$sent;
			} else {
				unset( $st['keys'][ $key ] ); // Not mailed: the next raise may try again (no loop here).
			}
			$this->recipients->save_state( $uid, $st );
		}
		if ( $sent > 0 ) {
			$this->notices->mark_emailed( array( (int) $notice['id'] ), Clock::now_gmt() );
		}
		return $sent;
	}

	/**
	 * Body tokens: catalogue admin_message / fix_action when the row has a code without
	 * placeholders, else the notice type's catalogue text; admin URLs only.
	 *
	 * @param array $notice Notice row.
	 * @return array
	 */
	public static function tokens( array $notice ): array {
		$type                 = (string) ( $notice['type'] ?? '' );
		$payload              = $notice['payload'] ?? array();
		$payload              = is_string( $payload ) ? json_decode( $payload, true ) : $payload;
		list( $title, $text ) = Types::text( $type, is_array( $payload ) ? (int) ( $payload['count'] ?? 0 ) : 0 );
		$message              = $text;
		$fix                  = __( 'Open BuddyBot and follow the steps there.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		$code                 = (string) ( $notice['code'] ?? '' );
		if ( '' !== $code ) {
			$e = ErrorCatalogue::get( $code );
			if ( $code === $e['code'] && false === strpos( $e['admin_message'] . $e['fix_action'], '{' ) && '' !== $e['admin_message'] ) {
				$message = $e['admin_message'];
				$fix     = '' !== $e['fix_action'] ? $e['fix_action'] : $fix;
			}
		}
		$link = (string) ( $notice['link'] ?? '' );
		return array(
			'short_problem' => $title,
			'admin_message' => $message,
			'fix_action'    => $fix,
			'fix_url'       => 0 === strpos( $link, admin_url() ) ? $link : admin_url( 'admin.php?page=bbai' ),
			'log_url'       => admin_url( 'admin.php?page=bbai&tab=logs' ),
		);
	}

	/**
	 * Info AI-NTF-002 (cap reached, folded into the next digest).
	 *
	 * @param int    $uid  Recipient.
	 * @param string $kind Kind.
	 * @return void
	 */
	private function log_fold( int $uid, string $kind ): void {
		if ( is_object( $this->logger ) && method_exists( $this->logger, 'info' ) ) {
			$this->logger->info(
				'Some emails were combined to avoid sending too many.',
				array(
					'channel' => 'email',
					'code'    => 'AI-NTF-002',
					'kind'    => $kind,
					'user_id' => $uid,
				)
			);
		}
	}
}
