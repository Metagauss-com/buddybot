/**
 * Bell and drawer (SRS 09 section 5, UIX-080). The admin bar node `#wp-admin-bar-bbai-bell`
 * becomes a button (aria-expanded) that opens the drawer; its text follows the shared unread
 * value (UIX-042). Without the node (tests, other contexts) nothing is attached.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import { STORE_NAME } from '../../store';
import Drawer from '../../shell/Drawer';
import { useToast } from '../../shell/Toasts';
import NoticeItem from './NoticeItem';
import { adminBarText, bellLabel } from './util';

export const BELL_SELECTOR = '#wp-admin-bar-bbai-bell > .ab-item';

export function DrawerBody( { onClose } ) {
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	const list = useSelect(
		( select ) => select( STORE_NAME ).getNotices( 'drawer' ),
		[]
	);
	const unread = useSelect(
		( select ) => select( STORE_NAME ).getUnread(),
		[]
	);
	const { fetchNotices, markAllRead, undoMarkAllRead } =
		useDispatch( STORE_NAME );
	const toast = useToast();
	useEffect( () => {
		fetchNotices( 'drawer', { per_page: 20 } );
	}, [ fetchNotices ] );

	const onMarkAll = async () => {
		const out = await markAllRead();
		if ( ! out.ok ) {
			toast( out.error.message, { status: 'error' } );
			return;
		}
		toast(
			__(
				'All notifications are marked as read.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			{
				actions: out.ids.length
					? [
							{
								label: __(
									'Undo',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								onClick: () => undoMarkAllRead( out.ids ),
							},
						]
					: [],
			}
		);
	};

	const viewAll = addQueryArgs( ( boot.adminUrl || '' ) + 'admin.php', {
		page: 'bbai',
		tab: 'notifications',
	} );
	const groups = [
		[
			'needs_you',
			__( 'Needs you', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		],
		[
			'fyi',
			__(
				'For your information',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
	];
	return (
		<>
			<div className="bbai-drawer__head">
				<h2 id="bbai-drawer-title">
					{ __(
						'Notifications',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</h2>
				<Button
					variant="tertiary"
					onClick={ onMarkAll }
					disabled={ unread === 0 }
				>
					{ __(
						'Mark all as read',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
				<Button variant="tertiary" onClick={ onClose }>
					{ __(
						'Close',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
			<div className="bbai-drawer__body">
				{ list.isLoading && ! list.items.length && (
					<p role="status">
						{ __(
							'Loading notifications…',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				) }
				{ list.error && (
					<p>
						{ __(
							'Could not load your notifications.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				) }
				{ ! list.isLoading && ! list.error && ! list.items.length && (
					<p>
						{ __(
							'You are up to date.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				) }
				{ groups.map( ( [ key, title ] ) => {
					const items = list.items.filter( ( n ) =>
						key === 'needs_you'
							? n.group === 'needs_you'
							: n.group !== 'needs_you'
					);
					return items.length ? (
						<section key={ key } className="bbai-drawer__group">
							<h3>{ title }</h3>
							<ul className="bbai-notices">
								{ items.map( ( n ) => (
									<NoticeItem
										key={ n.id }
										notice={ n }
										headingLevel={ 4 }
										compact
									/>
								) ) }
							</ul>
						</section>
					) : null;
				} ) }
			</div>
			<div className="bbai-drawer__foot">
				<a href={ viewAll }>
					{ __(
						'View all notifications',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</a>
			</div>
		</>
	);
}

/**
 * Attaches to the admin bar bell, keeps its text in step and renders the drawer.
 *
 * @param {Object}   props     Props.
 * @param {Document} props.doc Document (tests).
 * @return {Element|null} Drawer.
 */
export default function NoticeBell( { doc = document } ) {
	const [ bell, setBell ] = useState( null );
	const [ isOpen, setOpen ] = useState( false );
	const unread = useSelect(
		( select ) => select( STORE_NAME ).getUnread(),
		[]
	);
	const known = useSelect(
		( select ) => select( STORE_NAME ).hasUnread(),
		[]
	);
	const { fetchUnreadCount } = useDispatch( STORE_NAME );

	useEffect( () => {
		const node = doc.querySelector( BELL_SELECTOR );
		if ( ! node ) {
			return undefined;
		}
		setBell( node );
		node.setAttribute( 'role', 'button' );
		node.setAttribute( 'aria-haspopup', 'dialog' );
		node.setAttribute( 'aria-expanded', 'false' );
		node.setAttribute( 'data-bbai-tour', 'bell' );
		const open = ( event ) => {
			event.preventDefault();
			setOpen( true );
		};
		const onKey = ( event ) => {
			if ( event.key === ' ' ) {
				open( event );
			}
		};
		node.addEventListener( 'click', open );
		node.addEventListener( 'keydown', onKey );
		fetchUnreadCount();
		return () => {
			node.removeEventListener( 'click', open );
			node.removeEventListener( 'keydown', onKey );
		};
	}, [ doc, fetchUnreadCount ] );

	useEffect( () => {
		if ( ! bell ) {
			return;
		}
		bell.setAttribute( 'aria-expanded', isOpen ? 'true' : 'false' );
	}, [ bell, isOpen ] );

	useEffect( () => {
		if ( ! bell || ! known ) {
			return;
		}
		bell.setAttribute( 'aria-label', bellLabel( unread ) );
		bell.setAttribute( 'title', adminBarText( unread ) );
		// PHP renders a count badge (AdminBar); keep it in step and the label plain.
		const badge = bell.querySelector( '.bbai-bell__count' );
		const sr = bell.querySelector( '.screen-reader-text' );
		if ( badge && unread > 0 ) {
			badge.textContent = unread > 99 ? '99+' : String( unread );
			if ( sr ) {
				sr.textContent = adminBarText( unread );
			}
			return;
		}
		if ( badge ) {
			badge.remove();
			if ( sr ) {
				sr.remove();
			}
		}
		const label = bell.querySelector( '.ab-label' );
		if ( label ) {
			label.textContent = adminBarText( unread );
		}
	}, [ bell, unread, known ] );

	const close = useCallback( () => setOpen( false ), [] );
	if ( ! bell ) {
		return null;
	}
	return (
		<Drawer
			isOpen={ isOpen }
			onClose={ close }
			labelId="bbai-drawer-title"
			returnTo={ bell }
		>
			<DrawerBody onClose={ close } />
		</Drawer>
	);
}
