/**
 * Snackbar toasts from core/notices (type snackbar), announced politely.
 */
import { SnackbarList } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';

export default function Toasts() {
	const notices = useSelect(
		( select ) =>
			select( noticesStore )
				.getNotices()
				.filter( ( n ) => n.type === 'snackbar' ),
		[]
	);
	const { removeNotice } = useDispatch( noticesStore );
	return (
		<div className="bbai-toasts" role="status">
			<SnackbarList notices={ notices } onRemove={ removeNotice } />
		</div>
	);
}

/**
 * Hook: returns toast( message, options ) using core/notices snackbars.
 *
 * @return {Function} toast.
 */
export function useToast() {
	const { createNotice } = useDispatch( noticesStore );
	return ( message, options = {} ) =>
		createNotice( options.status || 'info', message, {
			type: 'snackbar',
			isDismissible: true,
			...options,
		} );
}
