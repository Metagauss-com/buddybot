/**
 * Webhook address field (WP-21c): set, replace or clear `notify.webhook_url` in Settings > Email
 * notifications. The caller renders it only when GET /settings carries that key (the key exists
 * only when the premium capability registered it) and the user holds bbai_secrets. The stored
 * address is never sent back: the settings payload carries a masked hint (host plus the last four
 * characters of the path) and the draft is either that hint (unchanged), '' (remove) or the new
 * address (replace). Saved through the normal save bar.
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldError, FieldRow, useDraft } from '../fields';
import { fieldId } from '../util';

export const WEBHOOK_KEY = 'notify.webhook_url';

/**
 * Whether the typed address misses the HTTPS-only rule.
 *
 * @param {string} text Typed address.
 * @return {boolean} True when text is present and not an https address.
 */
export function notHttps( text ) {
	const t = String( text || '' ).trim();
	return t !== '' && ! /^https:\/\/\S+$/i.test( t );
}

export default function WebhookField() {
	const { value, set, ctx, errors } = useDraft();
	const stored = ( ctx.settings || {} )[ WEBHOOK_KEY ];
	const hint = typeof stored === 'string' ? stored : '';
	const [ replacing, setReplacing ] = useState( false );
	const [ typed, setTyped ] = useState( '' );
	const id = fieldId( WEBHOOK_KEY );
	const current = value( WEBHOOK_KEY );
	const removing = hint !== '' && current === '';

	// A save changes the stored hint: leave the replace mode.
	useEffect( () => {
		setReplacing( false );
		setTyped( '' );
	}, [ hint ] );

	const type = ( text ) => {
		setTyped( text );
		// Empty text means "no change", never "remove": Remove is its own action.
		set( WEBHOOK_KEY, text.trim() === '' ? hint : text.trim() );
	};
	const cancel = () => {
		setReplacing( false );
		setTyped( '' );
		set( WEBHOOK_KEY, hint );
	};

	const showInput = hint === '' || replacing;
	const invalid = showInput && notHttps( typed );
	const helpId = id + '-help';
	const describedBy = [
		helpId,
		invalid ? id + '-https' : '',
		errors[ WEBHOOK_KEY ] ? id + '-error' : '',
	]
		.filter( Boolean )
		.join( ' ' );

	let control;
	if ( showInput ) {
		control = (
			<>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					id={ id }
					type="url"
					autoComplete="off"
					spellCheck={ false }
					value={ typed }
					placeholder="https://"
					onChange={ type }
					aria-describedby={ describedBy }
					aria-invalid={
						invalid || !! errors[ WEBHOOK_KEY ] || undefined
					}
				/>
				{ invalid && (
					<p className="bbai-field-error" id={ id + '-https' }>
						{ __(
							'Use an address that starts with https://.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				) }
				{ replacing && (
					<div className="bbai-webhook__actions">
						<Button variant="tertiary" onClick={ cancel }>
							{ __(
								'Cancel',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</Button>
					</div>
				) }
			</>
		);
	} else if ( removing ) {
		control = (
			<div className="bbai-webhook">
				<output id={ id } className="bbai-webhook__note">
					{ __(
						'The address will be removed when you save.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</output>
				<div className="bbai-webhook__actions">
					<Button
						variant="secondary"
						onClick={ () => set( WEBHOOK_KEY, hint ) }
					>
						{ __(
							'Undo',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				</div>
			</div>
		);
	} else {
		control = (
			<div className="bbai-webhook">
				<output id={ id } className="bbai-webhook__hint">
					{ hint }
				</output>
				<div className="bbai-webhook__actions">
					<Button
						variant="secondary"
						onClick={ () => setReplacing( true ) }
					>
						{ __(
							'Replace',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
					<Button
						variant="secondary"
						isDestructive
						onClick={ () => set( WEBHOOK_KEY, '' ) }
					>
						{ __(
							'Remove',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				</div>
			</div>
		);
	}

	return (
		<FieldRow
			id={ id }
			label={ __(
				'Webhook address',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			help={ __(
				'BuddyBot sends the title and link of each new notice, never post text.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			k={ WEBHOOK_KEY }
		>
			{ control }
			<FieldError k={ WEBHOOK_KEY } />
		</FieldRow>
	);
}
