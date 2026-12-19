/**
 * Plans (section id `plan`; UIX-005, UIX-062: manage_options too; SRS 11 10.1, WP-20c, F-01): your plan,
 * the feature comparison table, trial / account / "Check licence again" buttons and one FAQ. No plan
 * counts or limits anything, so there are no meters.
 * Every plan label, number and date comes from GET /entitlements (the resolver and plans.php); JS holds
 * no plan name, price or plan logic (LIC-004). The "Your data" card holds the delete-data-on-uninstall
 * checkbox (WP-21b, H-30); "Download my data" has no route yet and is not rendered (gap).
 */
import { useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { post } from '../../../api/client';
import { STORE_NAME } from '../../../store';
import { useToast } from '../../../shell/Toasts';
import PlansTable from '../../../shell/plans/PlansTable';
import { dateOnly } from '../../../shell/plans/util';
import Card from '../Card';
import { Checkbox, Text } from '../fields';

function planLabel( ctx ) {
	const ent = ctx.entitlements || {};
	return ent.label || ( ctx.boot.plan && ctx.boot.plan.label ) || '';
}

function CheckAgain() {
	const store = useDispatch( STORE_NAME );
	const toast = useToast();
	const [ busy, setBusy ] = useState( false );
	const [ result, setResult ] = useState( '' );
	const run = async () => {
		setBusy( true );
		setResult( '' );
		try {
			const out = await post( '/entitlements/refresh', {} );
			if ( out && out.changed ) {
				toast(
					sprintf(
						/* translators: %s: plan name. */
						__(
							'Plan updated to %s',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						out.label
					),
					{ status: 'success' }
				);
				store.fetchEntitlements();
			} else {
				setResult(
					__(
						'No change.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				);
			}
		} catch ( error ) {
			store.noteError( error );
			setResult(
				__(
					"BuddyBot couldn't check your licence. Try again in a few minutes.",
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				)
			);
		}
		setBusy( false );
	};
	return (
		<>
			<Button variant="secondary" isBusy={ busy } onClick={ run }>
				{ __(
					'Check licence again',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			<span className="bbai-plan-meter__result" role="status">
				{ result }
			</span>
		</>
	);
}

function Faq() {
	const items = [
		[
			__(
				'Does a plan limit how much BuddyBot works?',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'No. Every plan runs on your own AI key. Plans differ by features.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			__(
				'Do you charge for AI usage?',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'BuddyBot charges for the plugin, never for AI usage. You pay your AI provider directly.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			__(
				'Can I cancel?',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'See your account page for billing terms.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		[
			__(
				'What happens to my suggestions on a lower plan?',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				"Everything you've already created stays available. Features from the old plan stop.",
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
	];
	return (
		<Card
			title={ __(
				'Questions',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			<div className="bbai-plan-faq">
				{ items.map( ( [ q, a ] ) => (
					<details key={ q }>
						<summary>{ q }</summary>
						<p>{ a }</p>
					</details>
				) ) }
			</div>
		</Card>
	);
}

export default function Plan( { ctx } ) {
	const ent = ctx.entitlements || {};
	const label = planLabel( ctx );
	const trial = ent.trial || {};
	const licence = ent.licence || {};
	const paid = !! ent.plan && ent.plan !== 'free';
	let sourceLine = '';
	if ( ent.is_trial ) {
		sourceLine = __(
			'Trial',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	} else if ( paid ) {
		sourceLine = __(
			'Your subscription',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	const dateLine = ent.is_trial
		? dateOnly( ent.trial_ends_gmt ) &&
			sprintf(
				/* translators: %s: date. */
				__(
					'Trial ends on %s',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				dateOnly( ent.trial_ends_gmt )
			)
		: paid &&
			dateOnly( licence.renews_gmt ) &&
			sprintf(
				/* translators: %s: date. */
				__(
					'Renews on %s',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				dateOnly( licence.renews_gmt )
			);
	return (
		<>
			<Card
				title={ __(
					'Your plan',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				tour="plan-card"
			>
				<p className="bbai-plan-name">{ label }</p>
				{ sourceLine && (
					<p className="description">
						{ sourceLine }
						{ dateLine ? ' \u00b7 ' + dateLine : '' }
					</p>
				) }
				{ ent.premium_missing && (
					<p>
						{ __(
							'Your licence includes BuddyBot premium features. Install the premium version from your account page to use them.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				) }
				{ paid && ctx.boot.caps && ctx.boot.caps.secrets && (
					<p className="description">
						{ __(
							'Your licence key is on your account page.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				) }
				<div className="bbai-plan-actions">
					{ trial.available && trial.url && (
						<Button variant="primary" href={ trial.url }>
							{ trial.label }
						</Button>
					) }
					{ ent.account_url && (
						<Button variant="secondary" href={ ent.account_url }>
							{ __(
								'Manage account',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</Button>
					) }
					<CheckAgain />
				</div>
				{ trial.available && trial.note && (
					<p className="description">{ trial.note }</p>
				) }
				{ ent.upgrade_url && (
					<p>
						<a href={ ent.upgrade_url }>
							{ __(
								'See plan options',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</a>
					</p>
				) }
			</Card>
			<Card
				title={ __(
					'Compare plans',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				tour="plan-table"
			>
				<PlansTable plans={ ent.plans } />
			</Card>
			<Faq />
			<Card
				title={ __(
					'Your data',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				<Checkbox
					k="delete_data_on_uninstall"
					label={ __(
						'Delete all BuddyBot data when the plugin is deleted',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						"Removes BuddyBot's tables, settings and post meta. Data from BuddyBot 1.x chatbots is never touched.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
				<Text
					k="history_retention_days"
					type="number"
					size="narrow"
					min={ 7 }
					max={ 730 }
					label={ __(
						'Keep history for (days)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'From 7 to 730. Older decisions leave the History list.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					toValue={ ( v ) => ( /^\d+$/.test( v ) ? Number( v ) : v ) }
				/>
			</Card>
		</>
	);
}

export function planStatus( ctx ) {
	const label = planLabel( ctx );
	return label
		? sprintf(
				/* translators: %s: plan name, for example "BuddyBot Free". */
				__(
					'%s plan',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				label
			)
		: __( 'Plan', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
}
