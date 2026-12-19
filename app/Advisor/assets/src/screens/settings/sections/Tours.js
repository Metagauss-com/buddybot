/**
 * Onboarding tours (section id `tours`; SRS 09 section 8, 09b S9). Per-tour status from
 * /ui-state `tours` (null = will show, done, hidden), Replay / Turn back on per tour and Reset
 * all (confirm 09b d.reset_tours) write `tours` right away; the single-key shortcuts toggle is
 * saved with the save bar (`review.shortcuts`, read by the Review screen in WP-19).
 */
import { useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import ConfirmDialog from '../../../shell/ConfirmDialog';
import { navigate } from '../../../shell/useTour';
import { Toggle, useDraft } from '../fields';

export const TOUR_IDS = [
	'overview',
	'review',
	'settings',
	'logs',
	'setup',
	'connect',
	'budget',
];

// Page of each tour; Replay opens it with `tour=<id>` (WP-19e).
const PAGES = {
	overview: { page: 'bbai' },
	review: { page: 'bbai-review' },
	settings: { page: 'bbai-settings' },
	logs: { page: 'bbai-logs' },
	setup: { page: 'bbai', view: 'setup' },
	connect: { page: 'bbai-settings', section: 'conn' },
	budget: { page: 'bbai-settings', section: 'budget' },
};

/**
 * @param {string} adminUrl Admin URL.
 * @param {string} id       Tour id.
 * @return {string} Page URL that starts the tour once.
 */
export function tourUrl( adminUrl, id ) {
	return addQueryArgs( ( adminUrl || '' ) + 'admin.php', {
		...PAGES[ id ],
		tour: id,
	} );
}

function tourName( id ) {
	switch ( id ) {
		case 'overview':
			return __(
				'Overview',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'review':
			return __(
				'Review suggestions',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'settings':
			return __(
				'Settings',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'logs':
			return __(
				'Logs and health',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'setup':
			return __(
				'Setup',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'connect':
			return __(
				'Connect your data',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Understand budgets',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

function tourState( v ) {
	if ( v === 'done' ) {
		return __(
			'Completed',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	if ( v === 'hidden' ) {
		return __(
			'Turned off',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return __(
		'Shows on your next visit',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
}

export default function Tours( { ctx } ) {
	const { store } = useDraft();
	const [ confirm, setConfirm ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const tours = ( ctx.uiState && ctx.uiState.tours ) || {};

	const write = async ( patch ) => {
		setBusy( true );
		await store.saveUiState( { tours: patch } );
		setBusy( false );
	};

	return (
		<>
			<ul className="bbai-settings-list">
				{ TOUR_IDS.map( ( id ) => (
					<li key={ id }>
						<span>
							<strong>{ tourName( id ) }</strong>{ ' ' }
							<span>{ tourState( tours[ id ] ) }</span>
						</span>
						{ ( tours[ id ] === 'done' ||
							tours[ id ] === 'hidden' ) && (
							<Button
								variant="secondary"
								disabled={ busy }
								onClick={ async () => {
									const replay = tours[ id ] === 'done';
									await write( { [ id ]: null } );
									if ( replay ) {
										navigate(
											tourUrl(
												ctx.boot && ctx.boot.adminUrl,
												id
											)
										);
									}
								} }
								aria-label={
									tours[ id ] === 'done'
										? sprintf(
												/* translators: %s: tour name. */
												__(
													'Replay: %s',
													'buddybot-ai-custom-ai-assistant-and-chat-agent'
												),
												tourName( id )
											)
										: sprintf(
												/* translators: %s: tour name. */
												__(
													'Turn back on: %s',
													'buddybot-ai-custom-ai-assistant-and-chat-agent'
												),
												tourName( id )
											)
								}
							>
								{ tours[ id ] === 'done'
									? __(
											'Replay',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										)
									: __(
											'Turn back on',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
							</Button>
						) }
					</li>
				) ) }
			</ul>
			<p>
				<Button
					variant="secondary"
					disabled={ busy }
					onClick={ () => setConfirm( true ) }
				>
					{ __(
						'Reset all tours',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</p>
			<Toggle
				k="ui.shortcuts"
				label={ __(
					'Single-key shortcuts',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'For example j and k to move between suggestions. Turn off if they get in the way of your screen reader or other tools.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			/>
			{ confirm && (
				<ConfirmDialog
					title={ __(
						'Reset all tours?',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					confirmLabel={ __(
						'Reset tours',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					isBusy={ busy }
					onCancel={ () => setConfirm( false ) }
					onConfirm={ async () => {
						await write(
							Object.fromEntries(
								TOUR_IDS.map( ( id ) => [ id, null ] )
							)
						);
						setConfirm( false );
					} }
				>
					<p>
						{ __(
							'Every guided walkthrough shows again on your next visit.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				</ConfirmDialog>
			) }
		</>
	);
}

export function toursStatus( ctx ) {
	const tours = ( ctx.uiState && ctx.uiState.tours ) || {};
	const n = TOUR_IDS.filter( ( id ) => tours[ id ] === 'done' ).length;
	return sprintf(
		/* translators: %d: number of completed tours. */
		__( '%d completed', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		n
	);
}
