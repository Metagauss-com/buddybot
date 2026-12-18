/**
 * Bulk discard dialog (WP-19a, D-032, SUG-152): 09b d.bulk_discard with the count, mode
 * "Discard these ideas" (idea, default) / "Discard permanently" (permanent), optional reason,
 * and for permanent a typed, case-sensitive DISCARD before the confirm button is enabled.
 * `confirm:true` and `confirmation:"DISCARD"` are sent only for permanent. No undo for bulk.
 */
import {
	RadioControl,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import ConfirmDialog from '../../shell/ConfirmDialog';
import { REASONS, reasonLabel } from './util';

export const CONFIRM_WORD = 'DISCARD';

/**
 * Request body for POST /suggestions/bulk-discard.
 *
 * @param {number[]} ids    Ids.
 * @param {string}   mode   idea|permanent.
 * @param {string}   reason Reason code or ''.
 * @return {Object} Body.
 */
export function bulkBody( ids, mode, reason ) {
	const body = { ids, mode };
	if ( reason ) {
		body.reason_code = reason;
	}
	if ( mode === 'permanent' ) {
		body.confirm = true;
		body.confirmation = CONFIRM_WORD;
	}
	return body;
}

export default function BulkDiscardDialog( {
	count,
	isBusy,
	onConfirm,
	onCancel,
} ) {
	const [ mode, setMode ] = useState( 'idea' );
	const [ reason, setReason ] = useState( '' );
	const [ typed, setTyped ] = useState( '' );
	const blocked = mode === 'permanent' && typed !== CONFIRM_WORD;
	return (
		<ConfirmDialog
			title={ sprintf(
				/* translators: %d: number of suggestions. */
				_n(
					'Discard %d suggestion?',
					'Discard %d suggestions?',
					count,
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				count
			) }
			confirmLabel={ __(
				'Discard suggestions',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			isDestructive
			isBusy={ isBusy }
			isDisabled={ blocked }
			describedBy={ blocked ? 'bbai-bulk-why' : undefined }
			onCancel={ onCancel }
			onConfirm={ () => onConfirm( mode, reason ) }
		>
			<p>
				{ __(
					'They disappear from your queue. They may come back if your data changes.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<RadioControl
				label={ __(
					'How to discard',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				selected={ mode }
				options={ [
					{
						value: 'idea',
						label: __(
							'Discard these ideas',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
					{
						value: 'permanent',
						label: __(
							'Discard permanently',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
				] }
				onChange={ ( v ) => {
					setMode( v );
					setTyped( '' );
				} }
			/>
			{ mode === 'permanent' && (
				<p>
					{ __(
						'BuddyBot will never suggest these again for the same posts.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __(
					'Why? (optional)',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'Reasons teach BuddyBot what to avoid next time.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				value={ reason }
				options={ [
					{
						value: '',
						label: __(
							'No reason',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
					...REASONS.map( ( r ) => ( {
						value: r,
						label: reasonLabel( r ),
					} ) ),
				] }
				onChange={ setReason }
			/>
			{ mode === 'permanent' && (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __(
						'Type DISCARD to confirm',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ typed }
					autoComplete="off"
					aria-describedby="bbai-bulk-why"
					onChange={ setTyped }
				/>
			) }
			{ mode === 'permanent' && (
				<p id="bbai-bulk-why" className="description">
					{ blocked
						? __(
								'The Discard button turns on when you type DISCARD in capital letters.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							)
						: __(
								'You can now discard these suggestions.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
				</p>
			) }
			<p className="description">
				{ __(
					'There is no undo for a bulk discard. Discarded ideas stay in Settings, Discarded ideas, where you can restore them.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		</ConfirmDialog>
	);
}
