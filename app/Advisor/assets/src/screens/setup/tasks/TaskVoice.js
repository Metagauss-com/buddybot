/**
 * Task 4: Voice and tone. Guidelines (the voice profile `summary`, max 500 characters: the
 * profile schema caps it there; A-18b-5), tone (formality, humour) and "speak to the reader as
 * you" saved with PUT /voice, then POST /onboarding/voice. "Learn from my posts" calls
 * POST /voice/redetect and is locked until an AI service is connected.
 */
import { useEffect, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	Button,
	CheckboxControl,
	SelectControl,
	TextareaControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../../store';
import { post, put } from '../../../api/client';
import TaskError from '../TaskError';

export const GUIDELINES_MAX = 500;

export function formalities() {
	return [
		{
			value: 'casual',
			label: __(
				'Casual',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			value: 'conversational',
			label: __(
				'Conversational',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			value: 'neutral',
			label: __(
				'Neutral',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			value: 'professional',
			label: __(
				'Professional',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			value: 'formal',
			label: __(
				'Formal',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
	];
}

export function humours() {
	return [
		{
			value: 'none',
			label: __(
				'No humour',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			value: 'light',
			label: __(
				'Light humour',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			value: 'frequent',
			label: __(
				'Frequent humour',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
	];
}

export default function TaskVoice( { onboarding, onSaved } ) {
	const voice = useSelect(
		( select ) => select( STORE_NAME ).getVoice(),
		[]
	);
	const { fetchVoice } = useDispatch( STORE_NAME );
	const [ form, setForm ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ learning, setLearning ] = useState( false );
	const aiDone = !! ( onboarding.by_id && onboarding.by_id.ai );

	useEffect( () => {
		fetchVoice();
	}, [ fetchVoice ] );

	useEffect( () => {
		if ( form || ( voice.isLoading && ! voice.data ) ) {
			return;
		}
		const model = ( voice.data && voice.data.model ) || {};
		setForm( {
			summary: String( model.summary || '' ).slice( 0, GUIDELINES_MAX ),
			formality: model.formality || 'conversational',
			humour: model.humour || 'light',
			you: model.person === 'second',
		} );
	}, [ voice, form ] );

	if ( ! form ) {
		return null;
	}
	const set = ( k ) => ( v ) => setForm( { ...form, [ k ]: v } );

	const save = async () => {
		setBusy( true );
		setError( null );
		const fields = {
			summary: form.summary,
			formality: form.formality,
			humour: form.humour,
		};
		if ( form.you ) {
			fields.person = 'second';
		}
		try {
			await put( '/voice', {
				fields,
				locked_fields: Object.keys( fields ),
			} );
			await post( '/onboarding/voice', {} );
			await onSaved();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};

	const learn = async () => {
		setError( null );
		try {
			// The server wants the estimate of a fresh dry run before it starts any AI run (H-01).
			const est = await post( '/runs', { mode: 'dry_run' } );
			await post( '/voice/redetect', { estimate_id: est.estimate_id } );
			setLearning( true );
		} catch ( e ) {
			setError( e );
		}
	};

	return (
		<div className="bbai-task-body">
			<p>
				{ __(
					'Tell BuddyBot how you write, or let it learn from your best posts. Every suggestion follows this.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __(
					'Guidelines',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ sprintf(
					/* translators: 1: characters used, 2: maximum characters. */
					__(
						'Plain language is fine. The AI reads this for every draft. %1$d of %2$d characters.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					form.summary.length,
					GUIDELINES_MAX
				) }
				value={ form.summary }
				maxLength={ GUIDELINES_MAX }
				onChange={ ( v ) =>
					set( 'summary' )( String( v ).slice( 0, GUIDELINES_MAX ) )
				}
			/>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __(
					'Tone',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				value={ form.formality }
				options={ formalities() }
				onChange={ set( 'formality' ) }
			/>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __(
					'Humour',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				value={ form.humour }
				options={ humours() }
				onChange={ set( 'humour' ) }
			/>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'Address the reader as "you"',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				checked={ form.you }
				onChange={ set( 'you' ) }
			/>
			<TaskError error={ error } onRetry={ save } />
			<div className="bbai-actions">
				<Button
					variant="primary"
					onClick={ save }
					disabled={ busy }
					isBusy={ busy }
				>
					{ __(
						'Save and continue',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
				<Button
					variant="secondary"
					onClick={ learn }
					disabled={ ! aiDone || learning }
					aria-describedby={
						aiDone ? undefined : 'bbai-learn-locked'
					}
				>
					{ __(
						'Learn from my posts',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
			{ ! aiDone && (
				<p id="bbai-learn-locked" className="description">
					{ __(
						'Connect an AI service (step 3) to use this button, or type your own guidelines.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ learning && (
				<p role="status">
					{ __(
						'BuddyBot is reading your posts. The guidelines update when it finishes.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
		</div>
	);
}
