<?php
/**
 * Digest email per recipient (SRS 10 NTF-102..105; WP-17f).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications\Email;

use BuddyBot\Advisor\Notifications\Mailer;
use BuddyBot\Advisor\Notifications\Types;
use BuddyBot\Advisor\Storage\Repository\NoticeRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Content: new suggestions since the user's last digest (top 5 by priority + "and N more"),
 * suggestions pending more than 7 days, open manual tasks (up to 3 titles), digest-class notices
 * not yet emailed, and critical mails held back by the caps. Titles are the only model text
 * (tags stripped, one line, <= 90 chars); rows the user cannot read are left out. Returns null
 * when nothing is new and nothing old is pending ("no news = no mail").
 */
final class DigestBuilder {

	public const TOP         = 5;
	public const TASKS       = 3;
	public const UPDATES     = 5;
	public const TITLE_MAX   = 90;
	public const PENDING_AGE = 7;
	public const SCAN        = 200;
	public const WAITING     = array( 'proposed', 'needs_input' );

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $suggestions;

	/**
	 * Notices.
	 *
	 * @var NoticeRepository
	 */
	private NoticeRepository $notices;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository $suggestions Suggestions.
	 * @param NoticeRepository     $notices     Notices.
	 */
	public function __construct( SuggestionRepository $suggestions, NoticeRepository $notices ) {
		$this->suggestions = $suggestions;
		$this->notices     = $notices;
	}

	/**
	 * Builds the digest or null.
	 *
	 * @param \WP_User $user   Recipient.
	 * @param int      $since  Unix time of the user's last digest (0 = none: last 7 days).
	 * @param int      $folded Critical mails held back since the last digest.
	 * @return array{subject:string,body:string,notice_ids:int[]}|null
	 */
	public function build( \WP_User $user, int $since, int $folded = 0 ): ?array {
		$now       = Clock::now();
		$since     = $since > 0 ? $since : $now - self::PENDING_AGE * DAY_IN_SECONDS;
		$since_gmt = gmdate( 'Y-m-d H:i:s', $since );
		$old_gmt   = gmdate( 'Y-m-d H:i:s', $now - self::PENDING_AGE * DAY_IN_SECONDS );
		$new       = array();
		$old       = 0;
		foreach ( $this->suggestions->search( array( 'status' => self::WAITING ), 'priority', 'DESC', self::SCAN, 0 ) as $r ) {
			if ( 'manual_task' === (string) $r['type'] || ! self::can_read( $user, $r ) ) {
				continue;
			}
			$created = (string) $r['created_gmt'];
			if ( $created > $since_gmt ) {
				$new[] = $r;
			} elseif ( $created < $old_gmt ) {
				++$old;
			}
		}
		$tasks = array();
		$ntask = 0;
		$tnew  = 0;
		foreach ( $this->suggestions->search(
			array(
				'status' => SuggestionRepository::OPEN_STATUSES,
				'type'   => array( 'manual_task' ),
			),
			'priority',
			'DESC',
			self::SCAN,
			0
		) as $r ) {
			if ( ! self::can_read( $user, $r ) ) {
				continue;
			}
			++$ntask;
			if ( (string) $r['created_gmt'] > $since_gmt ) {
				++$tnew;
			}
			if ( count( $tasks ) < self::TASKS ) {
				$tasks[] = self::title( (string) $r['title'] );
			}
		}
		$updates = array();
		$ids     = array();
		foreach ( $this->notices->digest_unsent( self::digest_types(), (int) $user->ID ) as $n ) {
			$ids[] = (int) $n['id'];
			if ( count( $updates ) < self::UPDATES ) {
				$updates[] = self::title( (string) $n['title'] );
			}
		}
		$news = count( $new ) + $tnew + count( $ids ) + $folded;
		if ( 0 === $news && 0 === $old ) {
			return null;
		}
		$items = array();
		foreach ( array_slice( $new, 0, self::TOP ) as $r ) {
			$items[] = array( self::title( (string) $r['title'] ), self::type_label( (string) $r['type'] ) );
		}
		if ( $folded > 0 ) {
			/* translators: %d: number of alerts that were not emailed one by one. */
			$updates[] = sprintf( _n( '%d alert was held back to avoid too many emails', '%d alerts were held back to avoid too many emails', $folded, 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $folded );
		}
		list( $subject, $body ) = Mailer::render(
			'digest',
			Mailer::base_tokens( $user ) + array(
				'n_new'         => count( $new ),
				'items'         => $items,
				'n_more'        => max( 0, count( $new ) - self::TOP ),
				'review_url'    => admin_url( 'admin.php?page=bbai' ),
				'n_pending_old' => $old,
				'ttl_days'      => (int) apply_filters( 'bbai_suggestion_ttl_days', 45 ),
				'n_tasks'       => $ntask,
				'tasks'         => $tasks,
				'n_updates'     => count( $updates ),
				'updates'       => $updates,
			)
		);
		return array(
			'subject'    => $subject,
			'body'       => $body,
			'notice_ids' => $ids,
		);
	}

	/**
	 * Digest-class notice types except manual_task (its tasks are listed from suggestions).
	 *
	 * @return string[]
	 */
	public static function digest_types(): array {
		$out = array();
		foreach ( array_keys( Types::CATALOGUE ) as $type ) {
			if ( 'manual_task' !== $type && Types::EMAIL_DIGEST === Types::email_class( $type ) ) {
				$out[] = $type;
			}
		}
		return $out;
	}

	/**
	 * Suggestion title for email: tags stripped, one line, <= 90 chars.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function title( string $title ): string {
		$t = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $title ) ) );
		$t = (string) preg_replace( '#https?://\S+#i', '', $t );
		$t = (string) preg_replace( '/(sk-|AIza|ya29\.|Bearer\s)\S*/', '', $t );
		foreach ( Mailer::DENY as $re ) {
			$t = (string) preg_replace( $re, '', $t );
		}
		$t = trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $t ) : strlen( $t ) ) > self::TITLE_MAX ) {
			$t = rtrim( function_exists( 'mb_substr' ) ? mb_substr( $t, 0, self::TITLE_MAX - 3 ) : substr( $t, 0, self::TITLE_MAX - 3 ) ) . '...';
		}
		return $t;
	}

	/**
	 * Translated suggestion type label.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function type_label( string $type ): string {
		switch ( $type ) {
			case 'new_post':
				return __( 'new post', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'merge_redirect':
				return __( 'merge', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
			case 'media_alt':
				return __( 'image text', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		return __( 'post update', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
	}

	/**
	 * The recipient may read the suggestion's post (posts it cannot read stay out).
	 *
	 * @param \WP_User $user User.
	 * @param array    $row  Suggestion summary row.
	 * @return bool
	 */
	private static function can_read( \WP_User $user, array $row ): bool {
		$pid = (int) ( $row['post_id'] ?? 0 );
		return $pid <= 0 || user_can( $user, 'read_post', $pid );
	}
}
