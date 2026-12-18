/**
 * Run-progress line (WP-18b; reused by 18c): polls /status with createPoller while the given
 * run is active and prints one plain line. No polling once the run has ended.
 */
import { useEffect, useRef } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../store';
import { createPoller } from '../store/polling';

const ENDED = [ 'completed', 'done', 'failed', 'cancelled', 'canceled' ];

/**
 * Whether a run summary from /status.active_run is still going.
 *
 * @param {Object} run active_run.
 * @return {boolean} Active.
 */
export function runIsActive( run ) {
	return !! run && Number( run.id ) > 0 && ! ENDED.includes( run.status );
}

export default function RunProgress( { runId = 0 } ) {
	const run = useSelect( ( select ) => {
		const s = select( STORE_NAME ).getStatus();
		return s.data ? s.data.active_run : null;
	}, [] );
	const { fetchStatus } = useDispatch( STORE_NAME );
	const latest = useRef( run );
	const seen = useRef( false );
	const waits = useRef( 12 );
	latest.current = run;
	if ( runIsActive( run ) ) {
		seen.current = true;
	}

	useEffect( () => {
		fetchStatus();
		const poller = createPoller( {
			poll: () => fetchStatus(),
			isActive: () =>
				seen.current
					? runIsActive( latest.current )
					: waits.current-- > 0,
		} );
		poller.start();
		return () => poller.stop();
	}, [ fetchStatus ] );

	let text = __(
		'Starting the first analysis…',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
	if ( run && runIsActive( run ) ) {
		text = sprintf(
			/* translators: 1: run number, 2: jobs done, 3: jobs in total. */
			__(
				'Analysis #%1$d is running: %2$d of %3$d jobs done.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			Number( run.id ),
			Number( run.jobs_done ) || 0,
			Number( run.jobs_total ) || 0
		);
	} else if ( seen.current ) {
		text = sprintf(
			/* translators: %d: run number. */
			__(
				'Analysis #%d has finished. Open Review to see the suggestions.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			Number( runId ) || 0
		);
	}
	return (
		<p className="bbai-run-progress" role="status">
			{ text }
		</p>
	);
}
