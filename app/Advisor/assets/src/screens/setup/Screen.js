/**
 * setup screen placeholder (WP-18a); its content arrives in a later work package.
 */
import { __ } from '@wordpress/i18n';
import { EmptyState } from '../../shell';

export default function Screen() {
	return (
		<EmptyState
			icon="admin-tools"
			title={ __(
				'Set up BuddyBot',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			<p>
				{ __(
					'The setup checklist arrives in a later update.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		</EmptyState>
	);
}
