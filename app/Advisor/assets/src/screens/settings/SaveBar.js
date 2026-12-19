/**
 * Sticky save bar (SRS 09 4.4): role region, status text in a polite live region, Discard and
 * Save disabled while nothing changed.
 */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function SaveBar( { dirty, saving, onSave, onDiscard } ) {
	let text = __(
		'All changes saved',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
	if ( saving ) {
		text = __(
			'Saving…',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	} else if ( dirty ) {
		text = __(
			'You have unsaved changes',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return (
		<div
			className="bbai-savebar"
			data-bbai-tour="savebar"
			role="region"
			aria-label={ __(
				'Save changes',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			<p className="bbai-savebar__text" aria-live="polite">
				{ text }
			</p>
			<div className="bbai-savebar__actions">
				<Button
					variant="secondary"
					onClick={ onDiscard }
					disabled={ ! dirty || saving }
				>
					{ __(
						'Discard changes',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
				<Button
					variant="primary"
					onClick={ onSave }
					disabled={ ! dirty || saving }
					isBusy={ saving }
				>
					{ __(
						'Save changes',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
		</div>
	);
}
