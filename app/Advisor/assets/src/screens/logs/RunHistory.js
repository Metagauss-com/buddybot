/**
 * Run history (WP-18e): runs with a five-segment stage strip (text + icon), row detail with
 * job counts, tokens and cost, and "Retry run" (POST /runs/{id}/retry-failed; a 409 shows
 * the server's text).
 */
import { Button, Icon } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { Fragment, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { get, post } from '../../api/client';
import { STORE_NAME } from '../../store';
import { Skeleton, StatusBadge, useToast } from '../../shell';
import { money } from '../setup/util';
import { formatTokens } from '../settings/util';
import {
	runStatus,
	segmentStateLabel,
	segmentStates,
	stageSegments,
	timeText,
} from './util';

const SEG_ICON = {
	done: 'yes',
	current: 'update',
	failed: 'dismiss',
	todo: 'minus',
};

export function StageStrip( { run } ) {
	const segs = stageSegments();
	const states = segmentStates( run );
	return (
		<ol className="bbai-stages">
			{ segs.map( ( s, i ) => (
				<li
					key={ s.id }
					className={ `bbai-stages__seg bbai-stages__seg--${ states[ i ] }` }
				>
					<Icon icon={ SEG_ICON[ states[ i ] ] } size={ 14 } />
					<span>{ s.label }</span>
					<span className="screen-reader-text">
						{ ': ' + segmentStateLabel( states[ i ] ) }
					</span>
				</li>
			) ) }
		</ol>
	);
}

/**
 * Tokens per run from GET /ledger?group_by=run rows.
 *
 * @param {Object|null} ledger Ledger payload.
 * @return {Object} run id => {tokens, cost}.
 */
export function tokensByRun( ledger ) {
	const out = {};
	( ( ledger && ledger.rows ) || [] ).forEach( ( r ) => {
		const k = String( r.group_key );
		out[ k ] = out[ k ] || { tokens: 0, cost: 0 };
		out[ k ].tokens +=
			( Number( r.tokens_in ) || 0 ) + ( Number( r.tokens_out ) || 0 );
		out[ k ].cost += Number( r.cost_micros ) || 0;
	} );
	return out;
}

function RunDetail( { run, canManage, onChanged } ) {
	const toast = useToast();
	const [ detail, setDetail ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		let live = true;
		get( `/runs/${ Number( run.id ) }` ).then(
			( d ) => live && setDetail( d ),
			() => live && setDetail( run )
		);
		return () => {
			live = false;
		};
	}, [ run ] );
	const retry = async () => {
		setBusy( true );
		try {
			await post( `/runs/${ Number( run.id ) }/retry-failed`, {} );
			toast(
				__(
					'The run will try the failed steps again.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				{
					status: 'success',
				}
			);
			onChanged();
		} catch ( error ) {
			toast( error.message, { status: 'error' } );
		}
		setBusy( false );
	};
	if ( ! detail ) {
		return <Skeleton lines={ 2 } />;
	}
	const counts = detail.stage_counts || {};
	const canRetry =
		canManage &&
		( Number( detail.jobs_failed ) > 0 ||
			[ 'failed', 'completed_with_errors' ].includes( detail.status ) );
	return (
		<div className="bbai-rundetail">
			<p>
				{ sprintf(
					/* translators: 1: jobs done, 2: jobs in total, 3: failed jobs. */
					__(
						'%1$d of %2$d jobs done, %3$d failed.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					Number( detail.jobs_done ) || 0,
					Number( detail.jobs_total ) || 0,
					Number( detail.jobs_failed ) || 0
				) }
			</p>
			{ Object.keys( counts ).length > 0 && (
				<ul className="bbai-rundetail__counts">
					{ Object.entries( counts ).map( ( [ k, v ] ) => (
						<li key={ k }>{ `${ k }: ${ Number( v ) || 0 }` }</li>
					) ) }
				</ul>
			) }
			<p className="description">
				{ sprintf(
					/* translators: 1: start time, 2: end time. */
					__(
						'Started %1$s. Ended %2$s.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					detail.started_gmt ? timeText( detail.started_gmt ) : '-',
					detail.finished_gmt ? timeText( detail.finished_gmt ) : '-'
				) }
			</p>
			{ canRetry && (
				<Button
					variant="secondary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ retry }
				>
					{ __(
						'Retry run',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			) }
		</div>
	);
}

export default function RunHistory( { canManage } ) {
	const { fetchRunList, fetchLedger } = useDispatch( STORE_NAME );
	const { runList, ledger } = useSelect(
		( select ) => ( {
			runList: select( STORE_NAME ).getRunList(),
			ledger: select( STORE_NAME ).getLedger(),
		} ),
		[]
	);
	const [ open, setOpen ] = useState( 0 );
	const [ reload, setReload ] = useState( 0 );
	useEffect( () => {
		fetchRunList( { per_page: 50 } );
		fetchLedger( 'run' );
	}, [ fetchRunList, fetchLedger, reload ] );

	const items = ( runList.data && runList.data.items ) || [];
	const byRun =
		ledger.data && ledger.data.group_by === 'run'
			? tokensByRun( ledger.data )
			: {};

	if ( runList.isLoading && ! items.length ) {
		return <Skeleton lines={ 4 } />;
	}
	if ( runList.error ) {
		return (
			<p className="bbai-error" role="alert">
				{ runList.error.message }
			</p>
		);
	}
	if ( ! items.length ) {
		return (
			<p className="bbai-empty">
				{ __(
					'No runs yet.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	}
	return (
		<>
			<p className="description">
				{ __(
					'Per-stage tokens and cost appear when you open a run.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<table className="widefat striped bbai-table bbai-table--runs">
				<thead>
					<tr>
						<th scope="col">
							{ __(
								'Run',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
						<th scope="col">
							{ __(
								'Status',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
						<th scope="col">
							{ __(
								'Stages',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
						<th scope="col">
							{ __(
								'Tokens',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
						<th scope="col">
							{ __(
								'AI bill (estimate)',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ items.map( ( run ) => {
						const st = runStatus( run.status );
						const t = byRun[ String( run.id ) ];
						const isOpen = open === run.id;
						return (
							<Fragment key={ run.id }>
								<tr>
									<td
										data-label={ __(
											'Run',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									>
										<Button
											variant="link"
											aria-expanded={ isOpen }
											onClick={ () =>
												setOpen( isOpen ? 0 : run.id )
											}
										>
											{ sprintf(
												/* translators: %d: run number. */
												__(
													'Run #%d',
													'buddybot-ai-custom-ai-assistant-and-chat-agent'
												),
												run.id
											) }
										</Button>
										<div className="description">
											{ timeText( run.created_gmt ) }
										</div>
									</td>
									<td
										data-label={ __(
											'Status',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									>
										<StatusBadge
											status={ st.badge }
											label={ st.label }
										/>
									</td>
									<td
										data-label={ __(
											'Stages',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									>
										<StageStrip run={ run } />
									</td>
									<td
										data-label={ __(
											'Tokens',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									>
										{ t ? formatTokens( t.tokens ) : '-' }
									</td>
									<td
										data-label={ __(
											'AI bill (estimate)',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									>
										{ sprintf(
											/* translators: %s: money amount. */
											__(
												'about %s',
												'buddybot-ai-custom-ai-assistant-and-chat-agent'
											),
											money( run.spent_micros )
										) }
									</td>
								</tr>
								{ isOpen && (
									<tr className="bbai-table__detail">
										<td colSpan={ 5 }>
											<RunDetail
												run={ run }
												canManage={ canManage }
												onChanged={ () =>
													setReload( reload + 1 )
												}
											/>
										</td>
									</tr>
								) }
							</Fragment>
						);
					} ) }
				</tbody>
			</table>
		</>
	);
}
