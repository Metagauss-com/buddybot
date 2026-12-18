/**
 * Review keyboard model (WP-19a, UIX-058): a small registry later parts extend.
 *
 * - `useShortcut( key, label, run, active )` registers one single-key shortcut while mounted
 *   and active; the `?` dialog lists exactly what is registered (only keys that work now).
 * - `useShortcuts( enabled )` attaches the one document listener (off when
 *   `/ui-state review.shortcuts === false`).
 * Single keys are ignored in inputs, textareas, selects, contenteditable, dialogs and with
 * Ctrl/Meta/Alt.
 */
import { useEffect, useRef } from '@wordpress/element';

const registry = new Map();

/**
 * Registers a shortcut; returns the unregister function.
 *
 * @param {{key:string,label:string,run:Function}} def Shortcut.
 * @return {Function} Unregister.
 */
export function registerShortcut( def ) {
	registry.set( def.key, def );
	return () => {
		if ( registry.get( def.key ) === def ) {
			registry.delete( def.key );
		}
	};
}

/**
 * Registered shortcuts in registration order.
 *
 * @return {Array<{key:string,label:string}>} Shortcuts.
 */
export function listShortcuts() {
	return [ ...registry.values() ].map( ( { key, label } ) => ( {
		key,
		label,
	} ) );
}

/**
 * True when a single-key shortcut must not fire for this event.
 *
 * @param {KeyboardEvent} event Event.
 * @return {boolean} Ignore.
 */
export function ignoreEvent( event ) {
	if ( event.ctrlKey || event.metaKey || event.altKey ) {
		return true;
	}
	const t = event.target;
	if ( ! t || typeof t.closest !== 'function' ) {
		return false;
	}
	if ( t.isContentEditable || t.getAttribute( 'contenteditable' ) ) {
		return true;
	}
	return !! t.closest(
		'input, textarea, select, [contenteditable], [role="dialog"], .components-modal__frame'
	);
}

/**
 * Document key handler.
 *
 * @param {KeyboardEvent} event Event.
 */
export function handleKey( event ) {
	if ( event.defaultPrevented || ignoreEvent( event ) ) {
		return;
	}
	const def = registry.get( event.key );
	if ( def ) {
		event.preventDefault();
		def.run( event );
	}
}

export function useShortcut( key, label, run, active = true ) {
	const ref = useRef( run );
	ref.current = run;
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		return registerShortcut( {
			key,
			label,
			run: ( e ) => ref.current( e ),
		} );
	}, [ key, label, active ] );
}

export default function useShortcuts( enabled ) {
	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		document.addEventListener( 'keydown', handleKey );
		return () => document.removeEventListener( 'keydown', handleKey );
	}, [ enabled ] );
}
