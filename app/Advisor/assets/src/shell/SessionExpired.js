import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function SessionExpired() {
	return (
		<Notice status="warning" isDismissible={ false }>
			{ __(
				'Your session has expired. Reload the page and sign in again.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		</Notice>
	);
}
