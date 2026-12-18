/**
 * URL state for tab/section/view: unknown values fall back to the default; changes use
 * history.replaceState (no reload, no browser storage).
 */
import { useCallback, useEffect, useState } from '@wordpress/element';

/**
 * Reads one allowed value from a query string.
 *
 * @param {string}   search   location.search.
 * @param {string}   key      Arg name.
 * @param {string[]} allowed  Allowed values.
 * @param {string}   fallback Default.
 * @return {string} Value.
 */
export function readArg( search, key, allowed, fallback ) {
	const value = new URLSearchParams( search ).get( key );
	return value !== null && allowed.includes( value ) ? value : fallback;
}

export default function useUrlState( key, allowed, fallback ) {
	const [ value, setValue ] = useState( () =>
		readArg( window.location.search, key, allowed, fallback )
	);

	useEffect( () => {
		const onPop = () =>
			setValue(
				readArg( window.location.search, key, allowed, fallback )
			);
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ key, allowed, fallback ] );

	const update = useCallback(
		( next ) => {
			const safe = allowed.includes( next ) ? next : fallback;
			const url = new URL( window.location.href );
			if ( safe === fallback ) {
				url.searchParams.delete( key );
			} else {
				url.searchParams.set( key, safe );
			}
			window.history.replaceState( null, '', url.toString() );
			setValue( safe );
		},
		[ key, allowed, fallback ]
	);

	return [ value, update ];
}
