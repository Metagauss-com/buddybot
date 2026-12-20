/**
 * One-time notice for sites upgraded from BuddyBot 1.x (WP-21d, audit F-02 and F-03).
 * The server sends `boot.legacy` only to bbai_manage users who have not dismissed it, so the
 * notice draws on first paint (no layout shift). Dismiss is stored per user in /ui-state
 * (`legacy_notice`). BuddyBot never touches the old data; the notice names what to remove.
 */
import { useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../store';

export default function LegacyNotice() {
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	const { saveUiState } = useDispatch( STORE_NAME );
	const [ hidden, setHidden ] = useState( false );
	const legacy = boot && boot.legacy;
	if ( hidden || ! legacy ) {
		return null;
	}
	const tables = Array.isArray( legacy.tables ) ? legacy.tables : [];
	const options = Array.isArray( legacy.options ) ? legacy.options : [];
	return (
		<div
			className="notice notice-info inline bbai-legacy"
			role="region"
			aria-label={ __(
				'Upgrade from BuddyBot 1.x',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			<p>
				<strong>
					{ __(
						'BuddyBot 2.0 is now an AI content advisor.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</strong>{ ' ' }
				{ __(
					'The chatbot, its shortcodes and its blocks are gone.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<p className="bbai-legacy__detail">
				{ __(
					'Your old chat data and old OpenAI key are still in the database, untouched. BuddyBot never deletes them. The old key is in the settings table.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<p className="bbai-legacy__detail">
				{ __(
					'To remove them, drop these tables:',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }{ ' ' }
				{ tables.map( ( t, i ) => (
					<span key={ t }>
						<code>{ t }</code>
						{ i < tables.length - 1 ? ', ' : '. ' }
					</span>
				) ) }
				{ __(
					'Then delete the options whose names start with',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }{ ' ' }
				{ options.map( ( o, i ) => (
					<span key={ o }>
						<code>{ o }</code>
						{ i < options.length - 1 ? ' or ' : '.' }
					</span>
				) ) }
			</p>
			<p>
				<Button
					variant="tertiary"
					onClick={ () => {
						setHidden( true );
						saveUiState( { legacy_notice: true } );
					} }
				>
					{ __(
						'Dismiss',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</p>
		</div>
	);
}
