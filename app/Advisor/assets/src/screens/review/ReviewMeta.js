/**
 * Run state, monthly budget and connection state for the Review chrome (WP-QA-d11, DQ-31 and
 * DQ-35): the top bar at the end of the tab row and the workspace status bar. Everything comes
 * from routes that already exist: `/status` (`active_run`), `/budget` (manage users) and
 * `/connections` (manage users). Nothing is fetched for users without `manage`.
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { runIsActive } from '../../store/runs';
import Meter from '../../shell/Meter';
import RunNow from '../overview/RunNow';
import { stageName, useRunPolling } from '../overview/RunLine';
import { money } from '../setup/util';

const BROKEN = [ 'needs_reauth', 'permission_denied', 'error' ];

/**
 * Loads (manage users only) and reads the run, budget and connection state.
 *
 * @param {boolean} canManage Whether the user has the manage capability.
 * @param {boolean} load      Whether this caller starts the fetches.
 * @return {Object} { run, active, cap, spent, pct, google, ready }.
 */
export function useReviewMeta( canManage, load = false ) {
	const { fetchBudget, fetchConnections } = useDispatch( STORE_NAME );
	const { status, budget, connections } = useSelect( ( select ) => {
		const s = select( STORE_NAME );
		return {
			status: s.getStatus(),
			budget: s.getBudget(),
			connections: s.getConnections(),
		};
	}, [] );
	useEffect( () => {
		if ( canManage && load ) {
			fetchBudget();
			fetchConnections();
		}
	}, [ canManage, load, fetchBudget, fetchConnections ] );

	const run = status.data ? status.data.active_run : null;
	const b = budget.data;
	const cap = Number( b && b.caps && b.caps.month_cap_micros ) || 0;
	const spent = Number( b && b.spent_month ) || 0;
	const rows =
		connections.data && Array.isArray( connections.data.google )
			? connections.data.google.filter(
					( r ) => r.active && r.active.length
				)
			: null;
	let google = null;
	if ( canManage && rows ) {
		if ( rows.length === 0 ) {
			google = 'none';
		} else {
			google = rows.some( ( r ) => BROKEN.includes( r.status ) )
				? 'broken'
				: 'ok';
		}
	}
	return {
		run,
		active: runIsActive( run ),
		budgetReady: canManage && !! b,
		cap,
		spent,
		pct: cap > 0 ? Math.min( 100, Math.round( ( spent / cap ) * 100 ) ) : 0,
		google,
	};
}

/**
 * Compact run text: "Run #14: Planning changes (4 of 11 jobs)".
 *
 * @param {Object} run RunStatus.
 * @return {string} Text.
 */
export function runChipText( run ) {
	const jobs = Number( run.jobs_total ) || 0;
	return sprintf(
		/* translators: 1: run number, 2: stage name, 3: jobs done, 4: jobs in total. */
		__(
			'Run #%1$d: %2$s (%3$d of %4$d jobs)',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		Number( run.id ) || 0,
		stageName( String( run.stage || '' ) ),
		Number( run.jobs_done ) || 0,
		jobs
	);
}

/**
 * Top bar (end of the tab row): run state, budget meter, Run now.
 *
 * @param {Object}  props
 * @param {boolean} props.canManage Manage capability.
 * @param {boolean} props.runNow    Show the Run now button (off when the empty workspace has its own).
 * @return {Element} Bar.
 */
export function ReviewBar( { canManage, runNow = true } ) {
	const m = useReviewMeta( canManage, true );
	useRunPolling( m.run );
	return (
		<div className="bbai-review-bar">
			<span
				className={ `bbai-review-bar__run${
					m.active ? ' is-active' : ''
				}` }
				role="status"
			>
				{ m.active
					? runChipText( m.run )
					: __(
							'No run in progress',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
			</span>
			{ m.budgetReady && m.cap > 0 && (
				<Meter
					value={ m.spent }
					max={ m.cap }
					label={ sprintf(
						/* translators: 1: money spent this month, 2: monthly budget. */
						__(
							'%1$s of %2$s monthly budget',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						money( m.spent ),
						money( m.cap )
					) }
				/>
			) }
			{ canManage && runNow && ! m.active && <RunNow /> }
		</div>
	);
}

/**
 * Status bar facts after "waiting for review": run, budget, connection, shortcut hints.
 *
 * @param {Object}  props
 * @param {boolean} props.canManage Manage capability.
 * @return {Element} Items.
 */
export function StatusFacts( { canManage } ) {
	const m = useReviewMeta( canManage );
	const items = [
		m.active
			? sprintf(
					/* translators: %d: run number. */
					__(
						'Run #%d in progress',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					Number( m.run.id ) || 0
				)
			: __(
					'No run in progress',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
	];
	if ( m.budgetReady && m.cap > 0 ) {
		items.push(
			sprintf(
				/* translators: %d: percent of the monthly budget used. */
				__(
					'%d%% of the monthly budget used',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				m.pct
			)
		);
	}
	if ( m.google === 'ok' ) {
		items.push(
			__(
				'Google connected',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			)
		);
	} else if ( m.google === 'broken' ) {
		items.push(
			__(
				'Google needs attention',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			)
		);
	}
	return (
		<>
			{ items.map( ( t ) => (
				<span key={ t } className="bbai-review__statusbar-item">
					{ t }
				</span>
			) ) }
		</>
	);
}

/**
 * Shortcut hints from the shortcuts the screen really registers (j k, a, d).
 *
 * @return {Element} Hints.
 */
export function ShortcutHints() {
	const hint = ( keys, text ) => (
		<span className="bbai-review__statusbar-item bbai-review__hint">
			{ keys.map( ( k ) => (
				<kbd key={ k }>{ k }</kbd>
			) ) }{ ' ' }
			{ text }
		</span>
	);
	return (
		<span className="bbai-review__hints">
			{ hint(
				[ 'j', 'k' ],
				__( 'move', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
			) }
			{ hint(
				[ 'a' ],
				__( 'apply', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
			) }
			{ hint(
				[ 'd' ],
				__(
					'discard',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				)
			) }
		</span>
	);
}
