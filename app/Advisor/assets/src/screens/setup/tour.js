/**
 * Setup tour definition (WP-19e; 09b S9).
 */
import { __ } from '@wordpress/i18n';

/**
 * @return {Object} The `setup` tour (SRS 09 section 8).
 */
export function setupTour() {
	return {
		id: 'setup',
		steps: [
			{
				target: 'setup-checklist',
				title: __(
					'Setup steps',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Work through these steps in any order. Step 1 comes first because it explains how your data is used.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
		],
	};
}
