/**
 * Results view (WP-19d, `view=results`; UIX-120, SUG-170/171): measured before/after numbers
 * of applied changes from GET /outcomes. A fixed caution sits above the table; wording never
 * claims a change made the difference (SUG-006). Server pages of 25 with X-WP-Total; verdict
 * and dates are server filters, change kind and verdict sort work within the loaded page.
 */
import { Button, Icon, Notice, SelectControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { Skeleton } from '../../shell';
import PostLink from '../../shell/PostLink';
import { timeText } from '../logs/util';
import ExportButton, { ExportNote } from './ExportButton';
import { DateRange, Pager, NoData, setArgs } from './reportParts';

export const RESULTS_PER_PAGE = 25;
export const VERDICTS = [ 'improved', 'flat', 'declined', 'insufficient_data' ];
export const RESULT_SORTS = [ 'newest', 'oldest', 'verdict' ];

/**
 * Verdict word and icon (never colour alone).
 *
 * @param {string} v Stored verdict.
 * @return {{label:string,icon:string}} Verdict.
 */
export function verdictInfo( v ) {
	switch ( v ) {
		case 'improved':
			return {
				label: __(
					'Improved',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'arrow-up-alt',
			};
		case 'flat':
			return {
				label: __(
					'No clear change',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'minus',
			};
		case 'declined':
			return {
				label: __(
					'Declined',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'arrow-down-alt',
			};
		case 'insufficient_data':
			return {
				label: __(
					'Not enough data yet',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'clock',
			};
	}
	return { label: '', icon: '' };
}

export function Verdict( { value } ) {
	const v = verdictInfo( value );
	if ( ! v.label ) {
		return <NoData />;
	}
	return (
		<span className={ `bbai-verdict bbai-verdict--${ value }` }>
			<Icon icon={ v.icon } size={ 16 } />
			{ v.label }
		</span>
	);
}

/**
 * Change kind label: OutcomeMeasurer::change_kind() = payload change_kind, else mode, else type.
 *
 * @param {string} kind Stored kind.
 * @return {string} Label.
 */
export function kindLabel( kind ) {
	switch ( kind ) {
		case 'title_meta':
		case 'meta_only':
			return __(
				'Title and description',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'add_section':
			return __(
				'Added a section',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'rewrite_intro':
			return __(
				'Rewrote the introduction',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'add_faq':
			return __(
				'Added questions and answers',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'internal_links':
			return __(
				'Internal links',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'refresh_stats':
			return __(
				'Updated facts and figures',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'merge_into':
		case 'merge_redirect':
			return __(
				'Merged into another post',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'new_article':
		case 'new_post':
			return __(
				'New article',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'expand':
			return __(
				'Expanded the post',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'edit':
		case 'edit_existing':
			return __(
				'Content edit',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'manual_task':
			return __(
				'Task for you',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'media_alt':
			return __(
				'Image text',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
	return __(
		'Other change',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
}

function num( m, key ) {
	if ( ! m || typeof m !== 'object' || ! ( key in m ) ) {
		return null;
	}
	const n = Number( m[ key ] );
	return Number.isFinite( n ) ? n : null;
}

function fmt( key, n ) {
	if ( key === 'ctr' ) {
		return (
			( n * 100 ).toLocaleString( undefined, {
				maximumFractionDigits: 1,
			} ) + '%'
		);
	}
	return n.toLocaleString( undefined, { maximumFractionDigits: 1 } );
}

/**
 * "before to after" text, or null when a number is missing.
 *
 * @param {Object} row Outcome row.
 * @param {string} key clicks|impressions|ctr|position.
 * @return {string|null} Text.
 */
export function pairText( row, key ) {
	const b = num( row.before, key );
	const a = num( row.after, key );
	if (
		b === null ||
		a === null ||
		( key === 'position' && ( b <= 0 || a <= 0 ) )
	) {
		return null;
	}
	const base = sprintf(
		/* translators: 1: number before, 2: number after. */
		__( '%1$s to %2$s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		fmt( key, b ),
		fmt( key, a )
	);
	if ( key !== 'position' ) {
		return base;
	}
	// Lower is better: a smaller number means the page moved up.
	let dir = __(
		'no change',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
	if ( a < b ) {
		dir = __( 'up', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
	} else if ( a > b ) {
		dir = __( 'down', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
	}
	return sprintf(
		/* translators: 1: "12 to 9", 2: up, down or same. */
		__( '%1$s (%2$s)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		base,
		dir
	);
}

/**
 * Site trend with a sign word.
 *
 * @param {*} pct site_trend_pct.
 * @return {string|null} Text.
 */
export function trendText( pct ) {
	if ( pct === null || pct === undefined || pct === '' ) {
		return null;
	}
	const n = Number( pct );
	if ( ! Number.isFinite( n ) ) {
		return null;
	}
	const v = Math.abs( n ).toLocaleString( undefined, {
		maximumFractionDigits: 1,
	} );
	if ( n > 0 ) {
		return sprintf(
			/* translators: %s: percent. */
			__( 'up %s%%', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			v
		);
	}
	if ( n < 0 ) {
		return sprintf(
			/* translators: %s: percent. */
			__( 'down %s%%', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			v
		);
	}
	return __( 'no change', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
}

function Cell( { label, text } ) {
	return <td data-label={ label }>{ text === null ? <NoData /> : text }</td>;
}

/**
 * Results filters from the URL.
 *
 * @param {string} search location.search.
 * @return {{verdict:string,kind:string,from:string,to:string,sort:string}} Filters.
 */
export function readResultsArgs( search ) {
	const p = new URLSearchParams( search );
	const date = ( v ) => ( /^\d{4}-\d{2}-\d{2}$/.test( v || '' ) ? v : '' );
	const verdict = p.get( 'verdict' ) || '';
	const sort = p.get( 'rsort' ) || '';
	return {
		verdict: VERDICTS.includes( verdict ) ? verdict : '',
		kind: ( p.get( 'kind' ) || '' )
			.replace( /[^a-z_]/g, '' )
			.slice( 0, 40 ),
		from: date( p.get( 'from' ) ),
		to: date( p.get( 'to' ) ),
		sort: RESULT_SORTS.includes( sort ) ? sort : 'newest',
	};
}

/**
 * GET /outcomes query.
 *
 * @param {Object} f    Filters.
 * @param {number} page Page.
 * @return {Object} Query.
 */
export function outcomesQuery( f, page ) {
	const q = {
		page,
		per_page: RESULTS_PER_PAGE,
		orderby: 'id',
		order: f.sort === 'oldest' ? 'asc' : 'desc',
	};
	[ 'verdict', 'from', 'to' ].forEach( ( k ) => {
		if ( f[ k ] ) {
			q[ k ] = f[ k ];
		}
	} );
	return q;
}

/**
 * Rows of the loaded page after the client-side change kind filter and verdict sort.
 *
 * @param {Array}  rows Rows.
 * @param {Object} f    Filters.
 * @return {Array} Rows.
 */
export function viewRows( rows, f ) {
	let out = f.kind
		? rows.filter( ( r ) => String( r.change_kind || '' ) === f.kind )
		: rows.slice();
	if ( f.sort === 'verdict' ) {
		const rank = ( r ) => {
			const i = VERDICTS.indexOf( r.verdict );
			return i < 0 ? VERDICTS.length : i;
		};
		out = out
			.map( ( r, i ) => [ r, i ] )
			.sort(
				( x, y ) => rank( x[ 0 ] ) - rank( y[ 0 ] ) || x[ 1 ] - y[ 1 ]
			)
			.map( ( x ) => x[ 0 ] );
	}
	return out;
}

export default function Results( { canManage } ) {
	const { fetchOutcomes } = useDispatch( STORE_NAME );
	const slice = useSelect(
		( select ) => select( STORE_NAME ).getOutcomes(),
		[]
	);
	const [ f, setF ] = useState( () =>
		readResultsArgs( window.location.search )
	);
	const [ page, setPage ] = useState( 1 );
	const [ reload, setReload ] = useState( 0 );

	const oldest = f.sort === 'oldest';
	const { verdict, from, to } = f;
	useEffect( () => {
		fetchOutcomes(
			outcomesQuery(
				{ verdict, from, to, sort: oldest ? 'oldest' : 'newest' },
				page
			)
		);
	}, [ fetchOutcomes, verdict, from, to, oldest, page, reload ] );

	const change = ( patch ) => {
		const next = { ...f, ...patch };
		setF( next );
		setArgs( {
			verdict: next.verdict,
			kind: next.kind,
			from: next.from,
			to: next.to,
			rsort: next.sort === 'newest' ? '' : next.sort,
		} );
		if ( ! ( 'kind' in patch ) ) {
			setPage( 1 );
		}
	};

	const data = slice.data;
	const rows = data && Array.isArray( data.items ) ? data.items : [];
	const total = data ? Number( data.total ) || 0 : 0;
	const summary = data && Array.isArray( data.summary ) ? data.summary : [];
	const shown = viewRows( rows, f );
	const kinds = [
		...new Set(
			rows
				.map( ( r ) => String( r.change_kind || '' ) )
				.concat( f.kind ? [ f.kind ] : [] )
		),
	].filter( Boolean );
	const L = {
		post: __( 'Post', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		change: __(
			'Change',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		measured: __(
			'Measured',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		clicks: __(
			'Clicks',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		impressions: __(
			'Impressions',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		ctr: __(
			'Click rate',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		position: __(
			'Position',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		trend: __(
			'Site trend',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		verdict: __(
			'Verdict',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	};

	// WP-QA-d3: before the first answer show one skeleton only. The summary lines and the
	// change-kind options (which widen the filter row) come with the data, so drawing the
	// filters first and the summary later pushed everything below them down.
	const first = ! data && ! slice.error;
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
	} else if ( ! shown.length ) {
		body = (
			<p className="bbai-report__empty">
				{ __(
					'No results yet. BuddyBot measures each applied change about 31 days later.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	} else {
		body = (
			<table className="widefat striped bbai-report__table bbai-results__table">
				<caption>
					{ __(
						'Applied changes with numbers from before and after (about 28 days each)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</caption>
				<thead>
					<tr>
						{ Object.keys( L ).map( ( k ) => (
							<th key={ k } scope="col">
								{ k === 'position'
									? __(
											'Position (lower is better)',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										)
									: L[ k ] }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ shown.map( ( r ) => (
						<tr key={ r.suggestion_id }>
							<td data-label={ L.post }>
								<PostLink
									title={ r.post_title }
									link={ r.edit_link }
									id={ r.post_id }
								/>
							</td>
							<td data-label={ L.change }>
								{ kindLabel( r.change_kind ) }
							</td>
							<Cell
								label={ L.measured }
								text={
									r.measured_gmt
										? timeText( r.measured_gmt )
										: null
								}
							/>
							<Cell
								label={ L.clicks }
								text={ pairText( r, 'clicks' ) }
							/>
							<Cell
								label={ L.impressions }
								text={ pairText( r, 'impressions' ) }
							/>
							<Cell
								label={ L.ctr }
								text={ pairText( r, 'ctr' ) }
							/>
							<Cell
								label={ L.position }
								text={ pairText( r, 'position' ) }
							/>
							<Cell
								label={ L.trend }
								text={ trendText( r.site_trend_pct ) }
							/>
							<td data-label={ L.verdict }>
								<Verdict value={ r.verdict } />
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
		);
	}

	return (
		<section
			className="bbai-report bbai-results"
			aria-labelledby="bbai-results-title"
		>
			<h2 id="bbai-results-title">
				{ __(
					'Results',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			<p className="bbai-results__caution">
				<Icon icon="info-outline" size={ 16 } />
				{ __(
					"Search results change for many reasons. This compares before and after. It doesn't prove the change made the difference.",
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			{ first && <Skeleton lines={ 5 } /> }
			{ ! first && summary.length > 0 && (
				<ul className="bbai-results__summary">
					{ summary.map( ( line, i ) => (
						<li key={ i }>{ String( line ) }</li>
					) ) }
				</ul>
			) }
			{ ! first && (
				<>
					<div className="bbai-filters">
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ L.verdict }
							value={ f.verdict }
							options={ [
								{
									value: '',
									label: __(
										'Any verdict',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
								...VERDICTS.map( ( v ) => ( {
									value: v,
									label: verdictInfo( v ).label,
								} ) ),
							] }
							onChange={ ( v ) => change( { verdict: v } ) }
						/>
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Change type',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
							value={ f.kind }
							options={ [
								{
									value: '',
									label: __(
										'Any change',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
								...kinds.map( ( k ) => ( {
									value: k,
									label: kindLabel( k ),
								} ) ),
							] }
							onChange={ ( v ) => change( { kind: v } ) }
						/>
						<DateRange
							from={ f.from }
							to={ f.to }
							onChange={ change }
						/>
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Sort by',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
							value={ f.sort }
							options={ [
								{
									value: 'newest',
									label: __(
										'Newest first',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
								{
									value: 'oldest',
									label: __(
										'Oldest first',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
								{
									value: 'verdict',
									label: __(
										'Verdict (this page)',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
							] }
							onChange={ ( v ) => change( { sort: v } ) }
						/>
						<ExportButton
							kind="outcomes"
							from={ f.from }
							to={ f.to }
							canManage={ canManage }
						/>
					</div>
					<p className="bbai-filters__note">
						{ __(
							'The change type filter and verdict sort only affect this page.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
					<ExportNote kind="outcomes" canManage={ canManage } />
				</>
			) }
			{ ! first && body }
			{ ! first && (
				<Pager
					total={ total }
					page={ page }
					perPage={ RESULTS_PER_PAGE }
					onPage={ setPage }
					label={ ( n ) =>
						sprintf(
							/* translators: %d: number of results. */
							_n(
								'%d result',
								'%d results',
								n,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							n
						)
					}
				/>
			) }
		</section>
	);
}
