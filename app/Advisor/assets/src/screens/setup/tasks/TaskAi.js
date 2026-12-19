/**
 * Task 3: Connect an AI service (UIX-035). Provider cards from /connections (the WordPress AI
 * connector card only when listed, never the default), key field (password, never pre-filled,
 * cleared right after submit, never in the store), Test, quality level with the first-run
 * estimate per level from POST /runs mode=dry_run (same payload as /estimate, no AI call, and
 * it does not mark task 6 done). The quality choice is kept per user in
 * /ui-state `settings.setup_quality` (no server setting exists; A-18b-4).
 */
import { useEffect, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../../store';
import { post } from '../../../api/client';
import TaskError from '../TaskError';
import { money } from '../util';

export const QUALITIES = [ 'economy', 'balanced', 'premium' ];

function providerName( id ) {
	switch ( id ) {
		case 'anthropic':
			return __(
				'Anthropic Claude',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'openai':
			return __(
				'OpenAI',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'gemini':
			return __(
				'Google Gemini',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'compat':
			return __(
				'OpenAI-compatible service',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'wp_client':
			return __(
				'WordPress AI connector',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return id;
	}
}

function qualityName( q ) {
	switch ( q ) {
		case 'economy':
			return __(
				'Fast',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'premium':
			return __(
				'Most capable',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Balanced',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

function qualityDesc( q ) {
	switch ( q ) {
		case 'economy':
			return __(
				'Smallest AI bill. Good for titles and short text.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'premium':
			return __(
				'Deepest thinking. Slowest, and the biggest AI bill.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Best value for edits and new drafts.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

export function aboutBill( level ) {
	if ( ! level ) {
		return '';
	}
	return sprintf(
		/* translators: %s: amount of money. */
		__(
			'AI bill for the first run: about %s',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		money( level.expected_micros )
	);
}

/**
 * @param {Object}   props
 * @param {Function} props.onSaved    After a save.
 * @param {boolean}  props.inSettings Settings > Connections (WP-18d): no quality cards and no
 *                                    dry run (Token budget owns them); switching provider
 *                                    focuses the cleared key field (UIX-064).
 * @return {Element} Panel.
 */
export default function TaskAi( { onSaved, inSettings = false } ) {
	const { connections, uiState } = useSelect( ( select ) => {
		const s = select( STORE_NAME );
		return {
			connections: s.getConnections(),
			uiState: s.getUiState(),
		};
	}, [] );
	const { fetchConnections, fetchUiState, saveUiState } =
		useDispatch( STORE_NAME );
	const [ dry, setDry ] = useState( null );
	const providers = (
		( connections.data && connections.data.ai ) ||
		[]
	).filter( ( p ) => p && p.provider );
	const active = providers.find( ( p ) => p.active );
	const [ provider, setProvider ] = useState( '' );
	const [ key, setKey ] = useState( '' );
	const [ replacing, setReplacing ] = useState( false );
	const [ test, setTest ] = useState( '' );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		let live = true;
		fetchConnections();
		fetchUiState();
		if ( inSettings ) {
			return undefined;
		}
		post( '/runs', { mode: 'dry_run' } ).then(
			( res ) => live && setDry( res ),
			() => live && setDry( null )
		);
		return () => {
			live = false;
		};
	}, [ fetchConnections, fetchUiState, inSettings ] );

	const [ switched, setSwitched ] = useState( 0 );
	useEffect( () => {
		if ( ! switched ) {
			return;
		}
		const el = document.getElementById( 'bbai-ai-key' );
		if ( el ) {
			el.focus();
		}
	}, [ switched ] );

	const chosen =
		provider ||
		( active && active.provider ) ||
		( providers.find( ( p ) => p.provider !== 'wp_client' ) || {} )
			.provider ||
		'';
	const current = providers.find( ( p ) => p.provider === chosen ) || {};
	const isWp = chosen === 'wp_client';
	const needsKey = ! isWp && ( ! current.configured || replacing );
	const settings = ( uiState.data && uiState.data.settings ) || {};
	const quality = QUALITIES.includes( settings.setup_quality )
		? settings.setup_quality
		: 'balanced';
	const levels = ( dry && dry.levels ) || {};

	const save = async () => {
		setBusy( true );
		setError( null );
		setTest( '' );
		const body = isWp
			? { enabled: true, make_active: true }
			: { api_key: key, make_active: true };
		setKey( '' );
		try {
			await post( `/connections/ai/${ chosen }`, body );
			setReplacing( false );
			await fetchConnections();
			await onSaved();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};

	const runTest = async () => {
		setBusy( true );
		setError( null );
		try {
			const res = await post( `/connections/ai/${ chosen }/test`, {} );
			if ( res && res.ok ) {
				setTest( 'ok' );
			} else {
				setTest( 'fail' );
			}
		} catch ( e ) {
			setTest( '' );
			setError( e );
		}
		setBusy( false );
	};

	return (
		<div className="bbai-task-body">
			<p>
				{ __(
					'The AI service writes the suggestions. You use your own account and key, so you pay your provider directly.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<fieldset className="bbai-cards">
				<legend className="screen-reader-text">
					{ __(
						'AI service',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</legend>
				{ providers.map( ( p ) => (
					<label
						key={ p.provider }
						htmlFor={ `bbai-ai-${ p.provider }` }
						className={ `bbai-card${
							chosen === p.provider ? ' is-selected' : ''
						}` }
					>
						<input
							id={ `bbai-ai-${ p.provider }` }
							type="radio"
							name="bbai-ai-provider"
							value={ p.provider }
							checked={ chosen === p.provider }
							onChange={ () => {
								setProvider( p.provider );
								setKey( '' );
								setTest( '' );
								setReplacing( false );
								if ( inSettings ) {
									setSwitched( ( n ) => n + 1 );
								}
							} }
						/>{ ' ' }
						<strong>{ providerName( p.provider ) }</strong>
						<span className="bbai-card__desc">
							{ p.configured
								? __(
										'Connected',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									)
								: __(
										'Not connected',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
						</span>
					</label>
				) ) }
			</fieldset>
			{ chosen === 'compat' && ! current.configured && (
				<p>
					{ __(
						'Set the address of an OpenAI-compatible service in Settings first.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ needsKey && chosen !== 'compat' && (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					id="bbai-ai-key"
					type="password"
					autoComplete="new-password"
					label={ __(
						'API key',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'An API key is a password your AI provider gives you. It is stored encrypted on your server and never shown again after you save.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ key }
					onChange={ setKey }
				/>
			) }
			{ ! needsKey && ! isWp && current.configured && (
				<p>
					{ sprintf(
						/* translators: %s: last four characters of the saved key. */
						__(
							'A key ending in %s is saved.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						current.last4 || '****'
					) }{ ' ' }
					<Button
						variant="link"
						onClick={ () => setReplacing( true ) }
					>
						{ __(
							'Replace key',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				</p>
			) }
			<p role="status">
				{ test === 'ok' &&
					__(
						'Key works.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				{ test === 'fail' &&
					__(
						'The AI service did not accept this key.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
			</p>
			<TaskError error={ error } />
			<div className="bbai-actions" data-bbai-tour="conn-test">
				{ ( needsKey || ( isWp && ! current.configured ) ) &&
					chosen !== 'compat' && (
						<Button
							variant="primary"
							onClick={ save }
							disabled={ busy || ( ! isWp && ! key.trim() ) }
							isBusy={ busy }
						>
							{ __(
								'Save this step',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</Button>
					) }
				{ current.configured && (
					<Button
						variant="secondary"
						onClick={ runTest }
						disabled={ busy }
					>
						{ __(
							'Test connection',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				) }
			</div>
			{ ! inSettings && (
				<>
					<fieldset className="bbai-cards">
						<legend>
							<strong>
								{ __(
									'Quality level',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</strong>
						</legend>
						{ QUALITIES.map( ( q ) => (
							<label
								key={ q }
								htmlFor={ `bbai-q-${ q }` }
								className={ `bbai-card${
									quality === q ? ' is-selected' : ''
								}` }
							>
								<input
									id={ `bbai-q-${ q }` }
									type="radio"
									name="bbai-quality"
									value={ q }
									checked={ quality === q }
									onChange={ () =>
										saveUiState( {
											settings: { setup_quality: q },
										} )
									}
								/>{ ' ' }
								<strong>{ qualityName( q ) }</strong>
								<span className="bbai-card__desc">
									{ qualityDesc( q ) }
								</span>
								<span className="bbai-card__desc">
									{ aboutBill( levels[ q ] ) }
								</span>
							</label>
						) ) }
					</fieldset>
					<p className="description">
						{ __(
							'A quality level picks the AI engine for you. You can change it later.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				</>
			) }
		</div>
	);
}
