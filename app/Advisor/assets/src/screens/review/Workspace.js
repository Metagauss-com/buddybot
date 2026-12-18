/**
 * Review workspace frame (WP-19a, SRS 09 4.3): toolbar, three regions (queue list 280px,
 * canvas `#bbai-review-canvas` up to 820px, sidebar `#bbai-review-sidebar` 320px) and a status
 * bar. 19b fills the canvas and sidebar. At 782px and below the queue is an overlay (Drawer:
 * focus trap, Esc closes and returns focus to the list button).
 */
import { Button, Notice } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { getWithHeaders } from '../../api/client';
import { Drawer, EmptyState, RunProgress, Skeleton } from '../../shell';
import RunNow from '../overview/RunNow';
import { timeText } from '../logs/util';
import QueuePanel from './QueuePanel';
import Toolbar from './Toolbar';
import { useShortcut } from './useShortcuts';
import { queueQuery, setArgs } from './util';

/**
 * True while the viewport is at most `px` wide (matchMedia; false without it).
 *
 * @param {number} px Width.
 * @return {boolean} Narrow.
 */
export function useNarrow( px = 782 ) {
	const query = `(max-width: ${ px }px)`;
	const get = () =>
		typeof window.matchMedia === 'function' &&
		window.matchMedia( query ).matches;
	const [ narrow, setNarrow ] = useState( get );
	useEffect( () => {
		if ( typeof window.matchMedia !== 'function' ) {
			return undefined;
		}
		const mql = window.matchMedia( query );
		const on = () => setNarrow( mql.matches );
		mql.addEventListener( 'change', on );
		return () => mql.removeEventListener( 'change', on );
	}, [ query ] );
	return narrow;
}

export default function Workspace( {
	sort,
	listOpen,
	onToggleList,
	initialId,
	onOpenList,
	onShortcuts,
} ) {
	const { fetchSuggestions, setReview, fetchStatus } =
		useDispatch( STORE_NAME );
	const { list, review, status, running, caps } = useSelect( ( select ) => {
		const s = select( STORE_NAME );
		return {
			list: s.getSuggestions(),
			review: s.getReview(),
			status: s.getStatus(),
			running: s.isRunActive(),
			caps: s.getBoot().caps || {},
		};
	}, [] );
	const narrow = useNarrow();
	const [ overlay, setOverlay ] = useState( false );
	const [ anyTotal, setAnyTotal ] = useState( null );
	const [ reload, setReload ] = useState( 0 );
	const listButton = useRef( null );

	useEffect( () => {
		fetchSuggestions( queueQuery( sort ) );
	}, [ fetchSuggestions, sort, reload ] );

	const data = list.data || { items: [], total: 0 };
	const items = data.items || [];
	const loaded = !! list.data && ! list.isLoading;

	// Current id: the store, then the URL, then the first row.
	useEffect( () => {
		if ( ! loaded || review.current ) {
			return;
		}
		const first = initialId || ( items[ 0 ] && items[ 0 ].id ) || 0;
		if ( first ) {
			setReview( { current: first } );
			setArgs( { suggestion: first } );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per load.
	}, [ loaded ] );

	// Empty queue: is the site empty (first run) or all caught up?
	useEffect( () => {
		if ( loaded && items.length === 0 ) {
			getWithHeaders( '/suggestions', { per_page: 1 } )
				.then( ( { header } ) =>
					setAnyTotal( Number( header( 'X-WP-Total' ) ) || 0 )
				)
				.catch( () => setAnyTotal( 0 ) );
		}
	}, [ loaded, items.length ] );

	const current = review.current;
	const index = items.findIndex( ( r ) => r.id === current );
	const select = ( id ) => {
		setReview( { current: id } );
		setArgs( { suggestion: id } );
	};
	const move = ( step ) => {
		const next = items[ index + step ] || ( index < 0 ? items[ 0 ] : null );
		if ( next ) {
			select( next.id );
		}
	};
	const toggle = () => {
		if ( narrow ) {
			setOverlay( ! overlay );
		} else {
			onToggleList();
		}
	};

	useShortcut(
		'j',
		__(
			'Next suggestion',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		() => move( 1 )
	);
	useShortcut(
		'k',
		__(
			'Previous suggestion',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		() => move( -1 )
	);
	useShortcut(
		'[',
		__(
			'Show or hide the suggestion list',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		toggle
	);

	let queue;
	if ( list.isLoading && ! items.length ) {
		queue = (
			<div>
				<p>
					{ __(
						'Loading suggestions…',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				<Skeleton lines={ 5 } />
			</div>
		);
	} else if ( list.error ) {
		queue = (
			<Notice status="error" isDismissible={ false }>
				<p>{ list.error.message }</p>
				<Button
					variant="secondary"
					onClick={ () => {
						setReload( reload + 1 );
						fetchStatus();
					} }
				>
					{ __(
						'Retry',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</Notice>
		);
	} else if ( loaded && ! items.length ) {
		queue = (
			<p>
				{ __(
					'Nothing is waiting for review.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	} else {
		queue = (
			<QueuePanel
				items={ items }
				current={ current }
				onSelect={ ( id ) => {
					select( id );
					setOverlay( false );
				} }
				labelId="bbai-queue-title"
			/>
		);
	}

	const run = status.data ? status.data.active_run : null;
	let canvas = (
		<p className="bbai-review__placeholder">
			{ __(
				'Select a suggestion',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		</p>
	);
	if ( loaded && ! items.length && anyTotal !== null ) {
		if ( anyTotal > 0 ) {
			canvas = (
				<EmptyState
					icon="yes-alt"
					title={ __(
						'You are all caught up',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				>
					<p>
						{ run && run.next_scheduled_gmt
							? sprintf(
									/* translators: %s: date and time. */
									__(
										'BuddyBot looks for new ideas again on %s.',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									timeText( run.next_scheduled_gmt )
								)
							: __(
									'New suggestions appear here after the next run.',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
					</p>
				</EmptyState>
			);
		} else {
			let action = null;
			if ( running ) {
				action = <RunProgress runId={ run ? run.id : 0 } />;
			} else if ( caps.manage ) {
				action = <RunNow primary />;
			}
			canvas = (
				<EmptyState
					icon="lightbulb"
					title={ __(
						'No suggestions yet',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					action={ action }
				>
					<p>
						{ __(
							'Run BuddyBot to get your first ideas.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				</EmptyState>
			);
		}
	}

	const panel = (
		<>
			<h2 id="bbai-queue-title" className="bbai-review__list-title">
				{ __(
					'Suggestions to review',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			{ queue }
		</>
	);
	const pending = status.data ? Number( status.data.pending_review ) || 0 : 0;
	const showList = narrow ? false : listOpen;

	return (
		<div className={ `bbai-review${ showList ? '' : ' is-list-closed' }` }>
			<Toolbar
				listOpen={ narrow ? overlay : listOpen }
				onToggleList={ toggle }
				onPrev={ () => move( -1 ) }
				onNext={ () => move( 1 ) }
				position={ index + 1 }
				total={ items.length }
				status={ index >= 0 ? items[ index ].status : '' }
				isNarrow={ narrow }
				onOpenList={ onOpenList }
				onShortcuts={ onShortcuts }
				listButtonRef={ listButton }
			/>
			<div className="bbai-review__grid">
				{ showList && (
					<section
						className="bbai-review__list"
						aria-labelledby="bbai-queue-title"
					>
						{ panel }
					</section>
				) }
				<section
					id="bbai-review-canvas"
					className="bbai-review__canvas"
					aria-label={ __(
						'Suggestion',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				>
					{ canvas }
				</section>
				<aside
					id="bbai-review-sidebar"
					className="bbai-review__sidebar"
					aria-label={ __(
						'Details',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
			</div>
			<div className="bbai-review__statusbar">
				{ sprintf(
					/* translators: %d: suggestions waiting. */
					_n(
						'%d suggestion waiting for review',
						'%d suggestions waiting for review',
						pending,
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					pending
				) }
			</div>
			<Drawer
				isOpen={ narrow && overlay }
				onClose={ () => setOverlay( false ) }
				labelId="bbai-queue-title"
				returnTo={ listButton.current }
			>
				<Button
					icon="no-alt"
					label={ __(
						'Close the list',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					onClick={ () => setOverlay( false ) }
				/>
				{ panel }
			</Drawer>
		</div>
	);
}
