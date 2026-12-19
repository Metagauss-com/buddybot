/**
 * Overview plan summary (SRS 09 Overview status row, D-030; WP-20c, F-01). "<Plan> plan", one line saying
 * every plan runs on the user's own AI key, and the quiet "Compare plans" link. The link opens a dialog
 * popover with the compact feature table. No plan counts or limits anything, so there is no meter. Plan
 * labels come from the resolver; meaning is always in text, never colour alone.
 */
import { useRef, useState } from '@wordpress/element';
import { Button, Popover } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import PlansTable from './PlansTable';
import './plans.scss';

/**
 * @param {Object}   props             Props.
 * @param {string}   props.label       Plan label from the resolver ("BuddyBot Free").
 * @param {Object[]} props.plans       `plans[]` from /entitlements (managers only; none: no link).
 * @param {string}   props.settingsUrl Address of Settings > Plan.
 * @return {Element} Plan block.
 */
export default function PlanSummary( { label, plans, settingsUrl } ) {
	const [ open, setOpen ] = useState( false );
	const trigger = useRef( null );
	const close = () => {
		setOpen( false );
		if ( trigger.current ) {
			trigger.current.focus();
		}
	};
	const canCompare = Array.isArray( plans ) && plans.length > 0;
	return (
		<div className="bbai-plan-meter" data-bbai-tour="plan-summary">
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
			<p className="bbai-card__muted">
				{ __(
					'All plans run on your own AI key. Plans differ by features.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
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
							placement="bottom-end"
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
