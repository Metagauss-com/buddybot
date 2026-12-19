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
					'Your suggestions are listed here. Pick one to see what BuddyBot wants to change.',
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
					'Only the parts that change are shown. Accept or reject each change on its own.',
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
					'This panel explains why, shows the Google numbers behind the idea, and asks for details only you know.',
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
					'Accept applies your chosen changes. Discard lets you retry, drop the idea or never see it again.',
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
					'Shortcuts: j and k move between suggestions. Press ? to see them all.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
		],
	};
}
