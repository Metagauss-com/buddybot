/**
 * Undo an applied change (WP-19c, 07 SUG-054): secondary "Undo this change" with a confirm,
 * POST /undo {confirm:true}; reasons from `can_undo.code` when it is not possible. New-post
 * drafts are not undoable (D-111); manual tasks have no undo (H-22).
 */
import { Button } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { ConfirmDialog, useToast } from '../../shell';
import { code, errorText, undoApplied } from './decisions';

/**
 * Text for an undo refusal code.
 *
 * @param {string} c        Code (no bbai_ prefix).
 * @param {string} fallback Server or default text.
 * @return {string} Text.
 */
export function undoReason( c, fallback ) {
	if ( c === 'undo_expired' ) {
		return __(
			'The 30-day undo window has passed.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	if ( c === 'post_changed_since_apply' ) {
		return __(
			"The post was edited after the change, so it cannot be undone automatically. Use the post's revisions instead.",
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	if ( c === 'post_locked' ) {
		return __(
			'Someone is editing this post. Try again when they are done.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return fallback;
}

export default function UndoApplied( { id, item, onDone } ) {
	const { fetchDetail } = useDispatch( STORE_NAME );
	const toast = useToast();
	const [ open, setOpen ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const trigger = useRef( null );
	if ( item.type === 'manual_task' ) {
		return null;
	}
	if ( item.type === 'new_post' ) {
		return (
			<p className="bbai-review__undo-note">
				{ __(
					'Move the draft to the trash to remove it.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	}
	const can = item.can_undo || {};
	if ( ! can.ok ) {
		return (
			<p className="bbai-review__undo-note">
				{ undoReason(
					String( can.code || '' ),
					__(
						'This change cannot be undone here.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				) }
			</p>
		);
	}
	const close = () => {
		setOpen( false );
		if ( trigger.current ) {
			trigger.current.focus();
		}
	};
	const confirm = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		const res = await undoApplied( id );
		setBusy( false );
		setOpen( false );
		if ( res.ok ) {
			toast(
				__(
					'Change undone. The post is back as it was before.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				{ status: 'success' }
			);
			( res.data.warnings || [] ).forEach( ( w ) =>
				toast( String( w ), { status: 'warning' } )
			);
		} else {
			toast(
				undoReason(
					code( res.error ),
					errorText(
						res.error,
						__(
							'The change could not be undone. Nothing on your site was changed.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						)
					)
				),
				{ status: 'error' }
			);
		}
		await fetchDetail( id );
		if ( onDone ) {
			onDone();
		}
	};
	return (
		<>
			<Button
				ref={ trigger }
				variant="secondary"
				onClick={ () => setOpen( true ) }
			>
				{ __(
					'Undo this change',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			{ open && (
				<ConfirmDialog
					title={ __(
						'Undo this change?',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					confirmLabel={ __(
						'Undo this change',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					isBusy={ busy }
					onCancel={ close }
					onConfirm={ confirm }
				>
					<p>
						{ __(
							'BuddyBot restores the post as it was before the change. A new revision is saved.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				</ConfirmDialog>
			) }
		</>
	);
}
