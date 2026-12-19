/**
 * Log table (WP-18e): `widefat` table (DataViews over the 120 KB entry budget), server pages
 * of 50, search + Level + Run filters. Rows are focusable: Enter opens the entry drawer,
 * Arrow Up/Down move between rows. Stacked cards at 782px (CSS).
 */
import { Button, SearchControl, SelectControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { Skeleton } from '../../shell';
import EntryDrawer from './EntryDrawer';
import Level from './Level';
import { PER_PAGE, levelOptions, shortTime, timeText } from './util';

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
	const [ level, setLevel ] = useState( '' );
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
		if ( level ) {
			q.level = level;
		}
		if ( runId ) {
			q.run_id = Number( runId );
		}
		fetchLogs( q );
	}, [ fetchLogs, search, level, runId, page, reloadKey ] );

	const items = ( logs.data && logs.data.items ) || [];
	const total = ( logs.data && logs.data.total ) || 0;
	const pages = Math.max( 1, Math.ceil( total / PER_PAGE ) );
	const filtered = !! ( search || level || runId );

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
				items[ index + ( event.key === 'ArrowDown' ? 1 : -1 ) ];
			if ( next && rows.current[ next.id ] ) {
				rows.current[ next.id ].focus();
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
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __(
						'Level',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ level }
					options={ levelOptions() }
					onChange={ ( v ) => {
						setLevel( v );
						setPage( 1 );
					} }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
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
			</div>
			{ logs.isLoading && ! items.length && <Skeleton lines={ 5 } /> }
			{ logs.error && (
				<p className="bbai-error" role="alert">
					{ logs.error.message }
				</p>
			) }
			{ ! logs.isLoading && ! logs.error && ! items.length && (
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
			{ items.length > 0 && (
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
						{ items.map( ( row, i ) => (
							<tr
								key={ row.id }
								ref={ ( n ) => ( rows.current[ row.id ] = n ) }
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
