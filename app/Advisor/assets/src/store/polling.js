/**
 * Status polling: every 5 s while a run is active and the tab is visible; 15 s after 2 minutes;
 * stops while the tab is hidden and restarts when it is visible again.
 */
export const FAST_MS = 5000;
export const SLOW_MS = 15000;
export const BACKOFF_AFTER_MS = 120000;

/**
 * @param {Object}   options
 * @param {Function} options.poll     Called on every tick.
 * @param {Function} options.isActive Whether a run is active.
 * @param {Document} options.doc      Document (visibility source).
 * @param {Function} options.now      Clock in ms.
 * @return {{start:Function,stop:Function}} Controls.
 */
export function createPoller( {
	poll,
	isActive,
	doc = document,
	now = () => Date.now(),
} ) {
	let timer = null;
	let startedAt = 0;
	let running = false;

	const clear = () => {
		if ( timer ) {
			clearTimeout( timer );
			timer = null;
		}
	};

	const schedule = () => {
		clear();
		if ( ! running || doc.visibilityState === 'hidden' || ! isActive() ) {
			return;
		}
		const delay = now() - startedAt >= BACKOFF_AFTER_MS ? SLOW_MS : FAST_MS;
		timer = setTimeout( async () => {
			timer = null;
			await poll();
			schedule();
		}, delay );
	};

	const onVisibility = () => {
		if ( doc.visibilityState === 'hidden' ) {
			clear();
		} else {
			startedAt = now();
			schedule();
		}
	};

	return {
		start() {
			if ( running ) {
				return;
			}
			running = true;
			startedAt = now();
			doc.addEventListener( 'visibilitychange', onVisibility );
			schedule();
		},
		stop() {
			running = false;
			clear();
			doc.removeEventListener( 'visibilitychange', onVisibility );
		},
		isScheduled: () => timer !== null,
	};
}
