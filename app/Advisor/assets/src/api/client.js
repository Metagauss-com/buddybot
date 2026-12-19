/**
 * REST client for bbai/v1. Every request goes through apiFetch (core nonce middleware).
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { __ } from '@wordpress/i18n';

export const NAMESPACE = '/bbai/v1';

/**
 * Builds a bbai/v1 path with optional query args.
 *
 * @param {string} route Route such as '/status'.
 * @param {Object} query Query args.
 * @return {string} Path for apiFetch.
 */
export function path( route, query = {} ) {
	const clean = '/' + String( route ).replace( /^\/+/, '' );
	return addQueryArgs( NAMESPACE + clean, query );
}

/**
 * Normalises any thrown value to { code, message, data, kind }.
 * kind: 'expired' (bad nonce), 'module_off' (503 kill switch), 'network', 'error'.
 *
 * @param {*} error Thrown value.
 * @return {{code:string,message:string,data:Object,kind:string}} Error.
 */
export function normaliseError( error ) {
	const raw = error && typeof error === 'object' ? error : {};
	const code = typeof raw.code === 'string' ? raw.code : 'unknown_error';
	const data = raw.data && typeof raw.data === 'object' ? raw.data : {};
	let kind = 'error';
	let message = typeof raw.message === 'string' ? raw.message : '';

	if ( code === 'rest_cookie_invalid_nonce' ) {
		kind = 'expired';
		message = __(
			'Your session expired. Reload the page and sign in again.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	} else if ( code === 'bbai_module_disabled' ) {
		kind = 'module_off';
		message = __(
			'BuddyBot is switched off on this site.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	} else if ( code === 'fetch_error' || code === 'offline_error' ) {
		kind = 'network';
		message = __(
			"BuddyBot couldn't reach your site's server. Check your connection and try again.",
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	} else if ( ! message ) {
		message = __(
			"Something went wrong, so BuddyBot couldn't finish. Nothing on your site changed.",
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return { code, message, data, kind };
}

/**
 * Sends a request; rejects with a normalised error.
 *
 * @param {string} route   Route.
 * @param {Object} options apiFetch options (method, data, query).
 * @return {Promise<*>} Response body.
 */
export async function request( route, options = {} ) {
	const { query, ...rest } = options;
	try {
		return await apiFetch( { path: path( route, query ), ...rest } );
	} catch ( error ) {
		throw normaliseError( error );
	}
}

export const get = ( route, query ) => request( route, { query } );
export const post = ( route, data ) =>
	request( route, { method: 'POST', data } );
export const put = ( route, data ) => request( route, { method: 'PUT', data } );
export const del = ( route, data ) =>
	request( route, data ? { method: 'DELETE', data } : { method: 'DELETE' } );

/**
 * GET that also returns response headers (for X-BBAI-Unread / X-BBAI-Next-Cursor).
 *
 * @param {string} route Route.
 * @param {Object} query Query args.
 * @return {Promise<{body:*,headers:Object}>} Body and a header getter.
 */
export async function getWithHeaders( route, query ) {
	let response;
	try {
		response = await apiFetch( {
			path: path( route, query ),
			parse: false,
		} );
	} catch ( error ) {
		if ( error && typeof error.json === 'function' ) {
			let body = {};
			try {
				body = await error.json();
			} catch {
				body = {};
			}
			throw normaliseError( body );
		}
		throw normaliseError( error );
	}
	const body = await response.json();
	const header = ( name ) =>
		response.headers && typeof response.headers.get === 'function'
			? response.headers.get( name )
			: null;
	return { body, header };
}

/**
 * Filename from a Content-Disposition header (plain or RFC 5987), reduced to safe characters.
 *
 * @param {string|null} header   Header value.
 * @param {string}      fallback Default name.
 * @return {string} File name.
 */
export function attachmentName( header, fallback ) {
	const text = String( header || '' );
	let name = '';
	const star = /filename\*=(?:UTF-8'')?([^;]+)/i.exec( text );
	const plain = /filename="?([^";]+)"?/i.exec( text );
	if ( star ) {
		try {
			name = decodeURIComponent( star[ 1 ].trim() );
		} catch {
			name = '';
		}
	}
	if ( ! name && plain ) {
		name = plain[ 1 ].trim();
	}
	name = name.replace( /[^A-Za-z0-9._-]/g, '' ).replace( /^\.+/, '' );
	return name || fallback;
}

/**
 * GET a file (diagnostic bundle, CSV export) with parse:false. The body goes straight to a
 * Blob and is never kept in the store (WP-18e).
 *
 * @param {string} route    Route.
 * @param {Object} query    Query args.
 * @param {string} fallback Default file name.
 * @return {Promise<{blob:Blob,filename:string}>} File.
 */
export async function download( route, query, fallback ) {
	let response;
	try {
		response = await apiFetch( {
			path: path( route, query ),
			parse: false,
		} );
	} catch ( error ) {
		if ( error && typeof error.json === 'function' ) {
			let body = {};
			try {
				body = await error.json();
			} catch {
				body = {};
			}
			throw normaliseError( body );
		}
		throw normaliseError( error );
	}
	const blob = await response.blob();
	const header =
		response.headers && typeof response.headers.get === 'function'
			? response.headers.get( 'Content-Disposition' )
			: null;
	return { blob, filename: attachmentName( header, fallback ) };
}

/**
 * Hands a Blob to the browser as a download (object URL, revoked at once).
 *
 * @param {Blob}   blob     File body.
 * @param {string} filename Name.
 */
export function saveBlob( blob, filename ) {
	const url = window.URL.createObjectURL( blob );
	const a = document.createElement( 'a' );
	a.href = url;
	a.download = filename;
	a.rel = 'noopener';
	document.body.appendChild( a );
	a.click();
	a.remove();
	window.setTimeout( () => window.URL.revokeObjectURL( url ), 0 );
}
