/**
 * Token budget (section id `budget`; UIX-063). Money caps per run/day/month (`budget.*_micros`,
 * dollars in the field), run token cap with k/M input and an "about" money hint, warning and
 * Economy points, auto-resume, unknown-price mode, the quality level (RangeControl with three
 * snap points; kept per user in /ui-state, A-18b-4) and a dry-run estimate (POST /estimate,
 * live region). Per-stage tier overrides have no setting key: not rendered (gap).
 */
import { useState } from '@wordpress/element';
import { Button, RangeControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { post } from '../../../api/client';
import { money } from '../../setup/util';
import Meter from '../../../shell/Meter';
import { Select, Text, Toggle, useDraft } from '../fields';
import Card from '../Card';
import {
	QUALITY_STEPS,
	fieldId,
	formatTokens,
	moneyField,
	parseMoney,
	parseTokens,
} from '../util';

function qualityLabel( q ) {
	switch ( q ) {
		case 'economy':
			return __(
				'Lowest cost',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'premium':
			return __(
				'Best quality',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Balanced',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

function MoneyCap( { k, label, help } ) {
	return (
		<Text
			k={ k }
			label={ label }
			help={ help }
			size="narrow"
			inputMode="decimal"
			fromValue={ ( v ) =>
				typeof v === 'number' ? moneyField( v ) : ( v ?? '' )
			}
			toValue={ ( v ) => {
				const m = parseMoney( v );
				return m === null ? v : m;
			} }
		/>
	);
}

function Quality() {
	const { value, set } = useDraft();
	const q = value( 'ui.quality' );
	const at = Math.max( 0, QUALITY_STEPS.indexOf( q ) );
	return (
		<div
			className="bbai-field bbai-field--range"
			data-bbai-tour="budget-slider"
		>
			<RangeControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				id={ fieldId( 'ui.quality' ) }
				label={ __(
					'Overall balance',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'Changes the quality level of every stage. Balanced is a good start.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				min={ 0 }
				max={ 100 }
				step={ 50 }
				withInputField={ false }
				marks={ QUALITY_STEPS.map( ( s, i ) => ( {
					value: i * 50,
					label: qualityLabel( s ),
				} ) ) }
				value={ at * 50 }
				renderTooltipContent={ ( v ) =>
					qualityLabel( QUALITY_STEPS[ Math.round( v / 50 ) ] )
				}
				aria-valuetext={ qualityLabel( QUALITY_STEPS[ at ] ) }
				onChange={ ( v ) =>
					set(
						'ui.quality',
						QUALITY_STEPS[
							Math.max(
								0,
								Math.min( 2, Math.round( ( v || 0 ) / 50 ) )
							)
						]
					)
				}
			/>
			<p className="bbai-note">{ qualityLabel( QUALITY_STEPS[ at ] ) }</p>
		</div>
	);
}

function DryRun( { quality } ) {
	const [ out, setOut ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const run = async () => {
		setBusy( true );
		setFailed( false );
		try {
			setOut( await post( '/estimate', {} ) );
		} catch {
			setFailed( true );
		}
		setBusy( false );
	};
	const level = out && out.levels && out.levels[ quality ];
	return (
		<div className="bbai-field" data-bbai-tour="budget-estimate">
			<h4>
				{ __(
					'Estimate',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h4>
			<p className="description">
				{ __(
					'See what your next run could cost. It makes no AI calls.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<Button
				variant="secondary"
				onClick={ run }
				isBusy={ busy }
				disabled={ busy }
			>
				{ __(
					'Estimate next run',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			<p role="status" aria-live="polite">
				{ level &&
					sprintf(
						/* translators: 1: low amount, 2: high amount, 3: number of pages. */
						_n(
							'Estimated AI bill: about %1$s to %2$s for %3$d page.',
							'Estimated AI bill: about %1$s to %2$s for %3$d pages.',
							Number( out.posts ) || 0,
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						money( level.low_micros ),
						money( level.max_micros ),
						Number( out.posts ) || 0
					) }
				{ failed &&
					__(
						"The estimate couldn't be made. Try again.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
			</p>
		</div>
	);
}

/**
 * Meter state (WP-QA-d5, DQ-07): over at or past the monthly limit, warn at or past the warn
 * percent (80 when unset), else pass. No limit set: off.
 *
 * @param {number} spent   Spent this month (micros).
 * @param {number} cap     Monthly limit (micros).
 * @param {number} warnPct Warn percent.
 * @return {string} pass | warn | fail | off.
 */
export function meterTone( spent, cap, warnPct ) {
	if ( ! cap ) {
		return 'off';
	}
	if ( spent >= cap ) {
		return 'fail';
	}
	const pct = warnPct > 0 && warnPct <= 100 ? warnPct : 80;
	return ( spent / cap ) * 100 >= pct ? 'warn' : 'pass';
}

function meterToneLabel( tone ) {
	switch ( tone ) {
		case 'fail':
			return __(
				'Limit reached',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'warn':
			return __(
				'Near the limit',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'pass':
			return __(
				'Within budget',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'No limit set',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

export default function Budget( { ctx } ) {
	const { value } = useDraft();
	const spent = Number( ctx.budget.spent_month ) || 0;
	const cap = Number( value( 'budget.month_cap_micros' ) ) || 0;
	const runTokens = value( 'budget.run_cap_tokens' );
	const tone = meterTone( spent, cap, Number( value( 'budget.warn_pct' ) ) );
	const toneLabel = meterToneLabel( tone );
	return (
		<>
			<Card
				title={ __(
					'This month',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				status={ tone }
				badge={ toneLabel }
			>
				<div className={ `bbai-budget-meter is-${ tone }` }>
					<Meter
						value={ spent }
						max={ cap }
						label={ sprintf(
							/* translators: 1: amount spent, 2: monthly limit. */
							__(
								'%1$s of %2$s used on your AI bill this month.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							money( spent ),
							money( cap )
						) }
					/>
				</div>
			</Card>
			<Card
				title={ __(
					'Spending limits',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				<MoneyCap
					k="budget.run_cap_micros"
					label={ __(
						'Run limit (US dollars)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'A run stops at this amount.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
				<MoneyCap
					k="budget.day_cap_micros"
					label={ __(
						'Daily limit (US dollars)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'The total across all runs in one day.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
				<div data-bbai-tour="budget-cap">
					<MoneyCap
						k="budget.month_cap_micros"
						label={ __(
							'Monthly limit (US dollars)',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						help={ __(
							"The most you'll spend in a calendar month.",
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					/>
				</div>
				<Text
					k="budget.run_cap_tokens"
					size="narrow"
					label={ __(
						'Run limit (tokens)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ sprintf(
						/* translators: %s: the same number written short, such as 1.5M. */
						__(
							'A token is a small chunk of text. You can type 1500000, 1,500,000 or 1.5M. Now: %s tokens.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						typeof runTokens === 'number'
							? formatTokens( runTokens )
							: '-'
					) }
					fromValue={ ( v ) =>
						typeof v === 'number' ? String( v ) : ( v ?? '' )
					}
					toValue={ ( v ) => {
						const n = parseTokens( v );
						return n === null ? v : n;
					} }
				/>
				<Text
					k="budget.warn_pct"
					size="narrow"
					type="number"
					min={ 1 }
					max={ 100 }
					label={ __(
						'Warn me at (percent of a limit)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'You get a warning before a limit is reached.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					toValue={ ( v ) => ( /^\d+$/.test( v ) ? Number( v ) : v ) }
				/>
				<Text
					k="budget.downgrade_pct"
					size="narrow"
					type="number"
					min={ 1 }
					max={ 100 }
					label={ __(
						'Switch to lowest cost at (percent of a limit)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						'Runs continue at the lowest-cost level until the limit.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					toValue={ ( v ) => ( /^\d+$/.test( v ) ? Number( v ) : v ) }
				/>
				<Toggle
					k="budget.auto_resume_scheduled"
					label={ __(
						'Resume scheduled runs when the next period starts',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
				<Toggle
					k="budget.auto_resume_manual"
					label={ __(
						'Resume runs you started when the next period starts',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				/>
				<Select
					k="budget.unknown_price_mode"
					label={ __(
						'When a price is unknown',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					help={ __(
						"Some services don't publish prices. BuddyBot can count tokens instead, or stop.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					options={ [
						{
							value: 'tokens',
							label: __(
								'Count tokens against the token limit',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
						{
							value: 'block',
							label: __(
								"Don't run",
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
						},
					] }
				/>
			</Card>
			<Card
				title={ __(
					'Quality and cost',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				<Quality />
				<DryRun quality={ value( 'ui.quality' ) } />
			</Card>
		</>
	);
}

export function budgetStatus( ctx ) {
	const spent = Number( ctx.budget.spent_month ) || 0;
	const cap =
		Number( ( ctx.settings || {} )[ 'budget.month_cap_micros' ] ) || 0;
	return sprintf(
		/* translators: 1: amount spent, 2: monthly limit. */
		__(
			'%1$s of %2$s used',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		money( spent ),
		money( cap )
	);
}
