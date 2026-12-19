/**
 * History view (WP-19d, `view=history`; UIX-121, SUG-175): read-only decisions from
 * GET /history, pages of 50. The `action` filter is applied by the route within each page
 * (H-list), so a short page can sit next to a larger total. The user filter lists the users
 * seen in loaded rows (no user-list route; A-19d-3).
 */
import { Button, Notice, SelectControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { Skeleton } from '../../shell';
import PostLink from '../../shell/PostLink';
import { timeText } from '../logs/util';
import ExportButton, { ExportNote } from './ExportButton';
import { Verdict } from './Results';
import { DateRange, NoData, Pager, setArgs } from './reportParts';
import { reasonLabel, typeInfo } from './util';

export const HISTORY_PER_PAGE = 50;
// ReportsController::ACTIONS (HistoryQuery::action()).
export const ACTIONS = [
	'applied',
	'partial',
	'task_done',
	'discarded',
	'regenerated',
	'undone',
];

/**
 * Action label; discards say which kind from the scope ("idea:..." or "permanent:...").
 *
 * @param {string} action Action.
 * @param {string} scope  Scope.
 * @return {string} Label.
 */
export function actionLabel( action, scope = '' ) {
	switch ( action ) {
		case 'applied':
			return __(
				'Applied',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'partial':
			return __(
				'Partly applied',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'task_done':
			return __(
				'Task done',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'discarded':
			if ( String( scope ).startsWith( 'permanent' ) ) {
				return __(
					'Discarded permanently',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				);
			}
			if ( String( scope ).startsWith( 'idea' ) ) {
				return __(
					'Discarded',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				);
			}
			return __(
				'Discarded',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'regenerated':
			return __(
				'Asked for a new version',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'undone':
			return __(
				'Undone',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
	return __(
		'Other decision',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
}

/**
 * Scope text: "3 of 5 changes" for applied rows, the reason for discards.
 *
 * @param {string} scope Scope from the row.
 * @return {string} Text ('' when none).
 */
export function scopeText( scope ) {
	const s = String( scope || '' );
	const m = /^(\d+)\/(\d+)$/.exec( s );
	if ( m ) {
		return sprintf(
			/* translators: 1: applied changes, 2: all changes. */
			__(
				'%1$d of %2$d changes',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			Number( m[ 1 ] ),
			Number( m[ 2 ] )
		);
	}
	const parts = s.split( ':' );
	if ( parts.length === 2 && parts[ 1 ] ) {
		return reasonLabel( parts[ 1 ] );
	}
	if ( s === 'idea' || s === 'permanent' ) {
		return '';
	}
	return s;
}

/**
 * History filters from the URL.
 *
 * @param {string} search location.search.
 * @return {{user:number,action:string,from:string,to:string}} Filters.
 */
export function readHistoryArgs( search ) {
	const p = new URLSearchParams( search );
	const date = ( v ) => ( /^\d{4}-\d{2}-\d{2}$/.test( v || '' ) ? v : '' );
	const user = p.get( 'user' ) || '';
	const action = p.get( 'haction' ) || '';
	return {
		user: /^\d{1,10}$/.test( user ) ? Number( user ) : 0,
		action: ACTIONS.includes( action ) ? action : '',
		from: date( p.get( 'from' ) ),
		to: date( p.get( 'to' ) ),
	};
}

/**
 * GET /history query.
 *
 * @param {Object} f    Filters.
 * @param {number} page Page.
 * @return {Object} Query.
 */
export function historyQuery( f, page ) {
	const q = { page, per_page: HISTORY_PER_PAGE };
	if ( f.user ) {
		q.user = f.user;
	}
	[ 'action', 'from', 'to' ].forEach( ( k ) => {
		if ( f[ k ] ) {
			q[ k ] = f[ k ];
		}
	} );
	return q;
}

export default function History( { canManage } ) {
	const { fetchHistory } = useDispatch( STORE_NAME );
	const slice = useSelect(
		( select ) => select( STORE_NAME ).getHistory(),
		[]
	);
	const [ f, setF ] = useState( () =>
		readHistoryArgs( window.location.search )
	);
	const [ page, setPage ] = useState( 1 );
	const [ reload, setReload ] = useState( 0 );
	const [ users, setUsers ] = useState( {} );

	useEffect( () => {
		fetchHistory( historyQuery( f, page ) );
	}, [ fetchHistory, f, page, reload ] );

	const data = slice.data;
	const rows = data && Array.isArray( data.items ) ? data.items : [];
	const total = data ? Number( data.total ) || 0 : 0;

	useEffect( () => {
		const seen = {};
		rows.forEach( ( r ) => {
			if ( Number( r.user_id ) > 0 && r.user && ! users[ r.user_id ] ) {
				seen[ r.user_id ] = String( r.user );
			}
		} );
		if ( Object.keys( seen ).length ) {
			setUsers( { ...users, ...seen } );
		}
	}, [ rows ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const change = ( patch ) => {
		const next = { ...f, ...patch };
		setF( next );
		setPage( 1 );
		setArgs( {
			user: next.user,
			haction: next.action,
			from: next.from,
			to: next.to,
		} );
	};

	const L = {
		when: __( 'When', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		who: __( 'Who', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		action: __(
			'Action',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		type: __( 'Type', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		post: __( 'Post', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		scope: __( 'Scope', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		result: __(
			'Result',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	};

	let body;
	if ( slice.error && ! data ) {
		body = (
			<Notice status="error" isDismissible={ false }>
				<p>{ slice.error.message }</p>
				<Button
					variant="secondary"
					onClick={ () => setReload( reload + 1 ) }
				>
					{ __(
						'Retry',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</Notice>
		);
	} else if ( ! data || slice.isLoading ) {
		body = <Skeleton lines={ 5 } />;
	} else if ( ! rows.length ) {
		body = (
			<p className="bbai-report__empty">
				{ __(
					'No decisions yet. Everything you apply or discard appears here.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	} else {
		body = (
			<table className="widefat striped bbai-report__table bbai-history__table">
				<caption>
					{ __(
						'Decisions, newest first',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</caption>
				<thead>
					<tr>
						{ Object.keys( L ).map( ( k ) => (
							<th key={ k } scope="col">
								{ L[ k ] }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( r ) => {
						const scope = scopeText( r.scope );
						return (
							<tr key={ r.id }>
								<td data-label={ L.when }>
									{ r.decided_gmt ? (
										timeText( r.decided_gmt )
									) : (
										<NoData />
									) }
								</td>
								<td data-label={ L.who }>
									{ r.user ? String( r.user ) : <NoData /> }
								</td>
								<td data-label={ L.action }>
									{ actionLabel( r.action, r.scope ) }
								</td>
								<td data-label={ L.type }>
									{ typeInfo( r.type ).label }
								</td>
								<td data-label={ L.post }>
									<PostLink
										title={ r.post_title }
										link={ r.edit_link }
										id={ r.post_id }
									/>
								</td>
								<td data-label={ L.scope }>
									{ scope || <NoData /> }
								</td>
								<td data-label={ L.result }>
									{ r.verdict ? (
										<Verdict value={ r.verdict } />
									) : (
										<NoData />
									) }
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
		);
	}

	const filteredShort =
		!! f.action &&
		!! data &&
		rows.length < HISTORY_PER_PAGE &&
		total > rows.length;

	return (
		<section
			className="bbai-report bbai-history"
			aria-labelledby="bbai-history-title"
		>
			<h2 id="bbai-history-title">
				{ __(
					'History',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			<div className="bbai-filters">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ L.who }
					value={ String( f.user || '' ) }
					options={ [
						{
							value: '',
							label: __(
								'Any',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
						...Object.keys( users ).map( ( id ) => ( {
							value: String( id ),
							label: users[ id ],
						} ) ),
					] }
					onChange={ ( v ) => change( { user: Number( v ) || 0 } ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ L.action }
					value={ f.action }
					options={ [
						{
							value: '',
							label: __(
								'Any action',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
						...ACTIONS.map( ( a ) => ( {
							value: a,
							label: actionLabel( a ),
						} ) ),
					] }
					onChange={ ( v ) => change( { action: v } ) }
				/>
				<DateRange from={ f.from } to={ f.to } onChange={ change } />
				<ExportButton
					kind="history"
					from={ f.from }
					to={ f.to }
					canManage={ canManage }
				/>
			</div>
			<ExportNote kind="history" canManage={ canManage } />
			{ body }
			{ filteredShort && (
				<p className="description bbai-history__note">
					{ __(
						'Filters apply to this page only.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			<Pager
				total={ total }
				page={ page }
				perPage={ HISTORY_PER_PAGE }
				onPage={ setPage }
				label={ ( n ) =>
					sprintf(
						/* translators: %d: number of decisions. */
						_n(
							'%d decision',
							'%d decisions',
							n,
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						n
					)
				}
			/>
		</section>
	);
}
