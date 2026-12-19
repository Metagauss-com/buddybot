/**
 * Content rules (section id `rules`; SUG-105, SUG-174, SUG-178, D-026). post_types (from core
 * /wp/v2/types, viewable types only), max_new_posts_per_run, bbai_max_candidates,
 * bbai_min_days_since_edit, allow_new_tags, allow_sensitive_new_posts (default off), the
 * Discarded ideas list with Restore (confirm 09b d.restore_never; DELETE /discards/{id}).
 * Excluded pages/categories/tags and the quarantined-post list have no key or list route:
 * not rendered (gaps).
 */
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { request } from '../../../api/client';
import ConfirmDialog from '../../../shell/ConfirmDialog';
import TaskError from '../../setup/TaskError';
import { FieldError, Text, Toggle, useDraft } from '../fields';
import Card from '../Card';

const SKIP_TYPES = [ 'attachment', 'nav_menu_item', 'wp_block', 'wp_template' ];

function useTypes() {
	const [ types, setTypes ] = useState( null );
	useEffect( () => {
		let live = true;
		apiFetch( { path: '/wp/v2/types?context=view' } ).then(
			( r ) =>
				live &&
				setTypes(
					Object.values( r || {} ).filter(
						( t ) =>
							t &&
							t.slug &&
							! SKIP_TYPES.includes( t.slug ) &&
							! String( t.slug ).startsWith( 'wp_' )
					)
				),
			() => live && setTypes( [] )
		);
		return () => {
			live = false;
		};
	}, [] );
	return types;
}

const int = ( v ) => ( /^\d+$/.test( v ) ? Number( v ) : v );

function Discards( { rows } ) {
	const { store } = useDraft();
	const [ target, setTarget ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const restore = async () => {
		setBusy( true );
		setError( null );
		try {
			await request( `/discards/${ Number( target.id ) }`, {
				method: 'DELETE',
				data: { confirm: true },
			} );
			setTarget( null );
			store.fetchDiscards();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};
	return (
		<>
			<Card
				title={ sprintf(
					/* translators: %d: number of blocked ideas. */
					__(
						'Never regenerate (%d)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					rows.length
				) }
			>
				<p className="description">
					{ __(
						'Ideas you discarded permanently. Restore one to let BuddyBot suggest it again.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				{ ! rows.length && (
					<p>
						{ __(
							'Nothing blocked. Ideas you discard permanently will appear here.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				) }
				<ul className="bbai-settings-list">
					{ rows.map( ( d ) => (
						<li key={ d.id }>
							<span>
								<strong>
									{ d.edit_link ? (
										<a href={ d.edit_link }>
											{ d.title || `#${ d.id }` }
										</a>
									) : (
										d.title || `#${ d.id }`
									) }
								</strong>{ ' ' }
								<span>
									{ sprintf(
										/* translators: %s: date. */
										__(
											'Discarded %s',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										),
										String( d.created_gmt || '' ).slice(
											0,
											10
										)
									) }
								</span>
							</span>
							<Button
								variant="secondary"
								onClick={ () => setTarget( d ) }
								aria-label={ sprintf(
									/* translators: %s: idea title. */
									__(
										'Restore %s',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									d.title || `#${ d.id }`
								) }
							>
								{ __(
									'Restore',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</Button>
						</li>
					) ) }
				</ul>
				{ target && (
					<ConfirmDialog
						title={ __(
							'Restore this idea?',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						confirmLabel={ __(
							'Restore',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						isBusy={ busy }
						onCancel={ () => setTarget( null ) }
						onConfirm={ restore }
					>
						<p>
							{ __(
								'BuddyBot may suggest it again in a future run.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</p>
						<TaskError error={ error } />
					</ConfirmDialog>
				) }
			</Card>
		</>
	);
}

export default function Rules( { ctx } ) {
	const { value, set } = useDraft();
	const types = useTypes();
	const chosen = Array.isArray( value( 'post_types' ) )
		? value( 'post_types' )
		: [];
	const rows = Array.isArray( ctx.discards ) ? ctx.discards : [];
	return (
		<>
			<Card>
				<fieldset className="bbai-fieldset">
					<legend>
						<strong>
							{ __(
								'Content types to analyse',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</strong>
					</legend>
					<p className="description">
						{ __(
							'None ticked means posts and pages.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
					{ null === types && (
						<div
							className="bbai-settings__types-loading"
							aria-hidden="true"
						/>
					) }
					{ ( types || [] ).map( ( t ) => (
						<CheckboxControl
							__nextHasNoMarginBottom
							key={ t.slug }
							label={ t.name || t.slug }
							checked={ chosen.includes( t.slug ) }
							onChange={ ( on ) =>
								set(
									'post_types',
									on
										? [ ...chosen, t.slug ]
										: chosen.filter( ( x ) => x !== t.slug )
								)
							}
						/>
					) ) }
					<FieldError k="post_types" />
				</fieldset>
				<p>
					{ __(
						'Only published, public posts are analysed.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				<Text
					k="max_new_posts_per_run"
					type="number"
					size="narrow"
					min={ 0 }
					max={ 10 }
					label={ __(
						'New posts per run',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'A small number keeps quality high. Google warns against publishing many pages with little value.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					toValue={ int }
				/>
				<Text
					k="bbai_max_candidates"
					type="number"
					size="narrow"
					min={ 1 }
					max={ 30 }
					label={ __(
						'Ideas looked at per run',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'From 1 to 30. More ideas use more of your AI budget.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					toValue={ int }
				/>
				<Text
					k="bbai_min_days_since_edit"
					type="number"
					size="narrow"
					min={ 0 }
					max={ 365 }
					label={ __(
						'Leave recently edited posts alone for (days)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'Posts you changed recently are not edited again until this many days have passed.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					toValue={ int }
				/>
				<Toggle
					k="allow_new_tags"
					label={ __(
						'Allow new tags',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'When off, suggestions only use tags you already have.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
				<Toggle
					k="allow_sensitive_new_posts"
					label={ __(
						'Allow new articles on health, money, legal or safety topics',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'These topics need expert review. When off, BuddyBot only suggests careful edits to existing posts on them.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
			</Card>
			<Discards rows={ rows } />
		</>
	);
}

export function rulesStatus( ctx ) {
	const n = Array.isArray( ctx.discards ) ? ctx.discards.length : 0;
	return sprintf(
		/* translators: %d: number of blocked ideas. */
		__( '%d blocked', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		n
	);
}
