/**
 * Overlay flag (WP-19e): Drawer and ConfirmDialog count themselves in the store
 * (`app.overlayOpen`) while open, so a tour never auto-starts over them.
 */
import { useEffect } from '@wordpress/element';
import { useRegistry } from '@wordpress/data';
import { STORE_NAME } from '../store';

/**
 * @param {boolean} isOpen Overlay open.
 */
export default function useOverlayFlag( isOpen ) {
	const registry = useRegistry();
	useEffect( () => {
		let d = null;
		try {
			d = registry.dispatch( STORE_NAME );
		} catch {
			d = null;
		}
		if ( ! isOpen || ! d || ! d.overlay ) {
			return undefined;
		}
		d.overlay( 1 );
		return () => d.overlay( -1 );
	}, [ isOpen, registry ] );
}
