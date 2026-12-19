/**
 * Connections (section id `conn`; UIX-060, UIX-064). Reuses the setup panels for Google and
 * the AI service (WP-18b TaskGoogle / TaskAi; the quality level lives in Token budget here),
 * adds the OpenAI-compatible service address, Disconnect with confirm (09b d.disconnect_ai /
 * d.disconnect_google) and the two keys that widen access or logging (warning lines).
 * Keys never enter the store: they stay in component state and are cleared on submit.
 */
import { useState } from '@wordpress/element';
import { Button, TextControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { del, post } from '../../../api/client';
import ConfirmDialog from '../../../shell/ConfirmDialog';
import TaskGoogle from '../../setup/tasks/TaskGoogle';
import TaskAi from '../../setup/tasks/TaskAi';
import TaskError from '../../setup/TaskError';
import { FieldRow, Select, Toggle, useDraft } from '../fields';
import Card from '../Card';

function CompatForm( { onSaved } ) {
	const [ url, setUrl ] = useState( '' );
	const [ key, setKey ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const save = async () => {
		setBusy( true );
		setError( null );
		const body = { base_url: url.trim(), make_active: true };
		if ( key ) {
			body.api_key = key;
		}
		setKey( '' );
		try {
			await post( '/connections/ai/compat', body );
			setUrl( '' );
			await onSaved();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};
	return (
		<div className="bbai-settings__subgroup">
			<h4>
				{ __(
					'Other (OpenAI-compatible)',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h4>
			<FieldRow
				id="bbai-compat-url"
				label={ __(
					'Service address',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					"The web address of the service's API. Use https for services on the internet.",
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					id="bbai-compat-url"
					aria-describedby="bbai-compat-url-help"
					type="url"
					value={ url }
					onChange={ setUrl }
				/>
			</FieldRow>
			<FieldRow
				id="bbai-compat-key"
				label={ __(
					'API key',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'Stored encrypted. Only the last 4 characters are shown.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					id="bbai-compat-key"
					aria-describedby="bbai-compat-key-help"
					type="password"
					autoComplete="new-password"
					value={ key }
					onChange={ setKey }
				/>
			</FieldRow>
			<TaskError error={ error } />
			<div className="bbai-settings__actions">
				<Button
					variant="secondary"
					onClick={ save }
					disabled={ busy || ! url.trim() }
					isBusy={ busy }
				>
					{ __(
						'Save service',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
		</div>
	);
}

function Disconnect( { kind, id, label, onDone } ) {
	const [ open, setOpen ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const isAi = kind === 'ai';
	const go = async () => {
		setBusy( true );
		setError( null );
		try {
			await del(
				isAi ? `/connections/ai/${ id }` : `/connections/google/${ id }`
			);
			setOpen( false );
			await onDone();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};
	return (
		<>
			<Button
				variant="secondary"
				isDestructive
				onClick={ () => setOpen( true ) }
			>
				{ label }
			</Button>
			{ open && (
				<ConfirmDialog
					title={
						isAi
							? __(
									'Remove the AI key?',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								)
							: __(
									'Disconnect Google?',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								)
					}
					confirmLabel={
						isAi
							? __(
									'Remove key',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								)
							: __(
									'Disconnect',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								)
					}
					isDestructive
					isBusy={ busy }
					onCancel={ () => setOpen( false ) }
					onConfirm={ go }
				>
					<p>
						{ isAi
							? __(
									'The saved key is deleted from your site. Runs stop until you add a key.',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								)
							: __(
									'BuddyBot stops reading new data. Data already saved stays on your site.',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
					</p>
					<TaskError error={ error } />
				</ConfirmDialog>
			) }
		</>
	);
}

function connectedLabel() {
	return __( 'Connected', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
}

function notConnectedLabel() {
	return __(
		'Not connected',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
}

export default function Connections( { ctx } ) {
	const { store } = useDraft();
	const caps = ctx.boot.caps || {};
	const ai = ( ctx.connections.ai || [] ).filter( ( p ) => p && p.provider );
	const google = ( ctx.connections.google || [] ).filter(
		( g ) => g && g.status === 'connected'
	);
	const refresh = () => store.fetchConnections();
	const aiConfigured = ai.filter( ( p ) => p.configured );
	const removable = aiConfigured.filter(
		( p ) => p.provider !== 'wp_client'
	);
	return (
		<>
			<Card
				title={ __(
					'Google',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				status={ google.length ? 'pass' : 'off' }
				badge={ google.length ? connectedLabel() : notConnectedLabel() }
			>
				<TaskGoogle onSaved={ refresh } />
				{ caps.secrets && google.length > 0 && (
					<div className="bbai-settings__actions">
						{ google.map( ( g ) => (
							<Disconnect
								key={ g.method }
								kind="google"
								id={ g.method }
								label={ __(
									'Disconnect Google',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
								onDone={ refresh }
							/>
						) ) }
					</div>
				) }
			</Card>
			<Card
				title={ __(
					'AI service',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				status={ aiConfigured.length ? 'pass' : 'off' }
				badge={
					aiConfigured.length ? connectedLabel() : notConnectedLabel()
				}
			>
				<p className="description">
					{ __(
						'Switching keeps your history, rules and voice. Only new runs use the new provider.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				<TaskAi onSaved={ refresh } inSettings />
				{ ai.some( ( p ) => p.provider === 'compat' ) && (
					<CompatForm onSaved={ refresh } />
				) }
				{ removable.length > 0 && (
					<div className="bbai-settings__actions">
						{ removable.map( ( p ) => (
							<Disconnect
								key={ p.provider }
								kind="ai"
								id={ p.provider }
								label={ sprintf(
									/* translators: %s: last four characters of the key. */
									__(
										'Remove the key ending in %s',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									p.last4 || '****'
								) }
								onDone={ refresh }
							/>
						) ) }
					</div>
				) }
			</Card>
			<Card
				title={ __(
					'Access and logging',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				<Toggle
					k="allow_external_clients"
					label={ __(
						'Allow outside tools to use BuddyBot',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'Lets apps with a WordPress application password call BuddyBot on this site.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					warning={ __(
						'Turning this on gives more tools access to BuddyBot. Only do it if you use such a tool.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
				<Select
					k="log_level"
					label={ __(
						'How much to log',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'Logs never contain keys or post text.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					options={ [
						{
							value: 'error',
							label: __(
								'Errors only',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
						{
							value: 'warning',
							label: __(
								'Errors and warnings (default)',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
						{
							value: 'info',
							label: __(
								'Everything',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
					] }
				/>
				<p className="bbai-field-warning">
					{ __(
						'Logging more keeps more detail on your server for longer. Use it while fixing a problem, then switch back.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			</Card>
		</>
	);
}

export function connectionsStatus( ctx ) {
	const ai = ( ctx.connections.ai || [] ).filter(
		( p ) => p && p.configured
	).length;
	const google = ( ctx.connections.google || [] ).filter(
		( g ) => g && g.status === 'connected'
	).length;
	const n = ( ai > 0 ? 1 : 0 ) + ( google > 0 ? 1 : 0 );
	if ( ! n ) {
		return __(
			'Not connected',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return sprintf(
		/* translators: %d: number of connected services. */
		_n(
			'%d connected',
			'%d connected',
			n,
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		n
	);
}
