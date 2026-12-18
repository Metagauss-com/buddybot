/**
 * Status chip and type label: icon + word, never colour alone (WP-19a).
 */
import { Icon } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { statusInfo, typeInfo } from './util';

export function StatusChip( { status, recheck = false } ) {
	const s = statusInfo( status );
	return (
		<span className={ `bbai-chip bbai-chip--${ status }` }>
			<Icon icon={ s.icon } size={ 16 } />
			<span>{ s.label }</span>
			{ recheck && (
				<span className="bbai-chip__recheck">
					{ __(
						'Check again',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</span>
			) }
		</span>
	);
}

export function TypeLabel( { type } ) {
	const t = typeInfo( type );
	return (
		<span className="bbai-type">
			<Icon icon={ t.icon } size={ 16 } />
			<span>{ t.label }</span>
		</span>
	);
}
