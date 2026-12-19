/**
 * Task 1: Welcome and data use (UIX-033). Data table, public-only statement, payload preview
 * (GET /consent/preview, server-built sample, no external request) and the consent checkbox
 * saved with POST /consent. Nothing else is requested before consent.
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, Modal, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { get, post } from '../../../api/client';
import TaskError from '../TaskError';
import { CONSENT_VERSION } from '../util';

/** Consent scope: AI providers and Google sources, excerpt-level payload (A-18b-2). */
export const CONSENT_BODY = {
	version: CONSENT_VERSION,
	granted: true,
	payload_level: 'excerpts',
	providers: [
		'anthropic',
		'openai',
		'gemini',
		'compat',
		'wp_client',
		'google_gsc',
		'google_ga4',
	],
	scopes: [ 'titles', 'excerpts', 'urls', 'gsc', 'ga4' ],
};

function rows() {
	const d = 'buddybot-ai-custom-ai-assistant-and-chat-agent';
	return [
		[
			__(
				'Search queries, impressions, clicks and position (from Search Console)',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Read from Google, stored on your site',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Finds topics people search for',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			__(
				'Visits and engagement for each page (from Google Analytics 4)',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Read from Google, stored on your site',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Shows which posts are losing readers',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			__(
				'Post titles and text, plus the numbers above',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'The AI service you choose, using your own key',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Needed to write suggestions',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			__(
				'Visitor IP addresses, user emails, comments, orders and drafts',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Never sent',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Not needed',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
	].map( ( r, i ) => ( { key: d + i, cells: r } ) );
}

function Preview( { onClose } ) {
	const [ state, setState ] = useState( { loading: true } );
	useEffect( () => {
		let live = true;
		get( '/consent/preview' ).then(
			( data ) => live && setState( { data } ),
			( error ) => live && setState( { error } )
		);
		return () => {
			live = false;
		};
	}, [] );
	let body = <Spinner />;
	if ( state.error ) {
		body = <TaskError error={ state.error } />;
	} else if ( state.data && ! state.data.payload ) {
		body = (
			<p>
				{ __(
					"No published posts yet, so there's no sample to show.",
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	} else if ( state.data ) {
		body = (
			<pre className="bbai-preview">
				<code>{ JSON.stringify( state.data.payload, null, 2 ) }</code>
			</pre>
		);
	}
	return (
		<Modal
			title={ __(
				'Exactly what is sent',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			onRequestClose={ onClose }
			className="bbai-modal bbai-modal--preview"
		>
			<p>
				{ __(
					'This sample uses one of your posts. Nothing has been sent. Personal details are removed before anything leaves your site.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			{ body }
		</Modal>
	);
}

export default function TaskConsent( { task, onSaved } ) {
	const [ agreed, setAgreed ] = useState( !! task.done );
	const [ preview, setPreview ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );

	const save = async () => {
		setSaving( true );
		setError( null );
		try {
			await post( '/consent', CONSENT_BODY );
			await onSaved();
		} catch ( e ) {
			setError( e );
		}
		setSaving( false );
	};

	return (
		<div className="bbai-task-body">
			<p>
				{ __(
					'BuddyBot reads your Google search data, compares it with your posts and suggests edits and new posts. Nothing is published or changed until you approve it.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<table className="widefat striped">
				<thead>
					<tr>
						<th scope="col">
							{ __(
								'Data',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
						<th scope="col">
							{ __(
								'Goes to',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
						<th scope="col">
							{ __(
								'Why',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ rows().map( ( r ) => (
						<tr key={ r.key }>
							<td>{ r.cells[ 0 ] }</td>
							<td>{ r.cells[ 1 ] }</td>
							<td>{ r.cells[ 2 ] }</td>
						</tr>
					) ) }
				</tbody>
			</table>
			<p>
				<strong>
					{ __(
						'Only published, public posts are analysed. Drafts, private posts and password-protected posts are never sent.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</strong>
			</p>
			<p>
				<Button
					variant="secondary"
					onClick={ () => setPreview( true ) }
				>
					{ __(
						'See exactly what is sent',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</p>
			{ preview && <Preview onClose={ () => setPreview( false ) } /> }
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'I agree that post text is sent to the AI service I choose. I can disconnect and delete my stored data in Settings at any time.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				checked={ agreed }
				onChange={ setAgreed }
			/>
			<TaskError error={ error } onRetry={ save } />
			<div className="bbai-actions">
				<Button
					variant="primary"
					onClick={ save }
					disabled={ ! agreed || saving }
					isBusy={ saving }
				>
					{ __(
						'Save and continue',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
		</div>
	);
}
