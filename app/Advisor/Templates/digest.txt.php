<?php
/**
 * Digest email text (SRS 10 2.2; WP-17f). Returns a builder: tokens => [subject, body].
 *
 * Tokens: site, first_name, site_name, n_new, items (list of [title, type_label]), n_more,
 * review_url, n_pending_old, ttl_days, n_tasks, tasks (titles), n_updates, updates (titles),
 * notifications_url, settings_url. Every value is a count, a cleaned title, a catalogue string,
 * a name or an admin URL.
 *
 * @package BuddyBot\Advisor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return static function ( array $t ): array {
	if ( $t['n_new'] > 0 ) {
		/* translators: 1: site name, 2: number of new suggestions. */
		$subject = sprintf( _n( '[%1$s] BuddyBot: %2$d new suggestion is ready to review', '[%1$s] BuddyBot: %2$d new suggestions are ready to review', $t['n_new'], 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site'], $t['n_new'] );
	} elseif ( $t['n_pending_old'] > 0 ) {
		/* translators: 1: site name, 2: number of waiting suggestions. */
		$subject = sprintf( _n( '[%1$s] %2$d suggestion is still waiting for your review', '[%1$s] %2$d suggestions are still waiting for your review', $t['n_pending_old'], 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site'], $t['n_pending_old'] );
	} elseif ( $t['n_tasks'] > 0 ) {
		/* translators: 1: site name, 2: number of manual tasks. */
		$subject = sprintf( _n( '[%1$s] %2$d thing only you can do for better search results', '[%1$s] %2$d things only you can do for better search results', $t['n_tasks'], 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site'], $t['n_tasks'] );
	} else {
		/* translators: 1: site name, 2: number of updates. */
		$subject = sprintf( _n( '[%1$s] BuddyBot: %2$d update is waiting for you', '[%1$s] BuddyBot: %2$d updates are waiting for you', max( 1, $t['n_updates'] ), 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site'], max( 1, $t['n_updates'] ) );
	}

	/* translators: %s: first name of the recipient. */
	$b = array( sprintf( __( 'Hello %s,', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['first_name'] ), '' );
	/* translators: %s: site name. */
	$b[] = sprintf( __( 'BuddyBot finished a check of %s.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site_name'] );
	$b[] = '';
	if ( $t['n_new'] > 0 ) {
		/* translators: %d: number of new suggestions. */
		$b[] = sprintf( __( 'NEW SUGGESTIONS READY (%d)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['n_new'] );
		foreach ( $t['items'] as $it ) {
			$b[] = '- ' . $it[0] . '  (' . $it[1] . ')';
		}
		if ( $t['n_more'] > 0 ) {
			/* translators: %d: number of further suggestions not listed. */
			$b[] = sprintf( __( '...and %d more.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['n_more'] );
		}
		$b[] = '';
		$b[] = __( 'Nothing has been changed on your site. Every suggestion waits for your approval.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		$b[] = '';
		/* translators: %s: admin URL of the review queue. */
		$b[] = sprintf( __( 'REVIEW THEM: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['review_url'] );
		$b[] = '';
	}
	if ( $t['n_pending_old'] > 0 ) {
		/* translators: %d: number of suggestions older than 7 days. */
		$b[] = sprintf( __( 'STILL WAITING (%d older than 7 days)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['n_pending_old'] );
		/* translators: 1: number of days before a suggestion expires, 2: admin URL of the review queue. */
		$b[] = sprintf( __( 'Old suggestions expire after %1$d days. Open the queue: %2$s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['ttl_days'], $t['review_url'] );
		$b[] = '';
	}
	if ( $t['n_tasks'] > 0 ) {
		/* translators: %d: number of open manual tasks. */
		$b[] = sprintf( __( 'THINGS ONLY YOU CAN DO (%d)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['n_tasks'] );
		foreach ( $t['tasks'] as $title ) {
			$b[] = '- ' . $title;
		}
		/* translators: %s: admin URL of the notifications list. */
		$b[] = sprintf( __( 'See the steps: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['notifications_url'] );
		$b[] = '';
	}
	if ( $t['n_updates'] > 0 ) {
		/* translators: %d: number of other updates. */
		$b[] = sprintf( __( 'OTHER UPDATES (%d)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['n_updates'] );
		foreach ( $t['updates'] as $title ) {
			$b[] = '- ' . $title;
		}
		/* translators: %s: admin URL of the notifications list. */
		$b[] = sprintf( __( 'Details: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['notifications_url'] );
		$b[] = '';
	}
	/* translators: %s: site name. */
	$b[] = sprintf( __( 'This mail was sent because you are selected for BuddyBot notifications on %s.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site_name'] );
	/* translators: %s: admin URL of the notification settings. */
	$b[] = sprintf( __( 'Change how often you get these: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['settings_url'] );
	return array( $subject, implode( "\n", $b ) );
};
