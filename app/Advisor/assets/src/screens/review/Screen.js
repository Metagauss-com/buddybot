/**
 * review screen placeholder (WP-18a); its content arrives in a later work package.
 */
import { __ } from '@wordpress/i18n';
import { EmptyState } from '../../shell';

export default function Screen() {
	return (
		<EmptyState
			icon="yes-alt"
			title={ __(
				'Review suggestions',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			<p>
				{ __(
					'The review workspace arrives in a later update.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		</EmptyState>
	);
}
