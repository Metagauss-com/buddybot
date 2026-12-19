/**
 * Test helpers for the setup checklist: route-based apiFetch mock and a render wrapper.
 */
import apiFetch from '@wordpress/api-fetch';
import { render } from '@testing-library/react';
import { RegistryProvider, createRegistry } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { store } from '../../../store';
import Shell from '../../../shell/Shell';

export const TASKS = [
	'consent',
	'google',
	'ai',
	'voice',
	'budget',
	'estimate',
	'finish',
];

/**
 * Builds a GET /onboarding payload.
 *
 * @param {Object} done Map id => bool.
 * @return {Object} Payload.
 */
export function onboarding( done = {} ) {
	const consent = !! done.consent;
	const connected = !! done.google && !! done.ai;
	const tasks = TASKS.map( ( id ) => {
		let reason = '';
		if ( id !== 'consent' && ! consent ) {
			reason = 'locked_consent';
		} else if ( ( id === 'estimate' || id === 'finish' ) && ! connected ) {
			reason = 'locked_connect';
		}
		return {
			id,
			done: !! done[ id ],
			locked: reason !== '',
			reason,
			stored: [ 'voice', 'budget', 'finish' ].includes( id ),
		};
	} );
	return {
		tasks,
		done: tasks.filter( ( t ) => t.done ).length,
		total: 7,
		setup_complete: !! done.finish,
		run_first: false,
		by_id: done,
	};
}

const ALL_DONE = Object.fromEntries(
	[
		'overview',
		'review',
		'settings',
		'logs',
		'setup',
		'connect',
		'budget',
	].map( ( id ) => [ id, 'done' ] )
);

/**
 * WP-19e: a /ui-state answer without a `tours` map stands for a user who has seen every
 * tour, so screen tests written before the tours never get an auto-started tour.
 *
 * @param {string} route Route.
 * @param {*}      v     Answer.
 * @return {*} Answer.
 */
function seenTours( route, v ) {
	if (
		route === '/ui-state' &&
		v &&
		typeof v === 'object' &&
		! v.reject &&
		! ( 'tours' in v )
	) {
		return { ...v, tours: ALL_DONE };
	}
	return v;
}

/**
 * Routes apiFetch calls: handlers keyed by "METHOD /route" (route without /bbai/v1).
 * Records every call in `calls`.
 *
 * @param {Object} handlers Map key => value or function( options ).
 * @return {Array} Calls.
 */
export function mockRoutes( handlers ) {
	const calls = [];
	apiFetch.mockImplementation( ( options ) => {
		const method = ( options.method || 'GET' ).toUpperCase();
		const route = String( options.path || '' )
			.replace( /^\/bbai\/v1/, '' )
			.replace( /\?.*$/, '' );
		calls.push( { method, path: options.path, route, data: options.data } );
		const key = `${ method } ${ route }`;
		if ( ! ( key in handlers ) ) {
			return Promise.resolve( seenTours( route, {} ) );
		}
		const h = handlers[ key ];
		try {
			const v = seenTours(
				route,
				typeof h === 'function' ? h( options, calls ) : h
			);
			return v && v.reject
				? Promise.reject( v.reject )
				: Promise.resolve( v );
		} catch ( e ) {
			return Promise.reject( e );
		}
	} );
	return calls;
}

export function renderWith( Component, boot = { caps: { manage: true } } ) {
	const registry = createRegistry();
	registry.register( store );
	registry.register( noticesStore );
	registry.dispatch( store ).setBoot( boot );
	return {
		registry,
		...render(
			<RegistryProvider value={ registry }>
				<Shell screen="setup">
					<Component />
				</Shell>
			</RegistryProvider>
		),
	};
}
