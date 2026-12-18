/**
 * Row 1 status cards: pending review (the ONE primary button, UIX-040), last run, next run,
 * plan usage (Compare plans only when `upgrade_url` is set, 09b S10).
 */
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import Meter from '../../shell/Meter';
import RunNow from './RunNow';
import { adminPage, when } from './util';

export function PendingCard( { pending, adminUrl, canRun } ) {
	return (
		<div className="bbai-card">
			<h2 className="bbai-card__title">
				{ __(
					'Waiting for your review',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			{ pending > 0 ? (
				<>
					<p className="bbai-card__big">{ pending }</p>
					<Button
						variant="primary"
						href={ adminPage( adminUrl, { page: 'bbai-review' } ) }
					>
						{ sprintf(
							/* translators: %1$d: number of suggestions. */
							_n(
								'Review %1$d suggestion',
								'Review %1$d suggestions',
								pending,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							pending
						) }
					</Button>
				</>
			) : (
				<>
					<p>
						{ __(
							'Nothing is waiting. The next run will add new ideas.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
					{ canRun && <RunNow primary /> }
				</>
			) }
		</div>
	);
}

export function LastRunCard( { lastRun, adminUrl, canManage } ) {
	return (
		<div className="bbai-card">
			<h2 className="bbai-card__title">
				{ __(
					'Last run',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			{ lastRun ? (
				<>
					<p>
						{ sprintf(
							/* translators: 1: run number, 2: date and time, 3: status. */
							__(
								'Run #%1$d ended %2$s (%3$s).',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							Number( lastRun.id ),
							when( lastRun.finished_gmt ) || '-',
							String( lastRun.status )
						) }
					</p>
					{ canManage && (
						<a
							href={ adminPage( adminUrl, {
								page: 'bbai-logs',
								tab: 'runs',
							} ) }
						>
							{ __(
								'View run log',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</a>
					) }
				</>
			) : (
				<p>
					{ __(
						'No run yet',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
		</div>
	);
}

export function NextRunCard( { next, adminUrl, canManage } ) {
	return (
		<div className="bbai-card">
			<h2 className="bbai-card__title">
				{ __(
					'Next run',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			<p>
				{ next
					? when( next )
					: __(
							'Runs only when you start one',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
			</p>
			{ canManage && (
				<a
					href={ adminPage( adminUrl, {
						page: 'bbai-settings',
						section: 'triggers',
					} ) }
				>
					{ __(
						'Change schedule',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</a>
			) }
		</div>
	);
}

export function UsageCard( { usage, upgradeUrl } ) {
	const u = usage && usage.suggestions ? usage.suggestions : null;
	let text = __(
		'Not available',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
	let meter = null;
	if ( u && Number( u.limit ) < 0 ) {
		text = sprintf(
			/* translators: %1$d: suggestions used. */
			__(
				'%1$d suggestions used. Your plan has no monthly limit.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			Number( u.used ) || 0
		);
	} else if ( u ) {
		text = sprintf(
			/* translators: 1: used, 2: limit, 3: reset date. */
			__(
				'%1$d of %2$d suggestions used. Resets %3$s.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			Number( u.used ) || 0,
			Number( u.limit ) || 0,
			when( u.window_end_gmt ) || '-'
		);
		meter = (
			<Meter
				value={ Number( u.used ) || 0 }
				max={ Number( u.limit ) || 0 }
				label={ text }
			/>
		);
	}
	return (
		<div className="bbai-card">
			<h2 className="bbai-card__title">
				{ __(
					'Plan usage',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			{ meter || <p>{ text }</p> }
			{ upgradeUrl ? (
				<a className="bbai-quiet" href={ upgradeUrl }>
					{ __(
						'Compare plans',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</a>
			) : null }
		</div>
	);
}
