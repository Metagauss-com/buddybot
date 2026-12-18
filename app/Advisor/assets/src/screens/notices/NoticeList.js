/**
 * Notifications tab (UIX-041): filters All / Unread / Manual steps, cursor "Load more",
 * rows with actions, done manual tasks in a collapsed Done list.
 * "Manual steps" = `group=needs_you` filtered to `manual_task` on the client (the route has
 * no type filter).
 */
import { useEffect } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { EmptyState, Skeleton } from '../../shell';
import useUrlState from '../../shell/useUrlState';
import NoticeItem from './NoticeItem';

const FILTERS = [ 'all', 'unread', 'manual' ];

/**
 * Query for a filter.
 *
 * @param {string} filter Filter.
 * @return {Object} Query args.
 */
export function filterQuery( filter ) {
	if ( filter === 'unread' ) {
		return { unread_only: true };
	}
	if ( filter === 'manual' ) {
		return { group: 'needs_you' };
	}
	return {};
}

export default function NoticeList() {
	const [ filter, setFilter ] = useUrlState( 'filter', FILTERS, 'all' );
	const list = useSelect(
		( select ) => select( STORE_NAME ).getNotices( 'tab' ),
		[]
	);
	const { fetchNotices } = useDispatch( STORE_NAME );
	useEffect( () => {
		fetchNotices( 'tab', filterQuery( filter ) );
	}, [ filter, fetchNotices ] );

	const labels = {
		all: __( 'All', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		unread: __(
			'Unread',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		manual: __(
			'Manual steps',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	};
	let items = list.items;
	if ( filter === 'manual' ) {
		items = items.filter( ( n ) => n.type === 'manual_task' );
	}
	if ( filter === 'unread' ) {
		items = items.filter( ( n ) => ! n.read );
	}
	const open = items.filter(
		( n ) => ! ( n.type === 'manual_task' && n.done )
	);
	const done = items.filter( ( n ) => n.type === 'manual_task' && n.done );

	let body;
	if ( list.error && ! list.items.length ) {
		body = (
			<Notice status="error" isDismissible={ false }>
				<p>
					{ __(
						'Could not load your notifications.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				<Button
					variant="secondary"
					onClick={ () =>
						fetchNotices( 'tab', filterQuery( filter ) )
					}
				>
					{ __(
						'Try again',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</Notice>
		);
	} else if ( list.isLoading && ! list.items.length ) {
		body = <Skeleton />;
	} else if ( ! open.length && ! done.length ) {
		body = (
			<EmptyState
				icon="bell"
				title={ __(
					'You are up to date.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			/>
		);
	} else {
		body = (
			<>
				{ open.length > 0 && (
					<ul className="bbai-notices">
						{ open.map( ( n ) => (
							<NoticeItem key={ n.id } notice={ n } />
						) ) }
					</ul>
				) }
				{ done.length > 0 && (
					<details className="bbai-notices__done">
						<summary>
							{ sprintf(
								/* translators: %d: number of finished manual steps. */
								__(
									'Done (%d)',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								done.length
							) }
						</summary>
						<ul className="bbai-notices">
							{ done.map( ( n ) => (
								<NoticeItem key={ n.id } notice={ n } />
							) ) }
						</ul>
					</details>
				) }
			</>
		);
	}

	return (
		<div className="bbai-notices-tab">
			<h2>
				{ __(
					'Notifications',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			<div
				className="bbai-filters"
				role="group"
				aria-label={ __(
					'Filter notifications',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				{ FILTERS.map( ( f ) => (
					<Button
						key={ f }
						variant={ f === filter ? 'secondary' : 'tertiary' }
						aria-pressed={ f === filter }
						onClick={ () => setFilter( f ) }
					>
						{ labels[ f ] }
					</Button>
				) ) }
			</div>
			{ body }
			{ list.cursor > 0 && list.items.length > 0 && (
				<Button
					variant="secondary"
					isBusy={ list.isLoading }
					disabled={ list.isLoading }
					onClick={ () =>
						fetchNotices( 'tab', filterQuery( filter ), true )
					}
				>
					{ __(
						'Load more',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			) }
		</div>
	);
}
