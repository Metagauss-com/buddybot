/**
 * Overview tour definition (WP-19e; 09b S9 strings, "the automator" -> "BuddyBot").
 */
import { __ } from '@wordpress/i18n';

/**
 * @return {Object} The `overview` tour (SRS 09 section 8).
 */
export function overviewTour() {
	return {
		id: 'overview',
		steps: [
			{
				target: 'status-row',
				title: __(
					'Your status',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'This is your status row. It shows what is waiting, when BuddyBot last ran, and when it runs next.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'kpis',
				title: __(
					'Your Google numbers',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'These numbers come from Google: clicks and how often your pages were shown.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'opps',
				title: __(
					'Opportunities',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'These pages are close to page one or losing traffic. BuddyBot suggests fixes for them.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'needs-you',
				title: __(
					'Needs you',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Steps only you can do appear here, such as submitting a sitemap. Tick them off when done.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'bell',
				title: __(
					'Notifications',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'The bell shows new messages. Unread ones are marked with the word Unread.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
		],
	};
}
