/**
 * Run progress line with Pause/Resume and Cancel (cancel asks first, with keep_ready), and the
 * failure banner (UIX-075). Polls /status with the 18a poller (5 s, visible tab only, 15 s
 * after 2 minutes) while a run is active.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, Notice } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { createPoller } from '../../store/polling';
import { runIsActive } from '../../store/runs';
import ConfirmDialog from '../../shell/ConfirmDialog';
import { useToast } from '../../shell/Toasts';

// JobRepository::STAGES order.
const STAGES = [
	'collect',
	'digest',
	'profile',
	'candidates',
	'plan',
	'execute',
	'verify',
	'finalize',
];

/**
 * Plain stage name.
 *
 * @param {string} stage Stage key.
 * @return {string} Name.
 */
export function stageName( stage ) {
	const names = {
		collect: __(
			'reading your posts and Google data',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		digest: __(
			'summarising your posts',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		profile: __(
			'learning your site',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		candidates: __(
			'finding opportunities',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		plan: __(
			'planning changes',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		execute: __(
			'writing suggestions',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		verify: __(
			'checking suggestions',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		finalize: __(
			'finishing up',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	};
	return names[ stage ] || stage;
}

/**
 * Stage text for the status line.
 *
 * @param {Object} run RunStatus.
 * @return {string} Text.
 */
export function runText( run ) {
	const stage = String( run.stage || '' );
	const idx = STAGES.indexOf( stage );
	const head =
		run.status === 'paused'
			? __(
					'The run is paused.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				)
			: __(
					'A run is in progress.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				);
	const where =
		idx >= 0
			? sprintf(
					/* translators: 1: stage number, 2: number of stages, 3: stage name. */
					__(
						'Stage %1$d of %2$d: %3$s.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					idx + 1,
					STAGES.length,
					stageName( stage )
				)
			: '';
	const jobs = sprintf(
		/* translators: 1: jobs done, 2: jobs in total. */
		__(
			'%1$d of %2$d jobs done.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		Number( run.jobs_done ) || 0,
		Number( run.jobs_total ) || 0
	);
	return [ head, where, jobs ].filter( Boolean ).join( ' ' );
}

export function useRunPolling( run ) {
	const { fetchStatus } = useDispatch( STORE_NAME );
	const latest = useRef( run );
	latest.current = run;
	const active = runIsActive( run );
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		const poller = createPoller( {
			poll: () => fetchStatus(),
			isActive: () => runIsActive( latest.current ),
		} );
		poller.start();
		return () => poller.stop();
	}, [ active, fetchStatus ] );
}

export default function RunLine( { run, canManage } ) {
	const { runControl } = useDispatch( STORE_NAME );
	const [ confirm, setConfirm ] = useState( false );
	const [ keep, setKeep ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const toast = useToast();
	useRunPolling( run );
	if ( ! runIsActive( run ) ) {
		return null;
	}
	const act = async ( op, data ) => {
		setBusy( true );
		const out = await runControl( run.id, op, data );
		setBusy( false );
		setConfirm( false );
		if ( ! out.ok ) {
			toast( out.error.message, { status: 'error' } );
		}
	};
	const paused = run.status === 'paused';
	return (
		<div className="bbai-runline">
			<p role="status">{ runText( run ) }</p>
			{ canManage && (
				<div className="bbai-runline__actions">
					<Button
						variant="secondary"
						disabled={ busy }
						onClick={ () => act( paused ? 'resume' : 'pause' ) }
					>
						{ paused
							? __(
									'Resume',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								)
							: __(
									'Pause',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
					</Button>
					<Button
						variant="tertiary"
						isDestructive
						disabled={ busy }
						onClick={ () => setConfirm( true ) }
					>
						{ __(
							'Cancel run',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				</div>
			) }
			{ confirm && (
				<ConfirmDialog
					title={ __(
						'Cancel this run?',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					confirmLabel={ __(
						'Cancel run',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					isDestructive
					isBusy={ busy }
					onConfirm={ () => act( 'cancel', { keep_ready: keep } ) }
					onCancel={ () => setConfirm( false ) }
				>
					<p>
						{ __(
							'BuddyBot stops this run. Nothing on your site is changed.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __(
							'Keep the suggestions that are already ready',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						checked={ keep }
						onChange={ setKeep }
					/>
				</ConfirmDialog>
			) }
		</div>
	);
}

export function FailureBanner( { lastRun, canManage } ) {
	const { runControl } = useDispatch( STORE_NAME );
	const [ busy, setBusy ] = useState( false );
	const toast = useToast();
	if ( ! lastRun || lastRun.status !== 'failed' ) {
		return null;
	}
	const retry = async () => {
		setBusy( true );
		const out = await runControl( lastRun.id, 'retry-failed' );
		setBusy( false );
		if ( ! out.ok ) {
			toast( out.error.message, { status: 'error' } );
		}
	};
	return (
		<Notice status="error" isDismissible={ false } className="bbai-failure">
			<p>
				{ sprintf(
					/* translators: %d: run number. */
					__(
						'Run #%d stopped with an error before it finished.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					Number( lastRun.id )
				) }
			</p>
			{ canManage && (
				<Button
					variant="secondary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ retry }
				>
					{ __(
						'Retry run',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			) }
		</Notice>
	);
}
