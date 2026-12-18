/**
 * settings screen placeholder (WP-18a); its content arrives in a later work package.
 */
import { __ } from '@wordpress/i18n';
import { EmptyState } from '../../shell';

export default function Screen() {
	return (
		<EmptyState
			icon="admin-settings"
			title={ __(
				'Settings',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			<p>
				{ __(
					'The settings arrive in a later update.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		</EmptyState>
	);
}
