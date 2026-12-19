/**
 * Logs tour definition (WP-19e, H-36; 09b S9, t.logs.2 without the per-stage cost: H-32).
 */
import { __ } from '@wordpress/i18n';

/**
 * @return {Object} The `logs` tour (SRS 09 section 8).
 */
export function logsTour() {
	return {
		id: 'logs',
		steps: [
			{
				target: 'log-table',
				title: __(
					'Log',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Every action is recorded here. Select a row for a plain explanation.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'run-history-tab',
				title: __(
					'Run history',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'Run history shows each run stage by stage.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			{
				target: 'bundle-btn',
				title: __(
					'Diagnostic bundle',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				text: __(
					'If you contact support, download a diagnostic bundle. It never contains keys or post text.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
		],
	};
}
