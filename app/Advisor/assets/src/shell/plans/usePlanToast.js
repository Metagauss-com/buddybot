/**
 * Plan-change toast (LIC-070; WP-20c). GET /entitlements carries `plan_toast` once per user after the
 * plan changed ("Plan updated to %s"); this shows it as one success snackbar on the page load. No polling.
 */
import { useEffect, useRef } from '@wordpress/element';
import { useToast } from '../Toasts';

/**
 * @param {Object|null} entitlements GET /entitlements data (or null before it arrives).
 */
export default function usePlanToast( entitlements ) {
	const toast = useToast();
	const shown = useRef( false );
	const message =
		entitlements && entitlements.plan_toast
			? String( entitlements.plan_toast.message || '' )
			: '';
	useEffect( () => {
		if ( ! message || shown.current ) {
			return;
		}
		shown.current = true;
		toast( message, { status: 'success' } );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ message ] );
}
