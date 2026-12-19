<?php
/**
 * Critical email text (SRS 10 2.2; WP-17f). Returns a builder: tokens => [subject, body].
 *
 * Tokens: site, first_name, site_name, short_problem, admin_message, fix_action, fix_url,
 * log_url, settings_url (catalogue strings, names and admin URLs only).
 *
 * @package BuddyBot\Advisor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return static function ( array $t ): array {
	/* translators: 1: site name, 2: short problem title. */
	$subject = sprintf( __( '[%1$s] Action needed: %2$s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site'], $t['short_problem'] );
	/* translators: %s: first name of the recipient. */
	$b = array( sprintf( __( 'Hi %s,', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['first_name'] ), '' );
	/* translators: %s: site name. */
	$b[] = sprintf( __( 'BuddyBot on %s needs your attention.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site_name'] );
	$b[] = '';
	$b[] = __( 'What happened', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
	$b[] = $t['admin_message'];
	$b[] = '';
	$b[] = __( 'What you can do', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
	$b[] = $t['fix_action'];
	$b[] = '';
	/* translators: %s: admin URL where the problem can be fixed. */
	$b[] = sprintf( __( 'Fix it here: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['fix_url'] );
	$b[] = '';
	/* translators: %s: admin URL of the logs. */
	$b[] = sprintf( __( 'BuddyBot won\'t email you about this again for 7 days. Details are in Logs: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['log_url'] );
	$b[] = '';
	/* translators: %s: site name. */
	$b[] = sprintf( __( 'You\'re getting this email because you\'re on the BuddyBot notification list for %s.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site_name'] );
	/* translators: %s: admin URL of the notification settings. */
	$b[] = sprintf( __( 'Change your notification settings: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['settings_url'] );
	return array( $subject, implode( "\n", $b ) );
};
