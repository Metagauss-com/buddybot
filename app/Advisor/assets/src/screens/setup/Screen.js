/**
 * setup screen (WP-18b): the checklist, or a hint for users without bbai_manage.
 */
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { EmptyState } from '../../shell';
import Checklist from './Checklist';
import './setup.scss';

export default function Screen() {
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	if ( boot && boot.caps && boot.caps.manage === false ) {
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
						'Ask an administrator to finish setting up BuddyBot.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			</EmptyState>
		);
	}
	return <Checklist />;
}
