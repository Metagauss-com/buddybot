/**
 * Settings, connect and budget tour definitions (WP-19e; 09b S9; connect and budget are replay only).
 */
import { __ } from '@wordpress/i18n';

/**
 * @return {Object} The `settings` tour (SRS 09 section 8).
 */
export function settingsTour() {
	return {
		id: 'settings',
		steps: [
			{
				target: 'settings-nav',
				title: __(
					'Setting groups',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Pick a group on the left. Each line shows its current status.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'settings-filter',
				title: __(
					'Find a setting',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Type here to find a setting. Press / to jump to this box.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'savebar',
				title: __(
					'Save changes',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Your changes are saved when you press Save changes. Nothing is saved before that.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
		],
	};
}

/**
 * @return {Object} The `connect` tour (SRS 09 section 8).
 */
export function connectTour() {
	return {
		id: 'connect',
		auto: false,
		steps: [
			{
				target: 'conn-method',
				title: __(
					'Google connection',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Choose how to read your Google data. Site Kit is the quickest if you already use it.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'conn-test',
				title: __(
					'Test the connection',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Test the connection. The words Key works and Connected mean you are done.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
		],
	};
}

/**
 * @return {Object} The `budget` tour (SRS 09 section 8).
 */
export function budgetTour() {
	return {
		id: 'budget',
		auto: false,
		steps: [
			{
				target: 'budget-cap',
				title: __(
					'Monthly limit',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Set the most you are willing to spend in a month. BuddyBot stops there.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'budget-slider',
				title: __(
					'Quality level',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'The quality slider trades cost for depth. Balanced is a good start.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'budget-estimate',
				title: __(
					'Estimate',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Press Estimate next run to see a cost range before you spend anything.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
		],
	};
}
