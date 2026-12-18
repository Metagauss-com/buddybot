/**
 * Apply confirm (WP-19c, UIX-052, D-013): 09b d.accept_edit / d.accept_new plus the rate note
 * (x.applyrate.warn, SUG-177) when the preview sends one. Nothing is applied without this click.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { ConfirmDialog } from '../../shell';

export default function ApplyDialog( {
	item,
	count,
	rateNote,
	isBusy,
	onConfirm,
	onCancel,
} ) {
	const isNew = item.type === 'new_post';
	const isTask = item.type === 'manual_task';
	const title = String( item.title || '' );
	let heading;
	let body;
	let label;
	if ( isTask ) {
		heading = __(
			'Mark this task as done?',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
		body = __(
			'You cannot undo this here.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
		label = __(
			'Mark as done',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	} else if ( isNew ) {
		heading = __(
			'Create a draft from this suggestion?',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
		body = sprintf(
			/* translators: %1$s: suggestion title. */
			__(
				'A draft post is created for %1$s. It is not published until you publish it.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			title
		);
		label = __(
			'Create draft',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	} else {
		heading = sprintf(
			/* translators: 1: number of changes, 2: post title. */
			_n(
				'Apply %1$d change to "%2$s"?',
				'Apply %1$d changes to "%2$s"?',
				count,
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			count,
			title
		);
		body = __(
			'The changes go live on the post now. A revision is saved first, so you can go back.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
		label = __(
			'Apply changes',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return (
		<ConfirmDialog
			title={ heading }
			confirmLabel={ label }
			onConfirm={ onConfirm }
			onCancel={ onCancel }
			isBusy={ isBusy }
		>
			<p>{ body }</p>
			{ rateNote && ! isTask && (
				<p className="bbai-review__rate-warn">{ rateNote }</p>
			) }
		</ConfirmDialog>
	);
}
