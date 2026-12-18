/**
 * Placeholder panel while a task is being built.
 */
import { __ } from '@wordpress/i18n';

export default function Placeholder() {
	return (
		<p>
			{ __(
				'This step arrives in a later update.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		</p>
	);
}
