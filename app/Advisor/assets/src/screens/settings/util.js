/**
 * Settings helpers (WP-18d): draft values, changed keys, save routing per store, token parsing.
 *
 * Draft keys: plain keys are `Settings_Schema` keys (POST /settings); `prefs.*` go to PUT
 * /notifications/prefs; `voice.*` to PUT /voice; `ui.quality` to PUT /ui-state.
 */
import { __ } from '@wordpress/i18n';
import { post, put } from '../../api/client';

export const QUALITY_STEPS = [ 'economy', 'balanced', 'premium' ];

/**
 * `ui.*` draft keys -> /ui-state group, key and default. Quality has no server setting
 * (A-18b-4); single-key shortcuts are read by the Review screen (WP-19).
 */
export const UI_KEYS = {
	quality: [ 'settings', 'setup_quality', 'balanced' ],
	shortcuts: [ 'review', 'shortcuts', true ],
};

/**
 * Deep equality for JSON-like values.
 *
 * @param {*} a Value.
 * @param {*} b Value.
 * @return {boolean} Equal.
 */
export function same( a, b ) {
	return JSON.stringify( a ) === JSON.stringify( b );
}

/**
 * Saved value of a draft key.
 *
 * @param {Object} ctx Data context.
 * @param {string} key Draft key.
 * @return {*} Value.
 */
export function baseValue( ctx, key ) {
	if ( key.startsWith( 'prefs.' ) ) {
		return ( ctx.prefs || {} )[ key.slice( 6 ) ];
	}
	if ( key.startsWith( 'voice.' ) ) {
		const model = ( ctx.voice && ctx.voice.model ) || {};
		const k = key.slice( 6 );
		if ( k === 'you' ) {
			return model.person === 'second';
		}
		return model[ k ] === undefined ? '' : model[ k ];
	}
	if ( key.startsWith( 'ui.' ) && UI_KEYS[ key.slice( 3 ) ] ) {
		const [ group, k, fallback ] = UI_KEYS[ key.slice( 3 ) ];
		const v = ( ( ctx.uiState && ctx.uiState[ group ] ) || {} )[ k ];
		if ( key === 'ui.quality' ) {
			return QUALITY_STEPS.includes( v ) ? v : fallback;
		}
		return v === undefined || v === null ? fallback : v;
	}
	return ( ctx.settings || {} )[ key ];
}

/**
 * Keys whose draft differs from the saved value.
 *
 * @param {Object} ctx   Data context.
 * @param {Object} draft Draft map.
 * @return {string[]} Keys.
 */
export function changedKeys( ctx, draft ) {
	return Object.keys( draft ).filter(
		( k ) => ! same( draft[ k ], baseValue( ctx, k ) )
	);
}

/**
 * Splits changed keys into one request body per store.
 *
 * @param {Object}   draft Draft.
 * @param {string[]} keys  Changed keys.
 * @return {{settings:Object,prefs:Object,voice:Object,ui:Object}} Bodies.
 */
export function splitChanges( draft, keys ) {
	const out = { settings: {}, prefs: {}, voice: {}, ui: {} };
	keys.forEach( ( k ) => {
		if ( k.startsWith( 'prefs.' ) ) {
			out.prefs[ k.slice( 6 ) ] = draft[ k ];
		} else if ( k.startsWith( 'voice.' ) ) {
			out.voice[ k.slice( 6 ) ] = draft[ k ];
		} else if ( k.startsWith( 'ui.' ) ) {
			out.ui[ k.slice( 3 ) ] = draft[ k ];
		} else {
			out.settings[ k ] = draft[ k ];
		}
	} );
	return out;
}

/**
 * Error with the draft key it belongs to.
 *
 * @param {Object} error  Normalised error.
 * @param {string} prefix Draft key prefix of the store.
 * @return {Object} Error with `key`.
 */
function keyed( error, prefix ) {
	const field = error && error.data && error.data.field;
	return { ...error, key: field ? prefix + String( field ) : '' };
}

/**
 * Sends the changed keys: one request per store, only the changed keys (UIX-061).
 *
 * @param {Object}   ctx   Data context (voice model for locked fields).
 * @param {Object}   draft Draft.
 * @param {string[]} keys  Changed keys.
 * @return {Promise<Object>} Responses per store.
 */
export async function saveChanges( ctx, draft, keys ) {
	const body = splitChanges( draft, keys );
	const out = {};
	if ( Object.keys( body.settings ).length ) {
		try {
			out.settings = await post( '/settings', body.settings );
		} catch ( e ) {
			throw keyed( e, '' );
		}
	}
	if ( Object.keys( body.prefs ).length ) {
		try {
			out.prefs = await put( '/notifications/prefs', body.prefs );
		} catch ( e ) {
			throw keyed( e, 'prefs.' );
		}
	}
	if ( Object.keys( body.voice ).length ) {
		const fields = {};
		Object.keys( body.voice ).forEach( ( k ) => {
			if ( k === 'you' ) {
				fields.person = body.voice.you ? 'second' : 'third';
			} else {
				fields[ k ] = body.voice[ k ];
			}
		} );
		try {
			out.voice = await put( '/voice', {
				fields,
				locked_fields: Object.keys( fields ),
			} );
		} catch ( e ) {
			throw keyed( e, 'voice.' );
		}
	}
	if ( Object.keys( body.ui ).length ) {
		const patch = {};
		Object.keys( body.ui ).forEach( ( k ) => {
			if ( UI_KEYS[ k ] ) {
				const [ group, key ] = UI_KEYS[ k ];
				patch[ group ] = { ...patch[ group ], [ key ]: body.ui[ k ] };
			}
		} );
		out.ui = await put( '/ui-state', patch );
	}
	return out;
}

/**
 * Parses a token count: plain integers, thousands separators, k / M suffixes (UIX-063).
 *
 * @param {string} text Input.
 * @return {number|null} Integer or null when invalid.
 */
export function parseTokens( text ) {
	const raw = String( text || '' )
		.trim()
		.replace( /[,\s_]/g, '' );
	const m = raw.match( /^(\d+(?:\.\d+)?)([kKmM]?)$/ );
	if ( ! m ) {
		return null;
	}
	let n = parseFloat( m[ 1 ] );
	if ( m[ 2 ] === 'k' || m[ 2 ] === 'K' ) {
		n *= 1000;
	} else if ( m[ 2 ] === 'm' || m[ 2 ] === 'M' ) {
		n *= 1000000;
	}
	return Number.isFinite( n ) ? Math.round( n ) : null;
}

/**
 * Short token text: 1.5M, 412k, 900.
 *
 * @param {number} n Tokens.
 * @return {string} Text.
 */
export function formatTokens( n ) {
	const v = Number( n ) || 0;
	if ( v >= 1000000 ) {
		return `${ Math.round( v / 100000 ) / 10 }M`;
	}
	if ( v >= 1000 ) {
		return `${ Math.round( v / 100 ) / 10 }k`;
	}
	return String( v );
}

/**
 * Dollars text to micros ("12.50" -> 12500000); null when invalid.
 *
 * @param {string} text Input.
 * @return {number|null} Micros.
 */
export function parseMoney( text ) {
	const raw = String( text || '' )
		.trim()
		.replace( /^\$/, '' )
		.replace( /,/g, '' );
	if ( ! /^\d+(\.\d{1,2})?$/.test( raw ) ) {
		return null;
	}
	return Math.round( parseFloat( raw ) * 1000000 );
}

/**
 * Micros to a plain dollars field value.
 *
 * @param {number} micros Micros.
 * @return {string} Text.
 */
export function moneyField( micros ) {
	const v = ( Number( micros ) || 0 ) / 1000000;
	return Number.isInteger( v ) ? String( v ) : v.toFixed( 2 );
}

/**
 * Field id for a draft key (dots are not valid in selectors without escaping).
 *
 * @param {string} key Draft key.
 * @return {string} Id.
 */
export function fieldId( key ) {
	return 'bbai-f-' + String( key ).replace( /[^a-z0-9_-]/gi, '-' );
}

export function fieldErrorText( error ) {
	return (
		( error && error.message ) ||
		__(
			'Check this value.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		)
	);
}
