<?php
/**
 * Closed notice type catalogue (SRS 10 NTF-002, NTF-003, NTF-041; WP-17e).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One row per type: default level, email class (digest|critical|none, read by WP-17f), dedupe key
 * prefix, allowed action ids (max 3 per notice) and the "Only you can do these" group flag.
 * An unknown type is refused by NoticeService::raise().
 */
final class Types {

	public const EMAIL_DIGEST   = 'digest';
	public const EMAIL_CRITICAL = 'critical';
	public const EMAIL_NONE     = 'none';

	/**
	 * Type => [level, email class, dedupe prefix, allowed actions, needs_you].
	 */
	public const CATALOGUE = array(
		'review_ready'       => array( 'info', self::EMAIL_DIGEST, 'review_ready', array( 'review' ), false ),
		'review_pending'     => array( 'info', self::EMAIL_DIGEST, 'review_pending', array( 'open_queue' ), false ),
		'manual_task'        => array( 'info', self::EMAIL_DIGEST, 'manual_task', array( 'mark_done', 'show_steps', 'dismiss' ), true ),
		'run_completed'      => array( 'success', self::EMAIL_NONE, 'run_completed', array( 'view_run' ), false ),
		'run_failed'         => array( 'error', self::EMAIL_CRITICAL, 'run_failed', array( 'see_log', 'retry_failed' ), false ),
		'budget_warning'     => array( 'warning', self::EMAIL_CRITICAL, 'budget_warning', array( 'review_budget' ), false ),
		'budget_paused'      => array( 'error', self::EMAIL_CRITICAL, 'budget_paused', array( 'raise_cap', 'resume' ), true ),
		'connection_problem' => array( 'error', self::EMAIL_CRITICAL, 'conn', array( 'reconnect' ), true ),
		'ai_key_invalid'     => array( 'error', self::EMAIL_CRITICAL, 'aikey', array( 'fix_ai' ), true ),
		'throttle_info'      => array( 'info', self::EMAIL_NONE, 'throttle', array( 'plan_limits' ), false ),
		'stale_suggestions'  => array( 'warning', self::EMAIL_DIGEST, 'stale', array( 'regenerate' ), false ),
		'health_issue'       => array( 'warning', self::EMAIL_DIGEST, 'health', array( 'open_health' ), false ),
		'trial_ending'       => array( 'info', self::EMAIL_NONE, 'trial', array( 'compare_plans' ), false ),
		'update_notes'       => array( 'info', self::EMAIL_NONE, 'whatsnew', array( 'whats_new' ), false ),
		'outcomes_ready'     => array( 'info', self::EMAIL_DIGEST, 'outcomes', array( 'see_results' ), false ),
		'quarantine'         => array( 'warning', self::EMAIL_DIGEST, 'quarantine', array( 'review_post' ), false ),
		'host_limit'         => array( 'warning', self::EMAIL_CRITICAL, 'hostlimit', array( 'open_health' ), false ),
	);

	public const GROUPS = array( 'all', 'unread', 'needs_you', 'fyi' );

	/**
	 * Whether a type is in the catalogue.
	 *
	 * @param string $type Type.
	 * @return bool
	 */
	public static function exists( string $type ): bool {
		return isset( self::CATALOGUE[ $type ] );
	}

	/**
	 * Default level.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function level( string $type ): string {
		return self::exists( $type ) ? self::CATALOGUE[ $type ][0] : 'info';
	}

	/**
	 * Email class for WP-17f: digest|critical|none.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function email_class( string $type ): string {
		return self::exists( $type ) ? self::CATALOGUE[ $type ][1] : self::EMAIL_NONE;
	}

	/**
	 * Allowed action ids.
	 *
	 * @param string $type Type.
	 * @return string[]
	 */
	public static function actions( string $type ): array {
		return self::exists( $type ) ? self::CATALOGUE[ $type ][3] : array();
	}

	/**
	 * Types of the "Only you can do these" group (D-030).
	 *
	 * @return string[]
	 */
	public static function needs_you(): array {
		$out = array();
		foreach ( self::CATALOGUE as $type => $row ) {
			if ( $row[4] ) {
				$out[] = $type;
			}
		}
		return $out;
	}

	/**
	 * Dedupe key: `<prefix>:<part>:<part>`, parts reduced to [a-z0-9_-], at most 120 chars.
	 *
	 * @param string $type  Type.
	 * @param array  $parts Key parts (ids, codes, periods).
	 * @return string '' for an unknown type.
	 */
	public static function key( string $type, array $parts ): string {
		if ( ! self::exists( $type ) ) {
			return '';
		}
		$out = array( self::CATALOGUE[ $type ][2] );
		foreach ( $parts as $p ) {
			$out[] = substr( (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $p ) ), 0, 40 );
		}
		return substr( implode( ':', $out ), 0, 120 );
	}

	/**
	 * Key prefix of a type, with the trailing colon (for resolve_prefix()).
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function prefix( string $type ): string {
		return self::exists( $type ) ? self::CATALOGUE[ $type ][2] . ':' : '';
	}

	/**
	 * Catalogue title and body (NTF-052: counts and fixed messages only).
	 *
	 * @param string $type Type.
	 * @param int    $n    Count used by the message.
	 * @return array{0:string,1:string}
	 */
	public static function text( string $type, int $n = 0 ): array {
		switch ( $type ) {
			case 'review_ready':
				/* translators: %d: number of new suggestions. */
				return array( sprintf( _n( '%d new suggestion is ready to review', '%d new suggestions are ready to review', $n, 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $n ), __( 'A run finished and found changes to review.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'review_pending':
				/* translators: %d: number of waiting suggestions. */
				return array( sprintf( _n( '%d suggestion has waited a week', '%d suggestions have waited a week', $n, 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $n ), __( 'Review them or discard the ones you don\'t want.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'manual_task':
				return array( __( 'A task needs you', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'BuddyBot can\'t make this change automatically. Follow the steps, then mark it as done.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'run_completed':
				return array( __( 'Run completed', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'The run found nothing to change right now.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'run_failed':
				return array( __( 'A run didn\'t finish', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Some items couldn\'t be processed. See what happened, then retry them.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'budget_warning':
				$pct = $n >= 1 && $n <= 99 ? $n : 80; // The "Warn me at" setting (H-50); 80 is the default.
				/* translators: %d: the "Warn me at" percentage of the monthly AI budget, for example 80. */
				return array( __( 'Spending is close to the monthly limit', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), sprintf( __( '%d%% or more of this month\'s AI budget is used.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $pct ) );
			case 'budget_paused':
				return array( __( 'A run paused at the spending limit', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Raise the limit or wait for the next period, then resume.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'connection_problem':
				return array( __( 'A Google connection needs attention', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'BuddyBot couldn\'t read data from Google. Reconnect to continue.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'ai_key_invalid':
				return array( __( 'The AI connection needs attention', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'The AI provider refused the key. Check the key and your account credit.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'throttle_info':
				return array( __( 'A run is waiting on your plan limit', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'It continues when the limit resets.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'stale_suggestions':
				/* translators: %d: number of stale suggestions. */
				return array( sprintf( _n( '%d suggestion is out of date', '%d suggestions are out of date', $n, 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $n ), __( 'The posts changed since these were made. Regenerate them to get fresh ones.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'health_issue':
				return array( __( 'A health check failed', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Open Health to see what needs attention.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'trial_ending':
				return array( __( 'Your trial ends soon', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Compare plans to keep the features you use.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'update_notes':
				return array( __( 'What\'s new', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'BuddyBot was updated.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'outcomes_ready':
				/* translators: %d: number of measured changes. */
				return array( sprintf( _n( '%d applied change has results', '%d applied changes have results', $n, 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $n ), __( 'See how your changes performed after 28 days.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'quarantine':
				return array( __( 'A post was skipped', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'The post contained text aimed at AI tools, so BuddyBot left it out. Review the post.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			case 'host_limit':
				return array( __( 'A run paused at your host\'s time limit', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Your server stopped the work early. It continues when it can.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		return array( '', '' );
	}
}
