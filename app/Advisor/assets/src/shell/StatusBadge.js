/**
 * Status text plus icon (never colour alone).
 */
import { Icon } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

const ICONS = {
	pass: 'yes-alt',
	warn: 'warning',
	fail: 'dismiss',
	off: 'marker',
};

export function statusLabel( status ) {
	switch ( status ) {
		case 'pass':
			return __(
				'Working',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'warn':
			return __(
				'Needs attention',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'fail':
			return __(
				'Not working',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Off',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

export default function StatusBadge( { status = 'off', label } ) {
	const key = ICONS[ status ] ? status : 'off';
	return (
		<span className={ `bbai-badge bbai-badge--${ key }` }>
			<Icon icon={ ICONS[ key ] } size={ 16 } />
			<span>{ label || statusLabel( key ) }</span>
		</span>
	);
}
