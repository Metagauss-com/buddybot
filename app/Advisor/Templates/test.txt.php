<?php
/**
 * Test email text (SRS 10 2.2; WP-17f). Returns a builder: tokens => [subject, body].
 *
 * Tokens: site, site_name, time, settings_url.
 *
 * @package BuddyBot\Advisor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return static function ( array $t ): array {
	/* translators: %s: site name. */
	$subject = sprintf( __( '[%s] Test email from BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site'] );
	/* translators: %s: date and time the email was sent. */
	$b = array( sprintf( __( 'If you can read this, emails from BuddyBot reach you. Sent at %s.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['time'] ), '' );
	/* translators: %s: site name. */
	$b[] = sprintf( __( 'You\'re getting this email because you asked for a test on %s.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['site_name'] );
	/* translators: %s: admin URL of the notification settings. */
	$b[] = sprintf( __( 'Change your notification settings: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $t['settings_url'] );
	return array( $subject, implode( "\n", $b ) );
};
