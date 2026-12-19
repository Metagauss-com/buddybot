/**
 * One notice row (drawer, Notifications tab, Needs you cards). Unread is a text tag, never
 * colour alone. Manual tasks show numbered steps, why, a same-site admin link and
 * "Mark as done"; users without edit rights get the D-122 ask-an-editor line.
 */
import { Button, Icon } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { useToast } from '../../shell/Toasts';
import { categoryInfo, safeAdminLink, timeAgo, typeLabel } from './util';

export function ManualTask( { notice, adminUrl } ) {
	const steps = Array.isArray( notice.steps ) ? notice.steps : [];
	const link = safeAdminLink( notice.link, adminUrl );
	if ( ! steps.length ) {
		return (
			<p className="bbai-notice__ask">
				{ __(
					'Ask an editor of this post to do this step.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	}
	return (
		<div className="bbai-notice__task">
			<ol className="bbai-notice__steps">
				{ steps.map( ( step, i ) => (
					<li key={ i }>{ String( step ) }</li>
				) ) }
			</ol>
			{ notice.why ? (
				<details className="bbai-notice__why">
					<summary>
						{ __(
							'Why this is manual',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</summary>
					<p>{ String( notice.why ) }</p>
				</details>
			) : null }
			{ link ? (
				<p>
					<a href={ link }>
						{ __(
							'Go to the post',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</a>
				</p>
			) : null }
		</div>
	);
}

export default function NoticeItem( {
	notice,
	headingLevel = 3,
	compact = false,
	variant = '',
} ) {
	const adminUrl = useSelect(
		( select ) => select( STORE_NAME ).getBoot().adminUrl || '',
		[]
	);
	const { noticeOp } = useDispatch( STORE_NAME );
	const toast = useToast();
	const H = `h${ headingLevel }`;
	const isTask = notice.type === 'manual_task';
	// Task card (DQ-19): the Needs you card already names the type, so the meta line
	// drops it.
	const asTask = variant === 'task';
	const link = isTask ? '' : safeAdminLink( notice.link, adminUrl );
	const cat = categoryInfo( notice.category );

	const run = async ( op ) => {
		const out = await noticeOp( notice.id, op );
		if ( ! out || ! out.ok ) {
			toast(
				( out && out.error && out.error.message ) ||
					__(
						"Couldn't update the notification.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
				{ status: 'error' }
			);
			return;
		}
		if ( op === 'complete' ) {
			toast(
				__(
					'Marked as done.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				)
			);
		}
	};

	return (
		<li
			className={ `bbai-notice${ asTask ? ' bbai-notice--task' : '' }${
				notice.read ? '' : ' is-unread'
			}` }
			data-id={ notice.id }
		>
			<p className="bbai-notice__meta">
				{ ! asTask && (
					<span
						className={ `bbai-notice__cat bbai-notice__cat--${ cat.key }` }
					>
						<Icon icon={ cat.icon } size={ 16 } />
						<span className="screen-reader-text">
							{ cat.label }
						</span>
					</span>
				) }
				{ ! asTask && (
					<span className="bbai-notice__type">
						{ typeLabel( notice.type ) }
					</span>
				) }
				{ ! notice.read && (
					<span className="bbai-notice__tag">
						{ __(
							'Unread',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</span>
				) }
				<span className="bbai-notice__time">
					{ timeAgo( notice.created_gmt ) }
				</span>
			</p>
			<H className="bbai-notice__title">
				{ link ? (
					<a href={ link }>{ String( notice.title || '' ) }</a>
				) : (
					String( notice.title || '' )
				) }
			</H>
			{ notice.body ? (
				<p className="bbai-notice__body">{ String( notice.body ) }</p>
			) : null }
			{ isTask && ! notice.done && ! compact && (
				<ManualTask notice={ notice } adminUrl={ adminUrl } />
			) }
			<div className="bbai-notice__actions">
				{ isTask && ! notice.done && (
					<Button
						variant="secondary"
						size="compact"
						onClick={ () => run( 'complete' ) }
					>
						{ __(
							'Mark as done',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				) }
				<Button
					variant="link"
					onClick={ () => run( notice.read ? 'unread' : 'read' ) }
				>
					{ notice.read
						? __(
								'Mark as unread',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							)
						: __(
								'Mark as read',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
				</Button>
				<Button variant="link" onClick={ () => run( 'dismiss' ) }>
					{ __(
						'Dismiss',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
		</li>
	);
}
