import { __ } from '@wordpress/i18n';
import EmptyState from './EmptyState';

export default function ModuleOff() {
	return (
		<EmptyState
			icon="lock"
			title={ __(
				'BuddyBot is switched off on this site.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		/>
	);
}
