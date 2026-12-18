/**
 * Mounts a screen into #bbai-root once the DOM is ready.
 */
import domReady from '@wordpress/dom-ready';
import { createRoot } from '@wordpress/element';
import { dispatch } from '@wordpress/data';
import { registerStore, STORE_NAME } from '../store';
import Shell from './Shell';
import './shell.scss';

export default function mount( screen, Screen ) {
	domReady( () => {
		const node = document.getElementById( 'bbai-root' );
		if ( ! node ) {
			return;
		}
		registerStore();
		dispatch( STORE_NAME ).setBoot( window.bbaiBoot || {} );
		createRoot( node ).render(
			<Shell screen={ screen }>
				<Screen />
			</Shell>
		);
	} );
}
