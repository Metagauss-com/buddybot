/**
 * Setup checklist (SRS 09 4.1, UIX-030..037; WP-18b): progress ring, accordion of seven
 * independent tasks, locks with reasons, open task in the URL hash, live region.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button, Icon, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import ProgressRing from './ProgressRing';
import Tour from '../../shell/Tour';
import { setupTour } from './tour';
import PANELS from './tasks';
import {
	TASK_IDS,
	lockReason,
	lockShort,
	taskFromHash,
	taskNumber,
	taskSummary,
	taskTitle,
} from './util';

/** Health row ids that belong to a task (UIX-032). */
const HEALTH_TASK = { google: /google|gsc|ga4|sitekit/, ai: /provider|ai_/ };

function attention( id, task, health ) {
	if (
		! task ||
		! task.done ||
		! HEALTH_TASK[ id ] ||
		! Array.isArray( health )
	) {
		return false;
	}
	return health.some(
		( row ) =>
			row &&
			row.status === 'fail' &&
			HEALTH_TASK[ id ].test( String( row.id || '' ) )
	);
}

/**
 * Shown lock state: a done step is never shown as locked (DQ-12), so the chips agree
 * with the "n of 7 steps done" count. Locking itself (panel gating) is unchanged.
 *
 * @param {Object} task Task.
 * @return {boolean} Show as locked.
 */
export function showsLocked( task ) {
	return !! task.locked && ! task.done;
}

export function chipState( task, needsAttention ) {
	if ( task.done ) {
		return needsAttention ? 'attention' : 'done';
	}
	return task.locked ? 'locked' : 'todo';
}

function chip( task, needsAttention ) {
	switch ( chipState( task, needsAttention ) ) {
		case 'locked':
			return __(
				'Locked',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'attention':
			return __(
				'Needs attention',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'done':
			return __(
				'Done',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'To do',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

function chipIcon( task, needsAttention ) {
	return {
		locked: 'lock',
		attention: 'warning',
		done: 'yes-alt',
		todo: 'marker',
	}[ chipState( task, needsAttention ) ];
}

/**
 * First step that is open to do: not done and not locked (DQ-10, DQ-13).
 *
 * @param {Object} byId Tasks by id.
 * @return {string} Task id or ''.
 */
export function nextTask( byId ) {
	return (
		TASK_IDS.find(
			( id ) => byId[ id ] && ! byId[ id ].done && ! byId[ id ].locked
		) || ''
	);
}

function LoadingRows() {
	return (
		<div className="bbai-setup bbai-setup--loading" aria-busy="true">
			<ProgressRing busy />
			<span className="screen-reader-text">
				{ __(
					'Loading…',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</span>
			<ul className="bbai-tasks" aria-hidden="true">
				{ TASK_IDS.map( ( id ) => (
					<li key={ id } className="bbai-task bbai-task--skeleton" />
				) ) }
			</ul>
		</div>
	);
}

export default function Checklist() {
	const tour = useMemo( setupTour, [] );
	const onboarding = useSelect(
		( select ) => select( STORE_NAME ).getOnboarding(),
		[]
	);
	const health = useSelect(
		( select ) => select( STORE_NAME ).getHealth().data,
		[]
	);
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	const { fetchOnboarding, fetchHealth } = useDispatch( STORE_NAME );
	const [ open, setOpen ] = useState( () =>
		taskFromHash( window.location.hash )
	);
	const [ live, setLive ] = useState( '' );
	const headers = useRef( {} );
	const panels = useRef( {} );
	const focusPanel = useRef( false );

	useEffect( () => {
		fetchOnboarding();
		if ( boot && boot.caps && boot.caps.manage ) {
			fetchHealth();
		}
	}, [ fetchOnboarding, fetchHealth, boot ] );

	useEffect( () => {
		const onHash = () => setOpen( taskFromHash( window.location.hash ) );
		window.addEventListener( 'hashchange', onHash );
		return () => window.removeEventListener( 'hashchange', onHash );
	}, [] );

	useEffect( () => {
		if ( ! focusPanel.current || ! open || ! panels.current[ open ] ) {
			return;
		}
		focusPanel.current = false;
		const first = panels.current[ open ].querySelector(
			'input:not([disabled]), textarea:not([disabled]), select:not([disabled]), button:not([disabled])'
		);
		if ( first ) {
			first.focus();
		}
	}, [ open, onboarding.data ] );

	// DQ-13: on first load without a #task-n, open the first step that is open to do.
	// Focus is not moved (it stays on the page heading) and the URL is not changed.
	const autoOpened = useRef( false );
	useEffect( () => {
		if ( autoOpened.current || ! onboarding.data ) {
			return;
		}
		autoOpened.current = true;
		if ( taskFromHash( window.location.hash ) ) {
			return;
		}
		const byId = {};
		( onboarding.data.tasks || [] ).forEach(
			( t ) => ( byId[ t.id ] = t )
		);
		const first = nextTask( byId );
		if ( first ) {
			setOpen( first );
		}
	}, [ onboarding.data ] );

	const openTask = useCallback( ( id, focus = true ) => {
		const url = new URL( window.location.href );
		url.hash = id ? `task-${ taskNumber( id ) }` : '';
		window.history.replaceState( null, '', url.toString() );
		focusPanel.current = focus;
		setOpen( id );
	}, [] );

	const onSaved = useCallback(
		async ( id ) => {
			setLive(
				sprintf(
					/* translators: %d: step number. */
					__(
						'Step %d saved',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					taskNumber( id )
				)
			);
			await fetchOnboarding();
		},
		[ fetchOnboarding ]
	);

	const onKeyDown = ( event, index ) => {
		const step = { ArrowDown: 1, ArrowUp: -1 }[ event.key ];
		if ( ! step ) {
			return;
		}
		event.preventDefault();
		const next =
			TASK_IDS[ ( index + step + TASK_IDS.length ) % TASK_IDS.length ];
		if ( headers.current[ next ] ) {
			headers.current[ next ].focus();
		}
	};

	if ( ! onboarding.data && onboarding.error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				<p>{ onboarding.error.message }</p>
				<Button variant="secondary" onClick={ () => fetchOnboarding() }>
					{ __(
						'Retry',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</Notice>
		);
	}
	if ( ! onboarding.data ) {
		return <LoadingRows />;
	}

	const data = onboarding.data;
	const byId = {};
	( data.tasks || [] ).forEach( ( t ) => ( byId[ t.id ] = t ) );
	const next = nextTask( byId );

	return (
		<div className="bbai-setup">
			<div className="bbai-setup__main">
				<div className="bbai-setup__hero">
					<ProgressRing done={ data.done } total={ data.total } />
					<div className="bbai-setup__intro">
						<h2>
							{ sprintf(
								/* translators: 1: steps done, 2: total steps. */
								__(
									'%1$d of %2$d steps done',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								data.done,
								data.total
							) }
						</h2>
						<p>
							{ __(
								'Do the steps in any order. The estimate and the final step open once Google and an AI service are connected.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</p>
					</div>
					{ next && (
						<Button
							variant="primary"
							className="bbai-setup__next-step"
							onClick={ () => openTask( next ) }
						>
							{ sprintf(
								/* translators: %s: setup step title. */
								__(
									'Next: %s',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								taskTitle( next )
							) }
						</Button>
					) }
				</div>
				<Tour def={ tour } ready />
				<ol className="bbai-tasks" data-bbai-tour="setup-checklist">
					{ TASK_IDS.map( ( id, index ) => {
						const task = byId[ id ] || {
							id,
							done: false,
							locked: true,
							reason: 'locked_consent',
						};
						const isOpen = open === id;
						const warn = attention( id, task, health );
						const n = taskNumber( id );
						const Panel = PANELS[ id ];
						const locked = showsLocked( task );
						return (
							<li
								key={ id }
								className={ `bbai-task${
									locked ? ' is-locked' : ''
								}${ task.done ? ' is-done' : '' }` }
							>
								<h3 className="bbai-task__heading">
									<button
										type="button"
										id={ `bbai-task-h-${ n }` }
										className="bbai-task__header"
										aria-expanded={ isOpen }
										aria-controls={ `bbai-task-p-${ n }` }
										aria-describedby={
											locked
												? `bbai-task-r-${ n }`
												: undefined
										}
										ref={ ( el ) =>
											( headers.current[ id ] = el )
										}
										onClick={ () =>
											openTask( isOpen ? '' : id )
										}
										onKeyDown={ ( e ) =>
											onKeyDown( e, index )
										}
									>
										<span className="bbai-task__num">
											{ n }
										</span>
										<span className="bbai-task__text">
											<span className="bbai-task__title">
												{ taskTitle( id ) }
											</span>
											<span
												id={ `bbai-task-r-${ n }` }
												className="bbai-task__sub"
											>
												{ locked
													? lockShort( task.reason )
													: taskSummary( id ) }
											</span>
										</span>
										<span
											className={ `bbai-task__chip is-${ chipState(
												task,
												warn
											) }` }
										>
											<Icon
												icon={ chipIcon( task, warn ) }
												size={ 14 }
											/>
											{ chip( task, warn ) }
										</span>
										<svg
											className="bbai-task__chevron"
											aria-hidden="true"
											focusable="false"
											width="16"
											height="16"
											viewBox="0 0 24 24"
										>
											<path
												d={
													isOpen
														? 'M17.5 11.6 12 16l-5.5-4.4.9-1.2L12 14l4.5-3.6 1 1.2z'
														: 'M10.6 6 9.4 7l4.6 5-4.6 5 1.2 1 5.4-6z'
												}
											/>
										</svg>
									</button>
								</h3>
								<div
									id={ `bbai-task-p-${ n }` }
									role="region"
									aria-labelledby={ `bbai-task-h-${ n }` }
									className="bbai-task__panel"
									hidden={ ! isOpen }
									ref={ ( el ) =>
										( panels.current[ id ] = el )
									}
								>
									{ isOpen && task.locked && task.done && (
										<p className="bbai-task__note">
											{ lockReason( task.reason ) }
										</p>
									) }
									{ isOpen && ! task.locked && Panel && (
										<Panel
											task={ task }
											onboarding={ data }
											onSaved={ () => onSaved( id ) }
											openTask={ openTask }
										/>
									) }
								</div>
							</li>
						);
					} ) }
				</ol>
			</div>
			<aside className="bbai-setup__next">
				<h2>
					{ __(
						'What happens next',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</h2>
				<ol>
					<li>
						{ __(
							'Connect Google and an AI service.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</li>
					<li>
						{ __(
							'Check the estimate. It makes no AI calls.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</li>
					<li>
						{ __(
							'Review every suggestion before anything changes.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</li>
				</ol>
			</aside>
			<div className="screen-reader-text" aria-live="polite">
				{ live }
			</div>
		</div>
	);
}
