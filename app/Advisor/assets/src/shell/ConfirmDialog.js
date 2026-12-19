/**
 * Confirm dialog (WP-18c; reused by 18d/WP-19): core Modal (focus trap, Esc) with a
 * secondary Cancel and one confirm button. Destructive confirms are not primary-blue.
 */
import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import useOverlayFlag from './overlay';

/**
 * @param {Object}   props
 * @param {string}   props.title         Title.
 * @param {string}   props.confirmLabel  Confirm button text.
 * @param {Function} props.onConfirm     Confirm.
 * @param {Function} props.onCancel      Cancel / close.
 * @param {boolean}  props.isBusy        Request running.
 * @param {boolean}  props.isDestructive Destructive action.
 * @param {boolean}  props.isDisabled    Confirm unavailable (WP-19a typed confirmation).
 * @param {string}   props.describedBy   Id of the text that explains why it is disabled.
 * @param {string}   props.size          Frame width class: small (480 px, default) or medium (640 px).
 * @param {Element}  props.children      Body.
 * @return {Element} Dialog.
 */
export default function ConfirmDialog( {
	title,
	confirmLabel,
	onConfirm,
	onCancel,
	isBusy = false,
	isDestructive = false,
	isDisabled = false,
	describedBy,
	size = 'small',
	children,
} ) {
	useOverlayFlag( true );
	return (
		<Modal
			title={ title }
			onRequestClose={ onCancel }
			className={ `bbai-confirm bbai-modal bbai-modal--${ size }` }
		>
			<div className="bbai-confirm__body">{ children }</div>
			<div className="bbai-confirm__actions">
				<Button variant="tertiary" onClick={ onCancel }>
					{ __(
						'Cancel',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
				<Button
					variant="secondary"
					isDestructive={ isDestructive }
					isBusy={ isBusy }
					disabled={ isBusy || isDisabled }
					aria-describedby={ describedBy }
					onClick={ onConfirm }
				>
					{ confirmLabel }
				</Button>
			</div>
		</Modal>
	);
}
