/**
 * `?` dialog (WP-19a): lists the shortcuts registered right now (only keys that work).
 */
import { Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { listShortcuts } from './useShortcuts';

export default function ShortcutDialog( { onClose } ) {
	const rows = listShortcuts();
	return (
		<Modal
			title={ __(
				'Keyboard shortcuts',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			onRequestClose={ onClose }
			className="bbai-shortcuts bbai-modal bbai-modal--medium"
		>
			<table className="widefat striped">
				<caption className="screen-reader-text">
					{ __(
						'Keyboard shortcuts on this screen',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</caption>
				<thead>
					<tr>
						<th scope="col">
							{ __(
								'Key',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
						<th scope="col">
							{ __(
								'Action',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( r ) => (
						<tr key={ r.key }>
							<td>
								<kbd>{ r.key }</kbd>
							</td>
							<td>{ r.label }</td>
						</tr>
					) ) }
				</tbody>
			</table>
			<p>
				{ __(
					'Shortcuts do not work while you type in a field. You can turn them off in Settings.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		</Modal>
	);
}
