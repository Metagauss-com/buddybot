/**
 * One-time notice for sites upgraded from BuddyBot 1.x (WP-21d, audit F-02 and F-03).
 * The server sends `boot.legacy` only to bbai_manage users who have not dismissed it, so the
 * notice draws on first paint (no layout shift). Dismiss is stored per user in /ui-state
 * (`legacy_notice`). BuddyBot never touches the old data; the notice names what to remove.
 */
import { Fragment, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../store';

const MARK = '\u0000';

/**
 * One translated sentence with a `%s` for a list of names. The names are listed with the
 * browser's list rules for the page language (no hard-coded joiner) and each name is a <code>.
 *
 * @param {string}   sentence Translated sentence holding one `%s`.
 * @param {string[]} names    Names to list.
 * @return {Array} Nodes.
 */
function sentenceWithList( sentence, names ) {
	const [ before, after ] = sprintf( sentence, MARK ).split( MARK );
	const lang = document.documentElement.lang || undefined;
	let parts;
	try {
		parts = new Intl.ListFormat( lang, {
			style: 'long',
			type: 'conjunction',
		} ).formatToParts( names );
	} catch {
		parts = names.map( ( value ) => ( { type: 'element', value } ) );
	}
	return [
		before,
		...parts.map( ( part, i ) =>
			'element' === part.type ? (
				<code key={ i }>{ part.value }</code>
			) : (
				<Fragment key={ i }>{ part.value }</Fragment>
			)
		),
		after,
	];
}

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
					'Back up your database first.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<p className="bbai-legacy__detail">
				{ sentenceWithList(
					/* translators: %s: list of old BuddyBot database table names. */
					__(
						'To remove them, drop these tables: %s.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					tables
				) }
			</p>
			<p className="bbai-legacy__detail">
				{ sentenceWithList(
					/* translators: %s: list of old BuddyBot option name prefixes. */
					__(
						'Then delete the options whose names start with %s.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					options
				) }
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
