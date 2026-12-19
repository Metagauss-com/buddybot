/**
 * Triggers (section id `trig`). `schedule` {cadence, weekday, hour}: cadence options finer than
 * the plan allows are not listed (`/entitlements` limits.scheduled_min_interval_hours); Free
 * shows 09b u.sched as plain text. Publish/update only mark posts for the next run: text.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Select, hourOptions, useDraft } from '../fields';
import Card from '../Card';

export const CADENCE_HOURS = {
	off: 0,
	daily: 24,
	every_3_days: 72,
	weekly: 168,
	biweekly: 336,
	monthly: 720,
};

export function cadenceName( c ) {
	switch ( c ) {
		case 'daily':
			return __(
				'Daily',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'every_3_days':
			return __(
				'Every 3 days',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'weekly':
			return __(
				'Weekly',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'biweekly':
			return __(
				'Every 2 weeks',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'monthly':
			return __(
				'Monthly',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Off',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

export function dayNames() {
	return [
		__( 'Monday', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		__( 'Tuesday', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		__( 'Wednesday', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		__( 'Thursday', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		__( 'Friday', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		__( 'Saturday', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		__( 'Sunday', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	];
}

/**
 * Cadences allowed by the plan (always includes off and the current value).
 *
 * @param {Object} ctx     Data context.
 * @param {string} current Current cadence.
 * @return {string[]} Cadences.
 */
export function allowedCadences( ctx, current ) {
	const limits = ( ctx.entitlements && ctx.entitlements.limits ) || {};
	const min = Number( limits.scheduled_min_interval_hours ) || 0;
	return Object.keys( CADENCE_HOURS ).filter(
		( c ) => c === 'off' || c === current || CADENCE_HOURS[ c ] >= min
	);
}

export default function Triggers( { ctx } ) {
	const { value, set } = useDraft();
	const saved = ( ctx.settings && ctx.settings.schedule ) || {};
	const schedule = {
		cadence: 'off',
		weekday: 1,
		hour: 3,
		...value( 'schedule' ),
	};
	const update = ( patch ) => set( 'schedule', { ...schedule, ...patch } );
	const days = dayNames();
	const free = ( ctx.entitlements.plan || ctx.boot.plan?.key ) === 'free';
	return (
		<>
			<Card>
				<Select
					k="schedule"
					label={ __(
						'Scheduled run',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'Runs in the background. Nothing changes on your site without your approval.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ schedule.cadence }
					options={ allowedCadences( ctx, saved.cadence ).map(
						( c ) => ( {
							value: c,
							label: cadenceName( c ),
						} )
					) }
					onChange={ ( c ) => update( { cadence: c } ) }
				/>
				{ free && (
					<p className="bbai-note">
						{ __(
							'Your plan can run BuddyBot once a week. Plus runs it every 3 days; Pro and Agency daily.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				) }
				{ schedule.cadence !== 'off' &&
					schedule.cadence !== 'daily' && (
						<Select
							k="schedule.weekday"
							label={ __(
								'Day',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
							value={ String( schedule.weekday ) }
							options={ days.map( ( d, i ) => ( {
								value: String( i + 1 ),
								label: d,
							} ) ) }
							onChange={ ( v ) =>
								update( { weekday: Number( v ) } )
							}
						/>
					) }
				{ schedule.cadence !== 'off' && (
					<Select
						k="schedule.hour"
						label={ __(
							'Earliest time',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						help={ sprintf(
							/* translators: %s: site timezone. */
							__(
								"Times use your site's timezone: %s.",
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							ctx.boot.siteTz || 'UTC'
						) }
						value={ String( schedule.hour ) }
						options={ hourOptions() }
						onChange={ ( v ) => update( { hour: Number( v ) } ) }
					/>
				) }
				<p className="description">
					{ __(
						"Scheduled runs depend on WordPress's built-in scheduler, which only fires when someone visits your site. A real server cron job makes runs start on time.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			</Card>
			<Card
				title={ __(
					'After you publish or update',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				<p>
					{ __(
						'Publishing or updating a post does not start a run. BuddyBot marks the post and looks at it again in the next run, once Google has new data.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			</Card>
		</>
	);
}

export function triggersStatus( ctx ) {
	const s = ( ctx.settings && ctx.settings.schedule ) || {};
	if ( ! s.cadence || s.cadence === 'off' ) {
		return __(
			'Manual only',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	const hour = `${ String( s.hour ?? 0 ).padStart( 2, '0' ) }:00`;
	if ( s.cadence === 'daily' ) {
		return `${ cadenceName( s.cadence ) }, ${ hour }`;
	}
	const day = dayNames()[ ( Number( s.weekday ) || 1 ) - 1 ] || '';
	return `${ cadenceName( s.cadence ) }, ${ day } ${ hour }`;
}
