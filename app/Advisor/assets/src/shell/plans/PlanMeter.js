/**
 * Overview plan meter (SRS 09 Overview status row, D-030; WP-20c). "<Plan> plan", the suggestions used
 * this month with a meter, and the quiet "Compare plans" link. The link opens a dialog popover with the
 * compact table; the "A higher plan raises this limit" sentence (09b u.plan_popover) shows only at 80%
 * or more. Plan labels come from the resolver; meaning is always in text, never colour alone.
 */
import { useRef, useState } from '@wordpress/element';
import { Button, Popover } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import Meter from '../Meter';
import PlansTable from './PlansTable';
import { meterOf } from './util';
import './plans.scss';

/**
 * @param {Object}   props             Props.
 * @param {string}   props.label       Plan label from the resolver ("BuddyBot Free").
 * @param {Object}   props.usage       `usage.suggestions` ({ used, limit }).
 * @param {Object[]} props.plans       `plans[]` from /entitlements (managers only; none: no link).
 * @param {string}   props.settingsUrl Address of Settings > Plan.
 * @param {string}   props.windowText  Text for the reset date, already formatted.
 * @return {Element} Meter block.
 */
export default function PlanMeter( {
	label,
	usage,
	plans,
	settingsUrl,
	windowText,
} ) {
	const [ open, setOpen ] = useState( false );
	const trigger = useRef( null );
	const m = meterOf( usage );
	let text = __(
		'Not available',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
	if ( m && m.unlimited ) {
		text = sprintf(
			/* translators: %d: suggestions used this month. */
			__(
				'%d suggestions used this month. Your plan has no monthly limit.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			m.used
		);
	} else if ( m ) {
		text = sprintf(
			/* translators: 1: suggestions used, 2: monthly limit. */
			__(
				'%1$d of %2$d suggestions used this month',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			m.used,
			m.limit
		);
	}
	const close = () => {
		setOpen( false );
		if ( trigger.current ) {
			trigger.current.focus();
		}
	};
	const canCompare = Array.isArray( plans ) && plans.length > 0;
	const high = !! m && ! m.unlimited && m.limit > 0 && m.pct >= 80;
	return (
		<div className="bbai-plan-meter" data-bbai-tour="plan-meter">
			{ label && (
				<p className="bbai-plan-meter__line">
					{ sprintf(
						/* translators: %s: plan name, for example "BuddyBot Free". */
						__(
							'%s plan',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						label
					) }
				</p>
			) }
			{ m && ! m.unlimited ? (
				<Meter value={ m.used } max={ m.limit } label={ text } />
			) : (
				<p>{ text }</p>
			) }
			{ windowText && <p className="bbai-card__muted">{ windowText }</p> }
			{ canCompare && (
				<>
					<Button
						ref={ trigger }
						variant="link"
						className="bbai-quiet bbai-plan-meter__quiet"
						aria-haspopup="dialog"
						aria-expanded={ open }
						onClick={ () => ( open ? close() : setOpen( true ) ) }
					>
						{ __(
							'Compare plans',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
					{ open && (
						<Popover
							anchor={ trigger.current }
							placement="bottom-start"
							offset={ 8 }
							flip
							shift
							resize={ false }
							focusOnMount="firstElement"
							onClose={ close }
							onFocusOutside={ close }
						>
							{ /* eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- dialog: Esc closes. */ }
							<div
								className="bbai-plan-popover"
								role="dialog"
								aria-label={ __(
									'Compare plans',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
								onKeyDown={ ( event ) => {
									if ( event.key === 'Escape' ) {
										event.stopPropagation();
										close();
									}
								} }
							>
								{ high && (
									<p>
										{ sprintf(
											/* translators: %1$d: suggestions a month in the plan. */
											__(
												'Your plan includes %1$d suggestions a month. A higher plan raises this limit.',
												'buddybot-ai-custom-ai-assistant-and-chat-agent'
											),
											m.limit
										) }
									</p>
								) }
								<PlansTable plans={ plans } compact />
								{ settingsUrl && (
									<p className="bbai-plan-popover__links">
										<a href={ settingsUrl }>
											{ __(
												'Plan settings',
												'buddybot-ai-custom-ai-assistant-and-chat-agent'
											) }
										</a>
									</p>
								) }
							</div>
						</Popover>
					) }
				</>
			) }
		</div>
	);
}
