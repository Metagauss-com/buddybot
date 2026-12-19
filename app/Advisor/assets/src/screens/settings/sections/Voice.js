/**
 * Voice and tone (section id `voice`). Same fields as setup task 4 (A-18b-5): guidelines =
 * voice `summary` (max 500), formality and humour selects, "you" toggle (person second); saved
 * with PUT /voice (locked fields). "Learn again" = POST /voice/redetect. Sample preview has no
 * route: not rendered (gap).
 */
import { useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { post } from '../../../api/client';
import TaskError from '../../setup/TaskError';
import {
	GUIDELINES_MAX,
	formalities,
	humours,
} from '../../setup/tasks/TaskVoice';
import { Select, TextArea, Toggle, useDraft } from '../fields';

export default function Voice() {
	const { value, store } = useDraft();
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ done, setDone ] = useState( false );
	const summary = String( value( 'voice.summary' ) || '' );
	const relearn = async () => {
		setBusy( true );
		setError( null );
		setDone( false );
		try {
			// The server wants the estimate of a fresh dry run before it starts any AI run (H-01).
			const est = await post( '/runs', { mode: 'dry_run' } );
			await post( '/voice/redetect', { estimate_id: est.estimate_id } );
			setDone( true );
			store.fetchVoice();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};
	return (
		<>
			<TextArea
				k="voice.summary"
				maxLength={ GUIDELINES_MAX }
				label={ __(
					'Guidelines',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ sprintf(
					/* translators: 1: characters used, 2: maximum. */
					__(
						'Plain language is fine. The AI reads this for every draft. %1$d of %2$d characters.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					summary.length,
					GUIDELINES_MAX
				) }
			/>
			<Select
				k="voice.formality"
				label={ __(
					'Tone',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				options={ formalities() }
			/>
			<Select
				k="voice.humour"
				label={ __(
					'Humour',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				options={ humours() }
			/>
			<Toggle
				k="voice.you"
				label={ __(
					'Speak to the reader as "you"',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			/>
			<div className="bbai-field">
				<Button
					variant="secondary"
					onClick={ relearn }
					isBusy={ busy }
					disabled={ busy }
				>
					{ __(
						'Learn again from my posts',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
				<p className="description">
					{ __(
						'This uses a small amount of your AI budget.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				<p role="status">
					{ done &&
						__(
							'BuddyBot is reading your posts again. Fields you set yourself stay as they are.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
				</p>
				<TaskError error={ error } />
			</div>
		</>
	);
}

export function voiceStatus( ctx ) {
	const model = ( ctx.voice && ctx.voice.model ) || {};
	const words = String( model.summary || '' )
		.trim()
		.split( /\s+/ )
		.filter( Boolean ).length;
	if ( ! words ) {
		return __(
			'No guidelines yet',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return sprintf(
		/* translators: %d: number of words. */
		_n(
			'%d word',
			'%d words',
			words,
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		words
	);
}
