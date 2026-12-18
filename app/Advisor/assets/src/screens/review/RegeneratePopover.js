/**
 * Regenerate with different ideas (WP-19c, 07 SUG-090, 09b d.regen): reason chips (several)
 * and an optional note (max 300, sent to the AI provider). Rendered as a modal dialog (focus
 * trap, Esc returns focus) rather than an anchored popover. Nothing is sent until Regenerate.
 */
import { TextareaControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ConfirmDialog } from '../../shell';
import ReasonChips from './ReasonChips';
import { NOTE_MAX, REGEN_REASONS, cleanNote } from './decisions';

export default function RegeneratePopover( { isBusy, onConfirm, onCancel } ) {
	const [ reasons, setReasons ] = useState( [] );
	const [ note, setNote ] = useState( '' );
	return (
		<ConfirmDialog
			title={ __(
				'Regenerate this suggestion?',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			confirmLabel={ __(
				'Regenerate',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			isBusy={ isBusy }
			onCancel={ onCancel }
			onConfirm={ () => onConfirm( reasons, cleanNote( note ) ) }
		>
			<p>
				{ __(
					'The automator tries again using the same topic. This uses a small amount of your AI budget. Your current version is kept in the history.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<ReasonChips
				legend={ __(
					'What should change? (optional)',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				legendId="bbai-regen-legend"
				options={ REGEN_REASONS() }
				value={ reasons }
				onChange={ setReasons }
				multiple
			/>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __(
					'Note (optional)',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ sprintf(
					/* translators: 1: characters used, 2: limit. */
					__(
						'%1$d of %2$d characters. This note is sent to the AI provider.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					note.length,
					NOTE_MAX
				) }
				value={ note }
				maxLength={ NOTE_MAX }
				onChange={ ( v ) => setNote( cleanNote( v ) ) }
			/>
		</ConfirmDialog>
	);
}
