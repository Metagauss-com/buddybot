/**
 * "Run BuddyBot now" (UIX-040): a dry-run estimate first (POST /runs mode dry_run, no run row),
 * then the 09b d.run_now confirm, then POST /runs mode analysis with the estimate_id of that dry run
 * (JOB-051: the server refuses a run without a fresh estimate).
 */
import { useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { post } from '../../api/client';
import { STORE_NAME } from '../../store';
import ConfirmDialog from '../../shell/ConfirmDialog';
import { useToast } from '../../shell/Toasts';
import { money } from '../setup/util';

/**
 * Picks the balanced level (or the first one) from an estimate payload.
 *
 * @param {Object} est Estimate payload.
 * @return {Object|null} Level.
 */
export function pickLevel( est ) {
	const levels = est && est.levels ? est.levels : {};
	return levels.balanced || Object.values( levels )[ 0 ] || null;
}

export default function RunNow( { primary = false } ) {
	const [ busy, setBusy ] = useState( false );
	const [ estimate, setEstimate ] = useState( null );
	const { fetchStatus, fetchDashboard, noteError } =
		useDispatch( STORE_NAME );
	const toast = useToast();

	const fail = ( error ) => {
		noteError( error );
		toast( error.message, { status: 'error' } );
	};

	const start = async () => {
		setBusy( true );
		try {
			setEstimate( await post( '/runs', { mode: 'dry_run' } ) );
		} catch ( error ) {
			fail( error );
		}
		setBusy( false );
	};

	const confirm = async () => {
		setBusy( true );
		try {
			await post( '/runs', {
				mode: 'analysis',
				estimate_id: estimate ? estimate.estimate_id : undefined,
			} );
			setEstimate( null );
			toast(
				__(
					'Run started.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				)
			);
			fetchStatus();
			fetchDashboard();
		} catch ( error ) {
			setEstimate( null );
			fail( error );
		}
		setBusy( false );
	};

	const level = pickLevel( estimate );
	return (
		<>
			<Button
				variant={ primary ? 'primary' : 'secondary' }
				isBusy={ busy && ! estimate }
				disabled={ busy }
				onClick={ start }
			>
				{ __(
					'Run BuddyBot now',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			{ estimate && (
				<ConfirmDialog
					title={ __(
						'Run BuddyBot now?',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					confirmLabel={ __(
						'Run now',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					isBusy={ busy }
					onConfirm={ confirm }
					onCancel={ () => setEstimate( null ) }
				>
					<p>
						{ level
							? sprintf(
									/* translators: 1: low estimate, 2: high estimate. */
									__(
										'It uses your AI budget. Estimated AI bill: %1$s to %2$s. Nothing changes on your site until you approve.',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									money( level.low_micros ),
									money( level.max_micros )
								)
							: __(
									'It uses your AI budget. Nothing changes on your site until you approve.',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
					</p>
				</ConfirmDialog>
			) }
		</>
	);
}
