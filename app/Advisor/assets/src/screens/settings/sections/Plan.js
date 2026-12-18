/**
 * Plan and licence (section id `plan`; UIX-005, UIX-062: manage_options too). Plan name and the
 * limits of the current plan (GET /entitlements), plan features from boot (resolver), with
 * "Not in this plan" as plain text. Licence entry and account management are WP-20; "Delete
 * all BuddyBot data" and "Download my data" have no route yet: not rendered (gaps).
 */
import { __, sprintf } from '@wordpress/i18n';

export function planName( key ) {
	switch ( key ) {
		case 'plus':
			return __(
				'Plus',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'pro':
			return __(
				'Pro',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'agency':
			return __(
				'Agency',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Free',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

function limitRows() {
	return [
		[
			'suggestions_per_month',
			__(
				'Suggestions per month',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'suggestions_per_run',
			__(
				'Suggestions per run',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'new_posts_per_month',
			__(
				'New posts per month',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'new_posts_per_run',
			__(
				'New posts per run',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'scheduled_min_interval_hours',
			__(
				'Shortest time between scheduled runs (hours)',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'google_properties',
			__(
				'Google properties',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'providers_connected',
			__(
				'AI services connected at once',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'history_retention_days',
			__(
				'History kept (days)',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'email_digest_min_interval_days',
			__(
				'Shortest time between summary emails (days)',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
	];
}

function featureRows() {
	return [
		[
			'detector.content_decay',
			__(
				'Pages losing traffic',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'detector.cannibalisation',
			__(
				'Pages competing with each other',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'multi_provider',
			__(
				'More than one AI service',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'refine_panel',
			__(
				'Refine a suggestion with the AI',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			'client_reports',
			__(
				'Client reports',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
	];
}

export default function Plan( { ctx } ) {
	const ent = ctx.entitlements || {};
	const limits = ent.limits || {};
	const features = ( ctx.boot && ctx.boot.features ) || {};
	const key = ent.plan || ( ctx.boot.plan && ctx.boot.plan.key ) || 'free';
	return (
		<>
			<p>
				{ sprintf(
					/* translators: %s: plan name. */
					__(
						'Your plan: %s.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					planName( key )
				) }
			</p>
			<table className="widefat striped bbai-plan-table">
				<caption className="screen-reader-text">
					{ __(
						'What your plan includes',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</caption>
				<thead>
					<tr>
						<th scope="col">
							{ __(
								'Item',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
						<th scope="col">
							{ __(
								'Your plan',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ limitRows()
						.filter( ( [ k ] ) => k in limits )
						.map( ( [ k, label ] ) => (
							<tr key={ k }>
								<th scope="row">{ label }</th>
								<td>
									{ Number( limits[ k ] ) > 0
										? String( limits[ k ] )
										: __(
												'Not in this plan',
												'buddybot-ai-custom-ai-assistant-and-chat-agent'
											) }
								</td>
							</tr>
						) ) }
					{ featureRows().map( ( [ k, label ] ) => (
						<tr key={ k }>
							<th scope="row">{ label }</th>
							<td>
								{ features[ k ] === true
									? __(
											'Included',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										)
									: __(
											'Not in this plan',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
		</>
	);
}

export function planStatus( ctx ) {
	const key =
		( ctx.entitlements && ctx.entitlements.plan ) ||
		( ctx.boot.plan && ctx.boot.plan.key ) ||
		'free';
	return sprintf(
		/* translators: %s: plan name. */
		__( '%s plan', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		planName( key )
	);
}
