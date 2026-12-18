/**
 * Data store `bbai`. Each remote slice is { data, isLoading, error }.
 */
import { createReduxStore, register } from '@wordpress/data';
import { get, put, post } from '../api/client';

export const STORE_NAME = 'bbai';

const EMPTY = { data: null, isLoading: false, error: null };

const DEFAULT_STATE = {
	boot: {},
	status: EMPTY,
	uiState: EMPTY,
	onboarding: EMPTY,
	connections: EMPTY,
	estimate: EMPTY,
	voice: EMPTY,
	health: EMPTY,
	app: { sessionExpired: false, moduleOff: false },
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
		case 'SET_APP':
			return { ...state, app: { ...state.app, ...action.app } };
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

export const actions = {
	setBoot: ( boot ) => ( { type: 'SET_BOOT', boot } ),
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
	isRunActive: ( state ) => {
		const run = state.status.data && state.status.data.active_run;
		return !! run;
	},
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
