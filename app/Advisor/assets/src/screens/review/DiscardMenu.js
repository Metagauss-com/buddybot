/**
 * Discard menu (WP-19c, UIX-053): three modes with one-line help (09b r.discard.*_desc).
 * "Discard this idea" acts on its own click (undo window after); "Discard permanently" opens a
 * confirm with reason chips; "Regenerate" opens the regenerate dialog. `d` only opens the menu.
 */
import { DropdownMenu, MenuGroup, MenuItem } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ConfirmDialog } from '../../shell';
import ReasonChips from './ReasonChips';
import { PERM_REASONS } from './decisions';

/**
 * Permanent discard confirm (09b d.discard_perm) with reason chips.
 *
 * @param {Object}   props
 * @param {string}   props.title     Suggestion title.
 * @param {boolean}  props.isBusy    In flight.
 * @param {Function} props.onConfirm Called with the reason code.
 * @param {Function} props.onCancel  Close.
 * @return {Element} Dialog.
 */
export function PermanentDialog( { title, isBusy, onConfirm, onCancel } ) {
	const [ reason, setReason ] = useState( [] );
	return (
		<ConfirmDialog
			title={ __(
				'Discard permanently?',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			confirmLabel={ __(
				'Discard permanently',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			isDestructive
			isBusy={ isBusy }
			onCancel={ onCancel }
			onConfirm={ () => onConfirm( reason[ 0 ] || 'other' ) }
		>
			<p>
				{ sprintf(
					/* translators: %1$s: suggestion title. */
					__(
						'"%1$s" will never be suggested again. You can still restore it later in Settings, Content rules.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					title
				) }
			</p>
			<ReasonChips
				legend={ __(
					'Why? (optional)',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				legendId="bbai-perm-legend"
				options={ PERM_REASONS() }
				value={ reason }
				onChange={ setReason }
				help={ __(
					'Reasons teach the automator what to avoid next time.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			/>
		</ConfirmDialog>
	);
}

export default function DiscardMenu( {
	open,
	onToggle,
	disabled,
	describedBy,
	onRegenerate,
	onIdea,
	onPermanent,
} ) {
	return (
		<DropdownMenu
			icon="trash"
			text={ __(
				'Discard',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			label={ __(
				'Discard',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			open={ open }
			onToggle={ onToggle }
			className="bbai-discard"
			toggleProps={ {
				variant: 'secondary',
				disabled,
				accessibleWhenDisabled: true,
				'aria-describedby': describedBy,
				showTooltip: false,
			} }
		>
			{ ( { onClose } ) => (
				<MenuGroup>
					<MenuItem
						info={ __(
							'Keeps the topic and tries again.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						onClick={ () => {
							onClose();
							onRegenerate();
						} }
					>
						{ __(
							'Regenerate with different ideas',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</MenuItem>
					<MenuItem
						info={ __(
							'Removes it. It may come back if your data changes.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						onClick={ () => {
							onClose();
							onIdea();
						} }
					>
						{ __(
							'Discard this idea',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</MenuItem>
					<MenuItem
						isDestructive
						info={ __(
							'Removes it. The automator will never suggest it again.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						onClick={ () => {
							onClose();
							onPermanent();
						} }
					>
						{ __(
							'Discard permanently',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</MenuItem>
				</MenuGroup>
			) }
		</DropdownMenu>
	);
}
