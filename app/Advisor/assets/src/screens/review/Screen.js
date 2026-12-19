/**
 * Review screen (page=bbai-review; WP-19a): workspace (`view=workspace`, default) or the
 * "All suggestions" list (`view=list`). URL state: view, suggestion, status, type, sort, s
 * (history.replaceState). `list_open` and `sort` are also saved per user in
 * `/ui-state review` (debounced; no request when unchanged). Keyboard shortcuts are off when
 * `review.shortcuts === false`.
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { useUrlState } from '../../shell';
import Workspace from './Workspace';
import ListView from './ListView';
import ReviewNav from './ReviewNav';
import { ReviewBar } from './ReviewMeta';
import Results from './Results';
import History from './History';
import ExportButton, { ExportNote } from './ExportButton';
import ShortcutDialog from './ShortcutDialog';
import useShortcuts, { useShortcut } from './useShortcuts';
import { SORTS, VIEWS, readArgs, setArgs } from './util';
import './review.scss';

export default function Screen() {
	const { fetchStatus, fetchUiState, saveUiState, setReview } =
		useDispatch( STORE_NAME );
	const ui = useSelect( ( select ) => select( STORE_NAME ).getUiState(), [] );
	const queue = useSelect(
		( select ) => select( STORE_NAME ).getSuggestions(),
		[]
	);
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	const canManage = !! ( boot && boot.caps && boot.caps.manage );
	const [ args ] = useState( () => readArgs( window.location.search ) );
	const [ view, setView ] = useUrlState( 'view', VIEWS, 'workspace' );
	const [ sort, setSortUrl ] = useUrlState( 'sort', SORTS, 'impact' );
	const [ listOpen, setListOpen ] = useState( true );
	const [ help, setHelp ] = useState( false );
	const saved = useRef( null );

	useEffect( () => {
		fetchStatus();
		fetchUiState();
	}, [ fetchStatus, fetchUiState ] );

	// First ui-state answer: adopt the saved list_open, and the saved sort unless the URL has one.
	const stored = ui.data && ui.data.review ? ui.data.review : null;
	useEffect( () => {
		if ( ! ui.data || saved.current ) {
			return;
		}
		const r = ui.data.review || {};
		const open = r.list_open !== false;
		const s = ! args.sort && SORTS.includes( r.sort ) ? r.sort : sort;
		saved.current = { list_open: open, sort: s };
		setListOpen( open );
		if ( s !== sort ) {
			setSortUrl( s );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- first answer only.
	}, [ ui.data ] );

	// Debounced save; nothing is sent when the values did not change.
	useEffect( () => {
		const was = saved.current;
		if ( ! was || ( was.list_open === listOpen && was.sort === sort ) ) {
			return undefined;
		}
		const t = window.setTimeout( () => {
			saved.current = { list_open: listOpen, sort };
			saveUiState( { review: { list_open: listOpen, sort } } );
		}, 500 );
		return () => window.clearTimeout( t );
	}, [ listOpen, sort, saveUiState ] );

	// The empty workspace already offers the one primary Run BuddyBot now (UIX-040).
	const emptyQueue =
		view === 'workspace' &&
		!! queue.data &&
		! queue.isLoading &&
		( queue.data.items || [] ).length === 0;
	const shortcutsOn = ! ( stored && stored.shortcuts === false );
	useShortcuts( shortcutsOn && ! help );
	useShortcut(
		'?',
		__(
			'Show keyboard shortcuts',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		() => setHelp( true )
	);

	const open = ( id ) => {
		setReview( { current: id } );
		setArgs( { suggestion: id, status: '', type: '', s: '' } );
		setView( 'workspace' );
	};

	return (
		<div className="bbai-review-screen">
			<div className="bbai-review-head">
				<ReviewNav
					view={ view }
					onChange={ ( v ) => {
						if ( v !== 'list' ) {
							setArgs( { status: '', type: '', s: '' } );
						}
						setView( v );
					} }
				/>
				<ReviewBar canManage={ canManage } runNow={ ! emptyQueue } />
			</div>
			{ view === 'list' && (
				<>
					<div className="bbai-report__export">
						<ExportNote
							kind="suggestions"
							canManage={ canManage }
						/>
						<ExportButton
							kind="suggestions"
							canManage={ canManage }
						/>
					</div>
					<ListView
						args={ readArgs( window.location.search ) }
						sort={ sort }
						onSort={ setSortUrl }
						onOpen={ open }
					/>
				</>
			) }
			{ view === 'results' && <Results canManage={ canManage } /> }
			{ view === 'history' && <History canManage={ canManage } /> }
			{ view === 'workspace' && (
				<Workspace
					sort={ sort }
					listOpen={ listOpen }
					onToggleList={ () => setListOpen( ! listOpen ) }
					initialId={ args.suggestion }
					onShortcuts={ () => setHelp( true ) }
					shortcutsOn={ shortcutsOn }
				/>
			) }
			{ help && <ShortcutDialog onClose={ () => setHelp( false ) } /> }
		</div>
	);
}
