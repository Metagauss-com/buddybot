/**
 * Review workspace frame (WP-19a, SRS 09 4.3): toolbar, three regions (queue list 280px,
 * canvas `#bbai-review-canvas` up to 820px, sidebar `#bbai-review-sidebar` 320px) and a status
 * bar. 19b fills the canvas and sidebar. At 782px and below the queue is an overlay (Drawer:
 * focus trap, Esc closes and returns focus to the list button).
 */
import { Button, Notice } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { getWithHeaders } from '../../api/client';
import { Drawer, EmptyState, RunProgress, Skeleton } from '../../shell';
import RunNow from '../overview/RunNow';
import { timeText } from '../logs/util';
import QueuePanel from './QueuePanel';
import Canvas from './Canvas';
import Sidebar from './Sidebar';
import Toolbar from './Toolbar';
import DecisionBar from './DecisionBar';
import { useShortcut } from './useShortcuts';
import { queueQuery, REFRESH_STATUSES, setArgs } from './util';
import Tour from '../../shell/Tour';
import { reviewTour } from './tour';
import { ShortcutHints, StatusFacts } from './ReviewMeta';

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
	onShortcuts,
	shortcutsOn = true,
} ) {
	const { fetchSuggestions, setReview, fetchStatus, saveUiState } =
		useDispatch( STORE_NAME );
	const { list, review, status, running, caps, ui } = useSelect(
		( select ) => {
			const s = select( STORE_NAME );
			return {
				list: s.getSuggestions(),
				review: s.getReview(),
				status: s.getStatus(),
				running: s.isRunActive(),
				caps: s.getBoot().caps || {},
				ui: s.getUiState(),
			};
		},
		[]
	);
	const narrow = useNarrow();
	const medium = useNarrow( 1100 );
	const [ sheet, setSheet ] = useState( false );
	const detailsButton = useRef( null );
	const sheetRef = useRef( null );
	const savedMode =
		ui.data && ui.data.review && ui.data.review.diff_mode === 'stacked'
			? 'stacked'
			: 'side';
	const [ modeLocal, setModeLocal ] = useState( null );
	const diffMode = narrow ? 'stacked' : modeLocal || savedMode;
	const switchMode = () => {
		const next = diffMode === 'side' ? 'stacked' : 'side';
		setModeLocal( next );
		saveUiState( { review: { diff_mode: next } } );
	};
	const closeSheet = () => {
		setSheet( false );
		if ( detailsButton.current ) {
			detailsButton.current.focus();
		}
	};
	useEffect( () => {
		if ( sheet && sheetRef.current ) {
			sheetRef.current.focus();
		}
	}, [ sheet ] );
	useEffect( () => {
		if ( ! medium ) {
			setSheet( false );
		}
	}, [ medium ] );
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
	const tourDef = useMemo( reviewTour, [] );
	const tourDetail = useSelect(
		( select ) => select( STORE_NAME ).getDetail( current ),
		[ current ]
	);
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
			<div className="bbai-review__list-empty">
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
			<p className="bbai-review__list-empty">
				{ __(
					'Nothing waiting for review.',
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
		<Canvas
			id={ current }
			prevId={ index > 0 ? items[ index - 1 ].id : 0 }
			nextId={
				index >= 0 && items[ index + 1 ] ? items[ index + 1 ].id : 0
			}
			mode={ diffMode }
			onSwitchMode={ narrow ? null : switchMode }
		/>
	);
	if ( loaded && ! items.length && anyTotal !== null ) {
		if ( anyTotal > 0 ) {
			canvas = (
				<EmptyState
					icon="yes-alt"
					title={ __(
						"You're all caught up",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				>
					<p>
						{ run && run.next_scheduled_gmt
							? sprintf(
									/* translators: %s: date and time. */
									__(
										'BuddyBot looks for new suggestions again on %s.',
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
			// One message: the progress line while a run is active, else the Run action.
			canvas = (
				<EmptyState
					icon="lightbulb"
					title={ __(
						'No suggestions yet',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					action={
						running ? null : caps.manage && <RunNow primary />
					}
				>
					{ running ? (
						<RunProgress runId={ run ? run.id : 0 } />
					) : (
						<p>
							{ __(
								'Run BuddyBot to get your first suggestions.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</p>
					) }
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
	const decisionBar = !! current && (
		<DecisionBar
			id={ current }
			nextId={
				index >= 0 && items[ index + 1 ] ? items[ index + 1 ].id : 0
			}
			onAdvance={ select }
			onChanged={ () => {
				setReload( ( n ) => n + 1 );
				fetchStatus();
			} }
		/>
	);
	const pending = status.data ? Number( status.data.pending_review ) || 0 : 0;
	// DQ-28: the menu badge and `pending` count proposed + needs_input; the queue also lists
	// rows that need a refresh first (stale, expired, regenerate_requested). Count those apart.
	const refresh = items.filter( ( r ) =>
		REFRESH_STATUSES.includes( r.status )
	).length;
	// Toolbar actions appear with the first detail answer, all at once: drawn earlier they
	// changed width while loading and the toolbar wrapped and unwrapped (layout shift,
	// WP-QA-d1).
	const actions = !! current && ( !! tourDetail.item || !! tourDetail.error );
	const showList = narrow ? false : listOpen;
	// Nothing to review: one full-width card instead of three empty columns (WP-QA-d12).
	const solo = loaded && ! items.length && anyTotal !== null;
	// Until the list and the "any suggestions at all" count answered, the layout (three
	// columns or one card) is not known: hold it hidden so nothing shifts (WP-QA-d12).
	const holding =
		( ! loaded && ! list.error && ! items.length ) ||
		( loaded && ! items.length && anyTotal === null );

	return (
		<div
			className={ `bbai-review${ showList ? '' : ' is-list-closed' }${
				solo ? ' is-empty' : ''
			}${
				current ? ' has-current' : ''
			}${ ( current && ! actions ) || holding ? ' is-loading' : '' }` }
		>
			<Tour
				def={ tourDef }
				ready={
					!! current &&
					!! tourDetail.item &&
					! tourDetail.isLoading &&
					! tourDetail.error
				}
			/>
			<Toolbar
				listOpen={ narrow ? overlay : listOpen }
				onToggleList={ toggle }
				onPrev={ () => move( -1 ) }
				onNext={ () => move( 1 ) }
				position={ index + 1 }
				total={ items.length }
				status={ index >= 0 ? items[ index ].status : '' }
				isNarrow={ narrow }
				onShortcuts={ onShortcuts }
				listButtonRef={ listButton }
			>
				{ actions && medium && (
					<Button
						variant="secondary"
						ref={ detailsButton }
						aria-expanded={ sheet }
						aria-controls="bbai-review-sheet"
						onClick={ () =>
							sheet ? closeSheet() : setSheet( true )
						}
					>
						{ __(
							'Details',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				) }
				{ actions && ! narrow && decisionBar }
			</Toolbar>
			<div className="bbai-review__grid">
				{ showList && ! solo && (
					<section
						className="bbai-review__list"
						data-bbai-tour="queue"
						aria-labelledby="bbai-queue-title"
					>
						{ panel }
					</section>
				) }
				<section
					id="bbai-review-canvas"
					data-bbai-tour="canvas"
					className="bbai-review__canvas"
					aria-label={ __(
						'Suggestion',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				>
					{ canvas }
				</section>
				{ ! solo && (
					<aside
						id="bbai-review-sidebar"
						data-bbai-tour="sidebar"
						className="bbai-review__sidebar"
						aria-label={ __(
							'Details',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					>
						{ ! medium && <Sidebar id={ current } /> }
					</aside>
				) }
			</div>
			{ medium && sheet && (
				// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- Esc closes the sheet.
				<div
					id="bbai-review-sheet"
					className="bbai-sheet"
					role="region"
					aria-label={ __(
						'Details',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					tabIndex={ -1 }
					ref={ sheetRef }
					onKeyDown={ ( e ) => {
						if ( e.key === 'Escape' ) {
							e.stopPropagation();
							closeSheet();
						}
					} }
				>
					<Sidebar id={ current } />
				</div>
			) }
			{ narrow && decisionBar && (
				<div className="bbai-review__bottombar">{ decisionBar }</div>
			) }
			<div className="bbai-review__statusbar">
				<span className="bbai-review__statusbar-item">
					{ refresh > 0
						? sprintf(
								/* translators: 1: suggestions ready to act on, 2: suggestions that must be refreshed before they can be accepted. */
								_n(
									'%1$d waiting for review, %2$d needs a refresh',
									'%1$d waiting for review, %2$d need a refresh',
									refresh,
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								pending,
								refresh
							)
						: sprintf(
								/* translators: %d: suggestions ready to act on (proposed + needs input). */
								_n(
									'%d waiting for review',
									'%d waiting for review',
									pending,
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								pending
							) }
				</span>
				<StatusFacts canManage={ !! caps.manage } />
				{ shortcutsOn && ! narrow && <ShortcutHints /> }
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
