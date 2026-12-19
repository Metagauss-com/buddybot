/**
 * "All suggestions" list view (WP-19a, `view=list`): `widefat striped` table (no DataViews,
 * over budget per the 18e spike), search (300 ms debounce, `/` focuses it), Status and Type
 * filters, sort, server pages of 50 with X-WP-Total. Selection: checkboxes and "Select all on
 * this page" only (never across pages), at most 50; the only bulk action is Discard (D-032).
 * Stacked cards at 782px (CSS).
 */
import {
	Button,
	Notice,
	SearchControl,
	SelectControl,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { STORE_NAME } from '../../store';
import { post } from '../../api/client';
import { Skeleton } from '../../shell';
import { useToast } from '../../shell/Toasts';
import { timeText } from '../logs/util';
import { StatusChip, TypeLabel } from './Chips';
import BulkDiscardDialog, { bulkBody } from './BulkDiscardDialog';
import { useShortcut } from './useShortcuts';
import {
	LIST_STATUSES,
	MAX_BULK,
	PER_PAGE,
	displayTitle,
	TYPES,
	failText,
	listQuery,
	setArgs,
	statusInfo,
	typeInfo,
} from './util';

export default function ListView( { args, sort, onSort, onOpen } ) {
	const { fetchSuggestions, setReview, noteError } =
		useDispatch( STORE_NAME );
	const { list, review } = useSelect(
		( select ) => ( {
			list: select( STORE_NAME ).getSuggestions(),
			review: select( STORE_NAME ).getReview(),
		} ),
		[]
	);
	const toast = useToast();
	const [ status, setStatus ] = useState( args.status );
	const [ type, setType ] = useState( args.type );
	const [ text, setText ] = useState( args.s );
	const [ s, setS ] = useState( args.s );
	const [ page, setPage ] = useState( 1 );
	const [ asking, setAsking ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ reload, setReload ] = useState( 0 );
	const searchRef = useRef( null );

	useShortcut(
		'/',
		__(
			'Search the list',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		() => {
			const input =
				searchRef.current &&
				searchRef.current.querySelector( 'input[type="search"]' );
			if ( input ) {
				input.focus();
			}
		}
	);

	useEffect( () => {
		const t = window.setTimeout( () => {
			setS( text );
			setPage( 1 );
		}, 300 );
		return () => window.clearTimeout( t );
	}, [ text ] );

	useEffect( () => {
		setArgs( { status, type, s } );
		fetchSuggestions( listQuery( { status, type, s, sort, page } ) );
	}, [ fetchSuggestions, status, type, s, sort, page, reload ] );

	const data = list.data || { items: [], total: 0 };
	const items = data.items || [];
	const total = data.total || 0;
	const pages = Math.max( 1, Math.ceil( total / PER_PAGE ) );
	const selected = review.selected;
	const failed = review.failed;
	const filtered = !! ( status || type || s );
	const pageIds = items.map( ( r ) => r.id ).slice( 0, MAX_BULK );
	const allOnPage =
		pageIds.length > 0 &&
		pageIds.every( ( id ) => selected.includes( id ) );

	const toggle = ( id ) => {
		if ( selected.includes( id ) ) {
			setReview( { selected: selected.filter( ( x ) => x !== id ) } );
		} else if ( selected.length < MAX_BULK ) {
			setReview( { selected: [ ...selected, id ] } );
		}
	};
	const toggleAll = () => setReview( { selected: allOnPage ? [] : pageIds } );

	const discard = async ( mode, reason ) => {
		setBusy( true );
		try {
			const out = await post(
				'/suggestions/bulk-discard',
				bulkBody( selected, mode, reason )
			);
			const done = ( out && out.done ) || [];
			const fails = ( out && out.failed ) || [];
			const msg = sprintf(
				/* translators: %d: number of suggestions. */
				_n(
					'%d suggestion discarded.',
					'%d suggestions discarded.',
					done.length,
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				done.length
			);
			speak( msg );
			toast(
				fails.length
					? msg +
							' ' +
							sprintf(
								/* translators: %d: number of suggestions. */
								_n(
									"%d couldn't be discarded.",
									"%d couldn't be discarded.",
									fails.length,
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								fails.length
							)
					: msg,
				{ status: fails.length ? 'warning' : 'success' }
			);
			const map = {};
			fails.forEach( ( f ) => ( map[ f.id ] = f.code ) );
			setReview( {
				selected: fails.map( ( f ) => f.id ),
				failed: map,
			} );
			setAsking( false );
			setReload( reload + 1 );
		} catch ( error ) {
			noteError( error );
			toast( error.message, { status: 'error' } );
		}
		setBusy( false );
	};

	// Changing a filter or page keeps the selection only for rows still visible.
	useEffect( () => {
		const ids = new Set( items.map( ( r ) => r.id ) );
		if ( selected.some( ( id ) => ! ids.has( id ) ) && ! list.isLoading ) {
			setReview( {
				selected: selected.filter( ( id ) => ids.has( id ) ),
			} );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- run when the page changes.
	}, [ items ] );

	let body;
	if ( list.isLoading && ! items.length ) {
		body = (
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
		body = (
			<Notice status="error" isDismissible={ false }>
				<p>{ list.error.message }</p>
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
	} else if ( ! items.length ) {
		body = (
			<p className="bbai-list__empty">
				{ filtered
					? __(
							'No suggestions match these filters.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						)
					: __(
							'No suggestions yet. Run BuddyBot to create some.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
			</p>
		);
	} else {
		body = (
			<>
				{ [].concat( status || [] ).includes( 'discarded_idea' ) && (
					<p className="bbai-list__note">
						{ __(
							'Discarded suggestions can come back if your data changes.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				) }
				<table className="widefat striped bbai-list__table">
					<caption>
						{ sprintf(
							/* translators: 1: page, 2: pages. */
							__(
								'All suggestions, page %1$d of %2$d',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							page,
							pages
						) }
					</caption>
					<thead>
						<tr>
							<td className="check-column">
								<input
									type="checkbox"
									id="bbai-select-page"
									checked={ allOnPage }
									onChange={ toggleAll }
								/>
								<label
									htmlFor="bbai-select-page"
									className="screen-reader-text"
								>
									{ __(
										'Select all on this page',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</label>
							</td>
							<th scope="col">
								{ __(
									'Title',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col">
								{ __(
									'Type',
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
									'Created',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ items.map( ( r ) => {
							const title =
								displayTitle( r.title ).text ||
								__(
									'(no title)',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								);
							return (
								<tr key={ r.id }>
									<th scope="row" className="check-column">
										<input
											type="checkbox"
											id={ `bbai-sel-${ r.id }` }
											checked={ selected.includes(
												r.id
											) }
											disabled={
												! selected.includes( r.id ) &&
												selected.length >= MAX_BULK
											}
											onChange={ () => toggle( r.id ) }
										/>
										<label
											htmlFor={ `bbai-sel-${ r.id }` }
											className="screen-reader-text"
										>
											{ sprintf(
												/* translators: %s: suggestion title. */
												__(
													'Select %s',
													'buddybot-ai-custom-ai-assistant-and-chat-agent'
												),
												title
											) }
										</label>
									</th>
									<td
										data-label={ __(
											'Title',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									>
										<a
											href={ `?page=bbai-review&suggestion=${ r.id }` }
											title={
												displayTitle( r.title ).cut
													? r.title
													: undefined
											}
											onClick={ ( e ) => {
												e.preventDefault();
												onOpen( r.id );
											} }
										>
											{ title }
										</a>
										{ failed[ r.id ] && (
											<p className="bbai-list__failed">
												{ failText( failed[ r.id ] ) }
											</p>
										) }
									</td>
									<td
										data-label={ __(
											'Type',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									>
										<TypeLabel type={ r.type } />
									</td>
									<td
										data-label={ __(
											'Status',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									>
										<StatusChip
											status={ r.status }
											recheck={
												!! Number( r.needs_recheck )
											}
										/>
									</td>
									<td
										data-label={ __(
											'Created',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									>
										{ timeText( r.created_gmt ) }
									</td>
								</tr>
							);
						} ) }
					</tbody>
				</table>
			</>
		);
	}

	return (
		<div className="bbai-list">
			<h2 id="bbai-list-title">
				{ __(
					'All suggestions',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			<div className="bbai-filters">
				<div ref={ searchRef }>
					<SearchControl
						__nextHasNoMarginBottom
						label={ __(
							'Filter suggestions',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						value={ text }
						onChange={ setText }
					/>
				</div>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __(
						'Status',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ status }
					options={ [
						{
							value: '',
							label: __(
								'All statuses',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
						...LIST_STATUSES.map( ( v ) => ( {
							value: v,
							label: statusInfo( v ).label,
						} ) ),
					] }
					onChange={ ( v ) => {
						setStatus( v );
						setPage( 1 );
					} }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __(
						'Type',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ type }
					options={ [
						{
							value: '',
							label: __(
								'All types',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
						...TYPES.map( ( v ) => ( {
							value: v,
							label: typeInfo( v ).label,
						} ) ),
					] }
					onChange={ ( v ) => {
						setType( v );
						setPage( 1 );
					} }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __(
						'Sort by',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ sort }
					options={ [
						{
							value: 'impact',
							label: __(
								'Biggest estimated gain',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
						{
							value: 'new',
							label: __(
								'Newest',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
					] }
					onChange={ onSort }
				/>
			</div>
			<div className="bbai-list__bulk">
				<Button
					variant="secondary"
					isDestructive
					disabled={ ! selected.length }
					onClick={ () => setAsking( true ) }
				>
					{ __(
						'Discard selected',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
				<span aria-live="polite">
					{ selected.length > 0 &&
						sprintf(
							/* translators: 1: selected, 2: maximum. */
							__(
								'%1$d selected, up to %2$d',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							selected.length,
							MAX_BULK
						) }
				</span>
			</div>
			{ body }
			{ total > 0 && (
				<div className="bbai-pager">
					<span>
						{ sprintf(
							/* translators: %d: number of suggestions. */
							_n(
								'About %d suggestion',
								'About %d suggestions',
								total,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							total
						) }
					</span>
					<Button
						variant="tertiary"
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
							/* translators: 1: page, 2: pages. */
							__(
								'Page %1$d of %2$d',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							page,
							pages
						) }
					</span>
					<Button
						variant="tertiary"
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
			{ asking && (
				<BulkDiscardDialog
					count={ selected.length }
					isBusy={ busy }
					onConfirm={ discard }
					onCancel={ () => setAsking( false ) }
				/>
			) }
		</div>
	);
}
