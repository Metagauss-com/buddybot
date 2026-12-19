/**
 * Side drawer (WP-18c): `role="dialog" aria-modal="true"`, focus trap, Esc closes, focus
 * returns to the element that opened it. 420px wide; full screen at 782px and below (CSS).
 */
import { useEffect, useRef } from '@wordpress/element';
import useOverlayFlag from './overlay';

const FOCUSABLE =
	'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/**
 * @param {Object}      props
 * @param {boolean}     props.isOpen   Open.
 * @param {Function}    props.onClose  Close handler.
 * @param {string}      props.labelId  Id of the heading that names the dialog.
 * @param {HTMLElement} props.returnTo Element that gets focus back.
 * @param {Element}     props.children Content.
 * @return {Element|null} Drawer.
 */
export default function Drawer( {
	isOpen,
	onClose,
	labelId,
	returnTo,
	children,
} ) {
	const ref = useRef( null );
	const closeRef = useRef( onClose );
	useOverlayFlag( isOpen );
	closeRef.current = onClose;

	useEffect( () => {
		if ( ! isOpen ) {
			return undefined;
		}
		const node = ref.current;
		const opener =
			returnTo || ( node && node.ownerDocument.activeElement ) || null;
		const first = node && node.querySelector( FOCUSABLE );
		( first || node ).focus();
		const onKey = ( event ) => {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				closeRef.current();
				return;
			}
			if ( event.key !== 'Tab' || ! node ) {
				return;
			}
			const items = [ ...node.querySelectorAll( FOCUSABLE ) ];
			if ( ! items.length ) {
				event.preventDefault();
				return;
			}
			const doc = node.ownerDocument;
			const head = items[ 0 ];
			const tail = items[ items.length - 1 ];
			if ( event.shiftKey && doc.activeElement === head ) {
				event.preventDefault();
				tail.focus();
			} else if ( ! event.shiftKey && doc.activeElement === tail ) {
				event.preventDefault();
				head.focus();
			} else if ( ! node.contains( doc.activeElement ) ) {
				event.preventDefault();
				head.focus();
			}
		};
		node.ownerDocument.addEventListener( 'keydown', onKey );
		return () => {
			node.ownerDocument.removeEventListener( 'keydown', onKey );
			if ( opener && typeof opener.focus === 'function' ) {
				opener.focus();
			}
		};
	}, [ isOpen, returnTo ] );

	if ( ! isOpen ) {
		return null;
	}
	return (
		<div className="bbai-drawer__backdrop">
			<div
				ref={ ref }
				className="bbai-drawer"
				role="dialog"
				aria-modal="true"
				aria-labelledby={ labelId }
				tabIndex={ -1 }
			>
				{ children }
			</div>
		</div>
	);
}
