/**
 * Data store `bbai`. Each remote slice is { data, isLoading, error }.
 */
import { createReduxStore, register } from '@wordpress/data';
import { get, put, post, del, getWithHeaders } from '../api/client';
import { runIsActive } from './runs';
import { detailActions, detailReducer, detailSelectors } from './detail';

export const STORE_NAME = 'bbai';

const EMPTY = { data: null, isLoading: false, error: null };

const LIST = { items: [], isLoading: false, error: null, cursor: 0 };

export const NOTICE_LISTS = [ 'drawer', 'tab', 'needs' ];

/**
 * Applies fn to the items of every notice list.
 *
 * @param {Object}   notices Notices state.
 * @param {Function} fn      items => items.
 * @return {Object} New notices state.
 */
function eachList( notices, fn ) {
	const out = {};
	NOTICE_LISTS.forEach( ( k ) => {
		out[ k ] = { ...notices[ k ], items: fn( notices[ k ].items ) };
	} );
	return out;
}

const DEFAULT_STATE = {
	boot: {},
	status: EMPTY,
	uiState: EMPTY,
	onboarding: EMPTY,
	connections: EMPTY,
	estimate: EMPTY,
	voice: EMPTY,
	health: EMPTY,
	insights: EMPTY,
	dashboard: EMPTY,
	entitlements: EMPTY,
	// Settings (WP-18d).
	settings: EMPTY,
	prefs: EMPTY,
	budget: EMPTY,
	discards: EMPTY,
	// Logs and health (WP-18e). Log rows are redacted server-side; bundle/CSV bodies never
	// enter the store.
	logs: EMPTY,
	runList: EMPTY,
	ledger: EMPTY,
	// Review (WP-19a): one paged list { items, total, query } for the queue or the list view,
	// and the per-screen review state (current id, list selection).
	suggestions: EMPTY,
	review: { current: 0, selected: [], failed: {} },
	// Results and history (WP-19d): { items, total, query } (+ summary for outcomes). CSV
	// export bodies never enter the store.
	outcomes: EMPTY,
	history: EMPTY,
	// Suggestion detail (WP-19b): entries keyed by id (current, previous and next only).
	detail: {},
	// Reserved for the AI refine tab (D-038): stays empty in v1.
	refine: {},
	// WP-18c: one unread value for bell, tab and admin bar (UIX-042).
	unread: null,
	notices: {
		drawer: LIST,
		tab: LIST,
		needs: LIST,
	},
	// WP-19e: open Drawer/ConfirmDialog count; tours never auto-start while one is open.
	app: {
		sessionExpired: false,
		moduleOff: false,
		overlays: 0,
		overlayOpen: false,
	},
};

export function reducer( state = DEFAULT_STATE, action ) {
	switch ( action.type ) {
		case 'SET_BOOT':
			return { ...state, boot: action.boot || {} };
		case 'SLICE_START':
			return {
				...state,
				[ action.slice ]: {
					...state[ action.slice ],
					isLoading: true,
					error: null,
				},
			};
		case 'SLICE_DONE':
			return {
				...state,
				[ action.slice ]: {
					data: action.data,
					isLoading: false,
					error: null,
				},
			};
		case 'SLICE_FAIL':
			return {
				...state,
				[ action.slice ]: {
					...state[ action.slice ],
					isLoading: false,
					error: action.error,
				},
			};
		case 'SET_UNREAD':
			return {
				...state,
				unread: Math.max( 0, Number( action.count ) || 0 ),
			};
		case 'NOTICES_START':
			return {
				...state,
				notices: {
					...state.notices,
					[ action.list ]: {
						...state.notices[ action.list ],
						items: action.append
							? state.notices[ action.list ].items
							: [],
						isLoading: true,
						error: null,
					},
				},
			};
		case 'NOTICES_DONE':
			return {
				...state,
				notices: {
					...state.notices,
					[ action.list ]: {
						items: action.append
							? [
									...state.notices[ action.list ].items,
									...action.items,
								]
							: action.items,
						isLoading: false,
						error: null,
						cursor: action.cursor,
					},
				},
			};
		case 'NOTICES_FAIL':
			return {
				...state,
				notices: {
					...state.notices,
					[ action.list ]: {
						...state.notices[ action.list ],
						isLoading: false,
						error: action.error,
					},
				},
			};
		case 'NOTICE_UPDATE':
			return {
				...state,
				notices: eachList( state.notices, ( items ) =>
					items.map( ( n ) =>
						n.id === action.notice.id
							? { ...n, ...action.notice }
							: n
					)
				),
			};
		case 'NOTICE_REMOVE':
			return {
				...state,
				notices: eachList( state.notices, ( items ) =>
					items.filter( ( n ) => n.id !== action.id )
				),
			};
		case 'NOTICES_SET_READ':
			return {
				...state,
				notices: eachList( state.notices, ( items ) =>
					items.map( ( n ) =>
						action.ids === null || action.ids.includes( n.id )
							? { ...n, read: action.read }
							: n
					)
				),
			};
		case 'SET_REVIEW':
			return { ...state, review: { ...state.review, ...action.patch } };
		case 'DETAIL_PATCH':
		case 'DETAIL_KEEP':
			return { ...state, detail: detailReducer( state.detail, action ) };
		case 'SET_APP':
			return { ...state, app: { ...state.app, ...action.app } };
		case 'OVERLAY': {
			const overlays = Math.max(
				0,
				( state.app.overlays || 0 ) + action.delta
			);
			return {
				...state,
				app: { ...state.app, overlays, overlayOpen: overlays > 0 },
			};
		}
	}
	return state;
}

/**
 * Runs a remote call for a slice and records session/module states from its error.
 *
 * @param {string}   slice Slice name.
 * @param {Function} call  Returns a promise.
 */
const load =
	( slice, call ) =>
	async ( { dispatch } ) => {
		dispatch( { type: 'SLICE_START', slice } );
		try {
			const data = await call();
			dispatch( { type: 'SLICE_DONE', slice, data } );
			return data;
		} catch ( error ) {
			dispatch( { type: 'SLICE_FAIL', slice, error } );
			dispatch.noteError( error );
			return null;
		}
	};

/**
 * GET a paged list: { items, total }.
 *
 * @param {string} route Route.
 * @param {Object} query Query.
 * @return {Promise<{items:Array,total:number}>} Page.
 */
async function pagedGet( route, query ) {
	const { body, header } = await getWithHeaders( route, query );
	const items = Array.isArray( body ) ? body : [];
	const raw = header( 'X-WP-Total' );
	const total =
		raw === null || raw === undefined ? items.length : Number( raw );
	return { items, total: Number.isFinite( total ) ? total : items.length };
}

/**
 * Parses the `X-BBAI-Log-Counts` header (JSON { error, warning, info, debug }) into integers;
 * null when it is missing or not an object (the screen then counts the loaded page).
 *
 * @param {?string} raw Header value.
 * @return {?Object} Counts or null.
 */
export function parseLevelCounts( raw ) {
	if ( ! raw ) {
		return null;
	}
	try {
		const data = JSON.parse( raw );
		if ( ! data || 'object' !== typeof data || Array.isArray( data ) ) {
			return null;
		}
		const out = {};
		[ 'error', 'warning', 'info', 'debug' ].forEach( ( k ) => {
			out[ k ] = Math.max( 0, parseInt( data[ k ], 10 ) || 0 );
		} );
		return out;
	} catch {
		return null;
	}
}

export const actions = {
	setBoot: ( boot ) => ( { type: 'SET_BOOT', boot } ),
	overlay: ( delta ) => ( { type: 'OVERLAY', delta } ),
	noteError:
		( error ) =>
		( { dispatch } ) => {
			if ( error && error.kind === 'expired' ) {
				dispatch( { type: 'SET_APP', app: { sessionExpired: true } } );
			}
			if ( error && error.kind === 'module_off' ) {
				dispatch( { type: 'SET_APP', app: { moduleOff: true } } );
			}
		},
	fetchStatus: () => load( 'status', () => get( '/status' ) ),
	fetchUiState: () => load( 'uiState', () => get( '/ui-state' ) ),
	saveUiState: ( patch ) =>
		load( 'uiState', () => put( '/ui-state', patch ) ),
	// Setup (WP-18b). Secrets never enter the store: key fields stay in component state.
	fetchOnboarding: () => load( 'onboarding', () => get( '/onboarding' ) ),
	setOnboarding: ( data ) => ( {
		type: 'SLICE_DONE',
		slice: 'onboarding',
		data,
	} ),
	fetchConnections: () => load( 'connections', () => get( '/connections' ) ),
	fetchEstimate: () => load( 'estimate', () => post( '/estimate', {} ) ),
	fetchVoice: () => load( 'voice', () => get( '/voice' ) ),
	fetchHealth: () => load( 'health', () => get( '/diagnostics/health' ) ),
	// Overview (WP-18c).
	fetchInsights: () => load( 'insights', () => get( '/insights' ) ),
	fetchDashboard: () => load( 'dashboard', () => get( '/dashboard' ) ),
	fetchEntitlements: () =>
		load( 'entitlements', () => get( '/entitlements' ) ),
	// Settings (WP-18d). Secrets never enter the store; no setting is a secret (Settings_Schema).
	fetchSettings: () => load( 'settings', () => get( '/settings' ) ),
	setSlice: ( slice, data ) => ( { type: 'SLICE_DONE', slice, data } ),
	fetchPrefs: () => load( 'prefs', () => get( '/notifications/prefs' ) ),
	fetchBudget: () => load( 'budget', () => get( '/budget' ) ),
	fetchDiscards: () =>
		load( 'discards', () => get( '/discards', { per_page: 50 } ) ),
	// Logs and health (WP-18e). Paged lists keep { items, total } from X-WP-Total.
	fetchLogs: ( query = {} ) =>
		load( 'logs', async () => {
			const { body, header } = await getWithHeaders( '/logs', query );
			const items = Array.isArray( body ) ? body : [];
			const raw = header( 'X-WP-Total' );
			const total =
				raw === null || raw === undefined
					? items.length
					: Number( raw );
			return {
				items,
				total: Number.isFinite( total ) ? total : items.length,
				counts: parseLevelCounts( header( 'X-BBAI-Log-Counts' ) ),
			};
		} ),
	fetchRunList: ( query = {} ) =>
		load( 'runList', () => pagedGet( '/runs', query ) ),
	fetchLedger: ( groupBy = 'day' ) =>
		load( 'ledger', () => get( '/ledger', { group_by: groupBy } ) ),
	fetchHealthForced: () =>
		load( 'health', () => get( '/diagnostics/health', { force: 1 } ) ),
	// Review (WP-19a).
	fetchSuggestions: ( query = {} ) =>
		load( 'suggestions', async () => ( {
			...( await pagedGet( '/suggestions', query ) ),
			query,
		} ) ),
	setReview: ( patch ) => ( { type: 'SET_REVIEW', patch } ),
	// Results and history (WP-19d).
	fetchOutcomes: ( query = {} ) =>
		load( 'outcomes', async () => {
			const { body, header } = await getWithHeaders( '/outcomes', query );
			const items = body && Array.isArray( body.rows ) ? body.rows : [];
			const total = Number( header( 'X-WP-Total' ) );
			return {
				items,
				summary:
					body && Array.isArray( body.summary ) ? body.summary : [],
				total: Number.isFinite( total ) ? total : items.length,
				query,
			};
		} ),
	fetchHistory: ( query = {} ) =>
		load( 'history', async () => ( {
			...( await pagedGet( '/history', query ) ),
			query,
		} ) ),
	...detailActions,
	runControl:
		( id, op, data = {} ) =>
		async ( { dispatch } ) => {
			try {
				const out = await post(
					`/runs/${ Number( id ) }/${ op }`,
					data
				);
				dispatch.fetchStatus();
				dispatch.fetchDashboard();
				return { ok: true, data: out };
			} catch ( error ) {
				dispatch.noteError( error );
				return { ok: false, error };
			}
		},
	// Notifications (WP-18c). Every count change goes through SET_UNREAD.
	setUnread: ( count ) => ( { type: 'SET_UNREAD', count } ),
	fetchUnreadCount:
		() =>
		async ( { dispatch } ) => {
			try {
				const out = await get( '/notices/unread-count' );
				dispatch.setUnread( out && out.count );
			} catch ( error ) {
				dispatch.noteError( error );
			}
		},
	fetchNotices:
		( list, query = {}, append = false ) =>
		async ( { dispatch, select } ) => {
			dispatch( { type: 'NOTICES_START', list, append } );
			const q = { ...query };
			if ( append ) {
				q.before = select.getNotices( list ).cursor;
			}
			try {
				const { body, header } = await getWithHeaders( '/notices', q );
				const unread = header( 'X-BBAI-Unread' );
				if ( unread !== null && unread !== undefined ) {
					dispatch.setUnread( unread );
				}
				dispatch( {
					type: 'NOTICES_DONE',
					list,
					append,
					items: Array.isArray( body ) ? body : [],
					cursor: Number( header( 'X-BBAI-Next-Cursor' ) ) || 0,
				} );
			} catch ( error ) {
				dispatch( { type: 'NOTICES_FAIL', list, error } );
				dispatch.noteError( error );
			}
		},
	/**
	 * read | unread | complete | dismiss on one notice; keeps every list and the count in step.
	 *
	 * @param {number} id Notice id.
	 * @param {string} op Operation.
	 */
	noticeOp:
		( id, op ) =>
		async ( { dispatch, select } ) => {
			const before = select.findNotice( id );
			try {
				if ( op === 'dismiss' ) {
					await del( `/notices/${ Number( id ) }` );
					dispatch( { type: 'NOTICE_REMOVE', id } );
					if ( before && ! before.read ) {
						dispatch.setUnread( select.getUnread() - 1 );
					}
					return { ok: true };
				}
				const notice = await post(
					`/notices/${ Number( id ) }/${ op }`,
					{}
				);
				if ( notice && notice.id ) {
					dispatch( { type: 'NOTICE_UPDATE', notice } );
					if ( before && before.read !== notice.read ) {
						dispatch.setUnread(
							select.getUnread() + ( notice.read ? -1 : 1 )
						);
					}
				}
				if ( ! before ) {
					dispatch.fetchUnreadCount();
				}
				return { ok: true, notice };
			} catch ( error ) {
				dispatch.noteError( error );
				return { ok: false, error };
			}
		},
	markAllRead:
		() =>
		async ( { dispatch, select } ) => {
			const ids = select.getUnreadLoadedIds();
			try {
				await post( '/notices/read-all', {} );
				dispatch( { type: 'NOTICES_SET_READ', ids: null, read: true } );
				dispatch.setUnread( 0 );
				return { ok: true, ids };
			} catch ( error ) {
				dispatch.noteError( error );
				return { ok: false, error, ids: [] };
			}
		},
	undoMarkAllRead:
		( ids ) =>
		async ( { dispatch } ) => {
			await Promise.all(
				ids.map( ( id ) =>
					post( `/notices/${ Number( id ) }/unread`, {} ).catch(
						() => null
					)
				)
			);
			dispatch( { type: 'NOTICES_SET_READ', ids, read: false } );
			dispatch.fetchUnreadCount();
		},
	logClientError:
		( message, screen ) =>
		async ( { dispatch } ) => {
			try {
				await post( '/logs/client', {
					message: String( message || 'error' ).slice( 0, 300 ),
					screen: String( screen || 'unknown' ).slice( 0, 40 ),
				} );
			} catch ( error ) {
				dispatch.noteError( error );
			}
		},
};

export const selectors = {
	getBoot: ( state ) => state.boot,
	getStatus: ( state ) => state.status,
	getUiState: ( state ) => state.uiState,
	getApp: ( state ) => state.app,
	getOnboarding: ( state ) => state.onboarding,
	getConnections: ( state ) => state.connections,
	getEstimate: ( state ) => state.estimate,
	getVoice: ( state ) => state.voice,
	getHealth: ( state ) => state.health,
	getInsights: ( state ) => state.insights,
	getDashboard: ( state ) => state.dashboard,
	getEntitlements: ( state ) => state.entitlements,
	getSettings: ( state ) => state.settings,
	getPrefs: ( state ) => state.prefs,
	getBudget: ( state ) => state.budget,
	getDiscards: ( state ) => state.discards,
	getLogs: ( state ) => state.logs,
	getRunList: ( state ) => state.runList,
	getLedger: ( state ) => state.ledger,
	getSuggestions: ( state ) => state.suggestions,
	getReview: ( state ) => state.review,
	getOutcomes: ( state ) => state.outcomes,
	getHistory: ( state ) => state.history,
	...detailSelectors,
	getUnread: ( state ) => ( state.unread === null ? 0 : state.unread ),
	hasUnread: ( state ) => state.unread !== null,
	getNotices: ( state, list ) => state.notices[ list ] || LIST,
	findNotice: ( state, id ) => {
		for ( const k of NOTICE_LISTS ) {
			const hit = state.notices[ k ].items.find( ( n ) => n.id === id );
			if ( hit ) {
				return hit;
			}
		}
		return null;
	},
	getUnreadLoadedIds: ( state ) => {
		const ids = new Set();
		NOTICE_LISTS.forEach( ( k ) =>
			state.notices[ k ].items.forEach( ( n ) => {
				if ( ! n.read ) {
					ids.add( n.id );
				}
			} )
		);
		return [ ...ids ];
	},
	// D-126: `/status` sends an id-0 placeholder when no run exists; it is not active.
	isRunActive: ( state ) =>
		runIsActive( state.status.data && state.status.data.active_run ),
};

export const store = createReduxStore( STORE_NAME, {
	reducer,
	actions,
	selectors,
} );

let registered = false;

/**
 * Registers the store once.
 *
 * @return {Object} Store descriptor.
 */
export function registerStore() {
	if ( ! registered ) {
		register( store );
		registered = true;
	}
	return store;
}
