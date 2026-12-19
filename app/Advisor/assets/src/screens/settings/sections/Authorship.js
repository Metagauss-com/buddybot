/**
 * Authorship (section id `auth`; D-037, SUG-121, SUG-131). `authorship` {mode, user_ids,
 * category_map, fallback_user_id}; disclosure_enabled / _text / _scope. Users come from core
 * `/wp/v2/users?who=authors` (names only, view context: no emails), so only existing users can
 * be picked; categories from core `/wp/v2/categories`.
 */
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	CheckboxControl,
	RadioControl,
	SelectControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldError, Select, Text, Toggle, useDraft } from '../fields';
import Card from '../Card';
import { fieldId } from '../util';

function useCore( path ) {
	const [ rows, setRows ] = useState( [] );
	useEffect( () => {
		let live = true;
		apiFetch( { path } ).then(
			( r ) => live && setRows( Array.isArray( r ) ? r : [] ),
			() => live && setRows( [] )
		);
		return () => {
			live = false;
		};
	}, [ path ] );
	return rows;
}

export function modeName( m ) {
	switch ( m ) {
		case 'single':
			return __(
				'Always one chosen author',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'round_robin':
			return __(
				'Rotate between the chosen authors',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'per_category':
			return __(
				'Choose by category',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'The person who approves the article (default)',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

export default function Authorship() {
	const { value, set } = useDraft();
	const users = useCore(
		'/wp/v2/users?who=authors&per_page=100&_fields=id,name&context=view'
	);
	const a = { mode: 'approver', ...( value( 'authorship' ) || {} ) };
	const update = ( patch ) => set( 'authorship', { ...a, ...patch } );
	const ids = Array.isArray( a.user_ids ) ? a.user_ids : [];
	const needsUsers = a.mode === 'single' || a.mode === 'round_robin';
	const cats = useCore(
		'/wp/v2/categories?per_page=100&_fields=id,name&context=view'
	);
	const map = a.category_map || {};
	const userOptions = [
		{
			value: '',
			label: __(
				'The approver',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		...users.map( ( u ) => ( { value: String( u.id ), label: u.name } ) ),
	];
	return (
		<>
			<Card>
				<div className="bbai-field">
					<RadioControl
						id={ fieldId( 'authorship' ) }
						label={ __(
							'Assignment',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						help={ __(
							'Applies to new posts only. Edits keep the original author.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						selected={ a.mode }
						options={ [
							'approver',
							'single',
							'round_robin',
							'per_category',
						].map( ( m ) => ( {
							value: m,
							label: modeName( m ),
						} ) ) }
						onChange={ ( m ) => update( { mode: m } ) }
					/>
					<FieldError k="authorship" />
				</div>
				{ needsUsers && (
					<fieldset className="bbai-fieldset">
						<legend>
							{ __(
								'Credited authors',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</legend>
						<p className="description">
							{ __(
								'Pick one or more existing users. BuddyBot never creates fake people.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</p>
						{ users.map( ( u ) => (
							<CheckboxControl
								__nextHasNoMarginBottom
								key={ u.id }
								label={ u.name }
								checked={ ids.includes( u.id ) }
								onChange={ ( on ) =>
									update( {
										user_ids: on
											? [ ...ids, u.id ]
											: ids.filter( ( x ) => x !== u.id ),
									} )
								}
							/>
						) ) }
					</fieldset>
				) }
				{ a.mode === 'per_category' && (
					<fieldset className="bbai-fieldset">
						<legend>
							{ __(
								'Author per category',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</legend>
						{ cats.map( ( c ) => (
							<SelectControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								key={ c.id }
								label={ c.name }
								value={
									map[ c.id ] ? String( map[ c.id ] ) : ''
								}
								options={ userOptions }
								onChange={ ( v ) => {
									const next = { ...map };
									if ( v ) {
										next[ c.id ] = Number( v );
									} else {
										delete next[ c.id ];
									}
									update( { category_map: next } );
								} }
							/>
						) ) }
					</fieldset>
				) }
				{ a.mode !== 'approver' && (
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __(
							'If no author fits',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						value={
							a.fallback_user_id
								? String( a.fallback_user_id )
								: ''
						}
						options={ userOptions }
						onChange={ ( v ) =>
							update( { fallback_user_id: v ? Number( v ) : 0 } )
						}
					/>
				) }
			</Card>
			<Card
				title={ __(
					'AI-assisted note',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				<Toggle
					k="disclosure_enabled"
					label={ __(
						'Show an AI-assisted note',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'Adds a short note at the end of posts that used AI drafting. Google does not require this. Some laws may require it for your readers, so check your local rules.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
				{ !! value( 'disclosure_enabled' ) && (
					<>
						<Text
							k="disclosure_text"
							maxLength={ 200 }
							label={ __(
								'Note text',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
							help={ __(
								'Up to 200 characters. Leave empty for the default note.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						/>
						<Select
							k="disclosure_scope"
							label={ __(
								'Add the note to',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
							options={ [
								{
									value: 'new_only',
									label: __(
										'New posts only',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
								{
									value: 'new_and_edited',
									label: __(
										'New posts and edited posts',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
							] }
						/>
					</>
				) }
			</Card>
		</>
	);
}

export function authorshipStatus( ctx ) {
	const a = ( ctx.settings && ctx.settings.authorship ) || {};
	switch ( a.mode ) {
		case 'single':
			return __(
				'One author',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'round_robin':
			return __(
				'Rotating authors',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'per_category':
			return __(
				'Author by category',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'The approver',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}
