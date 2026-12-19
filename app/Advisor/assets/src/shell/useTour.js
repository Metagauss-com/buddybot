/**
 * Tour state (WP-19e, UIX-100, UIX-027). Status per user from /ui-state `tours`
 * (null = will show, done, hidden). Auto-start: data loaded (`ready`), status null, no
 * overlay open, width >= 600px, at least one target present, one tour per page load. A
 * `tour=<id>` URL arg starts that tour once regardless of status, then is removed. No
 * browser storage. Replay-only tours (`auto: false`) show beacons only once started.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { removeQueryArgs } from '@wordpress/url';
import { STORE_NAME } from '../store';

let started = false;
const NONE = [];

function keep( list ) {
	return ( prev ) =>
		prev.length === list.length &&
		prev.every( ( s, i ) => s.target === list[ i ].target )
			? prev
			: list;
}

/** Test seam: allow another tour start in the same page load. */
export function resetTourLoad() {
	started = false;
}

/**
 * Opens an admin URL (Settings > Tours Replay).
 *
 * @param {string} url URL.
 */
export function navigate( url ) {
	window.location.assign( url );
}

/**
 * @param {string} target Target id.
 * @return {Element|null} Element with data-bbai-tour.
 */
export function findTarget( target ) {
	return document.querySelector( `[data-bbai-tour="${ target }"]` );
}

function urlTour() {
	return new URLSearchParams( window.location.search ).get( 'tour' );
}

function overlayInDom() {
	return !! document.querySelector(
		'.components-modal__screen-overlay, .bbai-drawer'
	);
}

/**
 * @param {Object}  def   { id, steps: [ { target, title, text } ], auto }.
 * @param {boolean} ready Page data loaded without error.
 * @return {Object} Tour API.
 */
export default function useTour( def, ready ) {
	const { ui, overlayOpen } = useSelect(
		( select ) => ( {
			ui: select( STORE_NAME ).getUiState(),
			overlayOpen: !! select( STORE_NAME ).getApp().overlayOpen,
		} ),
		[]
	);
	const { fetchUiState, saveUiState } = useDispatch( STORE_NAME );
	const forced = useRef( urlTour() );
	const [ steps, setSteps ] = useState( NONE );
	const [ index, setIndex ] = useState( -1 );
	const [ shown, setShown ] = useState( false );
	const [ scan, setScan ] = useState( 0 );

	useEffect( () => {
		if ( ! ui.data && ! ui.isLoading && ! ui.error ) {
			fetchUiState();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once.
	}, [] );

	const loaded = !! ui.data && ready;
	// Status at page load: a change during the visit (Turn back on, Reset all) applies on the
	// next visit, so Reset on the Settings page does not start the Settings tour at once.
	const first = useRef( undefined );
	if ( ui.data && first.current === undefined ) {
		first.current = ( ui.data.tours || {} )[ def.id ] || null;
	}
	const status = first.current;
	const isForced = forced.current === def.id;
	const active =
		loaded &&
		( shown ||
			isForced ||
			( def.auto !== false &&
				status !== 'done' &&
				status !== 'hidden' ) );

	const present = useCallback(
		() => def.steps.filter( ( s ) => findTarget( s.target ) ),
		[ def ]
	);

	// Rescan targets after every render that changes readiness.
	useEffect( () => {
		if ( active ) {
			setSteps( keep( present() ) );
		}
	}, [ active, present, scan ] );

	const start = useCallback(
		( at = 0 ) => {
			const list = present();
			if ( ! list.length ) {
				return;
			}
			started = true;
			setSteps( keep( list ) );
			setShown( true );
			setIndex( Math.min( at, list.length - 1 ) );
		},
		[ present ]
	);

	useEffect( () => {
		if ( ! loaded || started || index >= 0 ) {
			return;
		}
		if ( overlayOpen || overlayInDom() ) {
			return;
		}
		if ( forced.current && ! isForced ) {
			return;
		}
		if ( ! present().length ) {
			return;
		}
		if ( isForced ) {
			forced.current = null;
			window.history.replaceState(
				window.history.state,
				'',
				removeQueryArgs( window.location.href, 'tour' )
			);
			start( 0 );
			return;
		}
		if (
			def.auto === false ||
			status === 'done' ||
			status === 'hidden' ||
			window.innerWidth < 600
		) {
			return;
		}
		start( 0 );
	}, [ loaded, overlayOpen, status, isForced, index, def, present, start ] );

	/**
	 * @param {string}  how      x | skip | done.
	 * @param {boolean} dontShow "Don't show again" ticked.
	 */
	const close = ( how, dontShow ) => {
		setIndex( -1 );
		setScan( ( n ) => n + 1 );
		let value = null;
		if ( dontShow ) {
			value = 'hidden';
		} else if ( how === 'done' ) {
			value = 'done';
		}
		if ( value ) {
			saveUiState( { tours: { [ def.id ]: value } } );
		}
	};

	return {
		active,
		steps: active ? steps : NONE,
		index,
		start,
		close,
		setIndex,
	};
}
