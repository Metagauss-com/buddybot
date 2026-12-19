/**
 * Task 7: Finish (UIX-037). Summary with "Change" links that reopen tasks, tours checkbox
 * (default on; POST /onboarding/finish `tours` writes the per-user tour state), "Run BuddyBot
 * now" = finish with run_first:true, then POST /runs mode=analysis (finish never starts a
 * run server-side, D-119), then the run-progress line. "Skip the run for now" = finish
 * only. 409/412/429 show the server's catalogue text.
 */
import { useEffect, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button, CheckboxControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../../../store';
import { post } from '../../../api/client';
import RunProgress from '../../../shell/RunProgress';
import TaskError from '../TaskError';
import { taskTitle } from '../util';

const QUALITIES = [ 'economy', 'balanced', 'premium' ];

function doneText( done ) {
	return done
		? __( 'Done', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
		: __( 'Not set', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
}

export default function TaskFinish( { onboarding, openTask, onSaved } ) {
	const { uiState, boot } = useSelect( ( select ) => {
		const s = select( STORE_NAME );
		return { uiState: s.getUiState().data, boot: s.getBoot() };
	}, [] );
	const { fetchUiState } = useDispatch( STORE_NAME );
	const [ tours, setTours ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ runId, setRunId ] = useState( 0 );
	const [ finished, setFinished ] = useState( false );
	const byId = onboarding.by_id || {};

	useEffect( () => {
		fetchUiState();
	}, [ fetchUiState ] );

	const settings = ( uiState && uiState.settings ) || {};
	const quality = QUALITIES.includes( settings.setup_quality )
		? settings.setup_quality
		: 'balanced';

	const finish = async ( runFirst ) => {
		setBusy( true );
		setError( null );
		try {
			if ( ! finished ) {
				await post( '/onboarding/finish', {
					run_first: runFirst,
					tours,
				} );
				setFinished( true );
			}
			if ( runFirst ) {
				// JOB-051: a fresh estimate (no AI call, no run row) proves the cost was checked.
				const est = await post( '/runs', {
					mode: 'dry_run',
					quality,
				} );
				const run = await post( '/runs', {
					mode: 'analysis',
					quality,
					estimate_id: est ? est.estimate_id : undefined,
				} );
				setRunId( ( run && Number( run.id ) ) || -1 );
			}
			await onSaved();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};

	const rows = [ 'google', 'ai', 'voice', 'budget' ];

	return (
		<div className="bbai-task-body">
			<p>
				{ __(
					'Check your choices, then open BuddyBot. The first run starts when you press the button.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<table className="widefat striped">
				<tbody>
					{ rows.map( ( id ) => (
						<tr key={ id }>
							<th scope="row">{ taskTitle( id ) }</th>
							<td>{ doneText( byId[ id ] ) }</td>
							<td>
								<Button
									variant="link"
									onClick={ () => openTask( id ) }
									aria-label={ `${ __(
										'Change',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }: ${ taskTitle( id ) }` }
								>
									{ __(
										'Change',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</Button>
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __(
					'Show a short tour on each BuddyBot page',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				checked={ tours }
				onChange={ setTours }
			/>
			<TaskError error={ error } />
			{ finished && runId === 0 && (
				<p>
					<strong>
						{ __(
							"You're all set",
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</strong>{ ' ' }
					<a href={ ( boot.adminUrl || '' ) + 'admin.php?page=bbai' }>
						{ __(
							'Open BuddyBot',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</a>
				</p>
			) }
			{ runId !== 0 && (
				<>
					<h4>
						{ __(
							"You're all set",
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</h4>
					<RunProgress runId={ runId > 0 ? runId : 0 } />
				</>
			) }
			{ runId === 0 && (
				<div className="bbai-actions">
					<Button
						variant="primary"
						onClick={ () => finish( true ) }
						disabled={ busy }
						isBusy={ busy }
					>
						{ __(
							'Run BuddyBot now',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
					<Button
						variant="secondary"
						onClick={ () => finish( false ) }
						disabled={ busy }
					>
						{ __(
							'Skip the run for now',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				</div>
			) }
		</div>
	);
}
