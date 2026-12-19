/**
 * Log table (WP-18e): `widefat` table (DataViews over the 120 KB entry budget), server pages
 * of 50, search + Level + Run filters. Rows are focusable: Enter opens the entry drawer,
 * Arrow Up/Down move between rows. Stacked cards at 782px (CSS).
 */
import { Button, SearchControl, SelectControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { Skeleton } from '../../shell';
import EntryDrawer from './EntryDrawer';
import Level from './Level';
import {
	LEVEL_KEYS,
	PER_PAGE,
	groupRepeats,
	levelCounts,
	levelInfo,
	shortTime,
	timeText,
} from './util';

/**
 * Reads the entry=<id> deep link.
 *
 * @return {number} Id or 0.
 */
export function entryFromUrl() {
	const v = new URLSearchParams( window.location.search ).get( 'entry' );
	return v && /^\d+$/.test( v ) ? Number( v ) : 0;
}

function setEntryUrl( id ) {
	const url = new URL( window.location.href );
	if ( id ) {
		url.searchParams.set( 'entry', String( id ) );
	} else {
		url.searchParams.delete( 'entry' );
	}
	window.history.replaceState( null, '', url.toString() );
}

export default function LogTable( { reloadKey = 0 } ) {
	const { fetchLogs, fetchRunList } = useDispatch( STORE_NAME );
	const { logs, runList } = useSelect(
		( select ) => ( {
			logs: select( STORE_NAME ).getLogs(),
			runList: select( STORE_NAME ).getRunList(),
		} ),
		[]
	);
	const [ search, setSearch ] = useState( '' );
	// WP-QA-d9 DQ-25: levels switched off with the chips (filters the loaded page).
	const [ hidden, setHidden ] = useState( [] );
	const [ runId, setRunId ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ openId, setOpenId ] = useState( () => entryFromUrl() );
	const [ returnTo, setReturnTo ] = useState( null );
	const rows = useRef( {} );

	useEffect( () => {
		fetchRunList( { per_page: 50 } );
	}, [ fetchRunList ] );

	useEffect( () => {
		const q = { page, per_page: PER_PAGE };
		if ( search ) {
			q.search = search;
		}
		if ( runId ) {
			q.run_id = Number( runId );
		}
		fetchLogs( q );
	}, [ fetchLogs, search, runId, page, reloadKey ] );

	const items = useMemo(
		() => ( logs.data && logs.data.items ) || [],
		[ logs.data ]
	);
	const total = ( logs.data && logs.data.total ) || 0;
	const pages = Math.max( 1, Math.ceil( total / PER_PAGE ) );
	// Totals per level from the server header (follow run, search and dates, not the level
	// chips, so they stay put while one level is selected); the loaded page is the fallback.
	const serverCounts = logs.data && logs.data.counts;
	const counts = useMemo(
		() => serverCounts || levelCounts( items ),
		[ serverCounts, items ]
	);
	const shown = useMemo(
		() =>
			items.filter(
				( r ) => ! hidden.includes( levelInfo( r.level ).key )
			),
		[ items, hidden ]
	);
	// WP-QA-d9 DQ-27: consecutive identical entries drawn as one row with a count.
	const groups = useMemo( () => groupRepeats( shown ), [ shown ] );
	const filtered = !! ( search || runId || hidden.length );
	const toggleLevel = ( key ) =>
		setHidden(
			hidden.includes( key )
				? hidden.filter( ( k ) => k !== key )
				: [ ...hidden, key ]
		);

	const open = ( id, node ) => {
		setReturnTo( node || null );
		setOpenId( id );
		setEntryUrl( id );
	};
	const close = () => {
		setOpenId( 0 );
		setEntryUrl( 0 );
	};
	const onRowKey = ( event, index, id ) => {
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			open( id, event.currentTarget );
		} else if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
			event.preventDefault();
			const next =
				groups[ index + ( event.key === 'ArrowDown' ? 1 : -1 ) ];
			if ( next && rows.current[ next.row.id ] ) {
				rows.current[ next.row.id ].focus();
			}
		}
	};
	const runs = ( runList.data && runList.data.items ) || [];
	const index = items.findIndex( ( r ) => r.id === openId );

	return (
		<div className="bbai-logtable">
			<div className="bbai-filters">
				<SearchControl
					__nextHasNoMarginBottom
					label={ __(
						'Search messages, stages and run IDs',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ search }
					onChange={ ( v ) => {
						setSearch( v );
						setPage( 1 );
					} }
				/>
				<div
					className="bbai-levelchips"
					role="group"
					aria-label={ __(
						'Level',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				>
					{ LEVEL_KEYS.map( ( key ) => {
						const on = ! hidden.includes( key );
						return (
							<Button
								key={ key }
								size="compact"
								className={ `bbai-levelchip bbai-levelchip--${ key }${
									on ? ' is-on' : ''
								}` }
								aria-pressed={ on }
								onClick={ () => toggleLevel( key ) }
							>
								<span>{ levelInfo( key ).label }</span>
								<span className="bbai-levelchip__n">
									{ ( counts[ key ] || 0 ).toLocaleString() }
								</span>
							</Button>
						);
					} ) }
				</div>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					hideLabelFromVision
					label={ __(
						'Filter by run',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ runId }
					options={ [
						{
							value: '',
							label: __(
								'All runs',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
						...runs.map( ( r ) => ( {
							value: String( r.id ),
							label: sprintf(
								/* translators: %d: run number. */
								__(
									'Run #%d',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								r.id
							),
						} ) ),
					] }
					onChange={ ( v ) => {
						setRunId( v );
						setPage( 1 );
					} }
				/>
				{ !! logs.data && (
					<span className="bbai-filters__count">
						{ hidden.length
							? sprintf(
									/* translators: 1: entries shown, 2: entries on this page. */
									__(
										'%1$d of %2$d on this page',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									shown.length,
									items.length
								)
							: sprintf(
									/* translators: %d: number of log entries. */
									_n(
										'%d entry',
										'%d entries',
										total,
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									total
								) }
					</span>
				) }
			</div>
			{ logs.isLoading && ! items.length && <Skeleton lines={ 5 } /> }
			{ logs.error && (
				<p className="bbai-error" role="alert">
					{ logs.error.message }
				</p>
			) }
			{ ! logs.isLoading && ! logs.error && ! shown.length && (
				<p className="bbai-empty">
					{ filtered
						? __(
								'No log entries match.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							)
						: __(
								'Nothing has been logged yet.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
				</p>
			) }
			{ shown.length > 0 && (
				<table
					className="widefat striped bbai-table bbai-table--logs"
					data-bbai-tour="log-table"
				>
					<caption className="screen-reader-text">
						{ __(
							'Log entries. Press Enter on a row to open it.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</caption>
					<colgroup>
						<col className="bbai-col--time" />
						<col className="bbai-col--level" />
						<col className="bbai-col--stage" />
						<col className="bbai-col--run" />
						<col />
					</colgroup>
					<thead>
						<tr>
							<th scope="col">
								{ __(
									'Time',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col">
								{ __(
									'Level',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col">
								{ __(
									'Stage',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col">
								{ __(
									'Run',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col">
								{ __(
									'Message',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ groups.map( ( { row, n }, i ) => (
							<tr
								key={ row.id }
								ref={ ( node ) =>
									( rows.current[ row.id ] = node )
								}
								tabIndex={ 0 }
								className="bbai-row"
								onClick={ ( e ) =>
									open( row.id, e.currentTarget )
								}
								onKeyDown={ ( e ) => onRowKey( e, i, row.id ) }
							>
								<td
									className="bbai-col-time"
									data-label={ __(
										'Time',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								>
									<time
										dateTime={ `${ String(
											row.time || ''
										).replace( ' ', 'T' ) }Z` }
										title={ timeText( row.time ) }
									>
										{ shortTime( row.time ) }
									</time>
								</td>
								<td
									data-label={ __(
										'Level',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								>
									<Level level={ row.level } />
								</td>
								<td
									data-label={ __(
										'Stage',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								>
									{ row.channel }
								</td>
								<td
									data-label={ __(
										'Run',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								>
									{ row.run_id ? `#${ row.run_id }` : '-' }
								</td>
								<td
									data-label={ __(
										'Message',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								>
									{ row.message }
									{ n > 1 && (
										<span
											className="bbai-repeat"
											title={ sprintf(
												/* translators: %d: number of identical entries in a row. */
												__(
													'Repeated %d times in a row',
													'buddybot-ai-custom-ai-assistant-and-chat-agent'
												),
												n
											) }
										>
											<span aria-hidden="true">
												{ `\u00d7${ n }` }
											</span>
											<span className="screen-reader-text">
												{ sprintf(
													/* translators: %d: number of identical entries in a row. */
													__(
														'Repeated %d times in a row',
														'buddybot-ai-custom-ai-assistant-and-chat-agent'
													),
													n
												) }
											</span>
										</span>
									) }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ total > PER_PAGE && (
				<div className="bbai-pager">
					<Button
						variant="secondary"
						disabled={ page <= 1 }
						onClick={ () => setPage( page - 1 ) }
					>
						{ __(
							'Previous page',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
					<span>
						{ sprintf(
							/* translators: 1: page number, 2: number of pages. */
							__(
								'Page %1$d of %2$d',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							page,
							pages
						) }
					</span>
					<Button
						variant="secondary"
						disabled={ page >= pages }
						onClick={ () => setPage( page + 1 ) }
					>
						{ __(
							'Next page',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				</div>
			) }
			<EntryDrawer
				id={ openId }
				returnTo={ returnTo }
				onClose={ close }
				onPrev={
					index > 0
						? () => open( items[ index - 1 ].id, returnTo )
						: null
				}
				onNext={
					index >= 0 && index < items.length - 1
						? () => open( items[ index + 1 ].id, returnTo )
						: null
				}
			/>
		</div>
	);
}
