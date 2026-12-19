/**
 * Review tour definition (WP-19e; 09b S9, "the automator" -> "BuddyBot").
 */
import { __ } from '@wordpress/i18n';

/**
 * @return {Object} The `review` tour (SRS 09 section 8).
 */
export function reviewTour() {
	return {
		id: 'review',
		steps: [
			{
				target: 'queue',
				title: __(
					'Suggestion list',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Pick a suggestion to see what BuddyBot wants to change.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'canvas',
				title: __(
					'Changes',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Only the parts that change are shown. Accept or reject each one.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'sidebar',
				title: __(
					'Details',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'This panel explains why, shows the Google numbers behind the suggestion and asks for details only you know.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'decision',
				title: __(
					'Your decision',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Accept applies the changes you chose. Discard lets you retry, drop it or never see it again.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'shortcuts',
				title: __(
					'Keyboard shortcuts',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Press j and k to move between suggestions, or ? to see every shortcut.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
		],
	};
}
