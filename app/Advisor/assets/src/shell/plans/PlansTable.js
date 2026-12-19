/**
 * Compact comparison of the plans (SRS 11 10.1). Shared by Settings > Plan and the Overview plan
 * popover. Rows come from GET /entitlements `plans[]` (values from plans.php); labels are the
 * resolver's, so no plan name lives in JS (LIC-004). The price column appears only when the
 * payload carries prices (owner approval pending). Below 783 px each row is a card.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { cadenceText } from './util';
import './plans.scss';

const NO_LIMIT = () =>
	__( 'No fixed limit', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );

function checks( d ) {
	const extra = [];
	if ( d && d.content_decay ) {
		extra.push(
			__(
				'Pages losing traffic',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			)
		);
	}
	if ( d && d.cannibalisation ) {
		extra.push(
			__(
				'Pages competing with each other',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			)
		);
	}
	if ( d && d.yoy ) {
		extra.push(
			__(
				'Year on year changes',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			)
		);
	}
	return [
		__( 'Core checks', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		...extra,
	];
}

/**
 * Whether the wrapper scrolls sideways (WP-21c): drives the visible scroll hint.
 *
 * @param {Object} ref Wrapper ref.
 * @return {boolean} True when the table is wider than its wrapper.
 */
export function useOverflowX( ref ) {
	const [ over, setOver ] = useState( false );
	useEffect( () => {
		const el = ref.current;
		if ( ! el ) {
			return undefined;
		}
		const check = () => setOver( el.scrollWidth > el.clientWidth + 1 );
		check();
		if ( typeof window.ResizeObserver !== 'function' ) {
			window.addEventListener( 'resize', check );
			return () => window.removeEventListener( 'resize', check );
		}
		const ro = new window.ResizeObserver( check );
		ro.observe( el );
		if ( el.firstElementChild ) {
			ro.observe( el.firstElementChild );
		}
		return () => ro.disconnect();
	}, [ ref ] );
	return over;
}

/**
 * @param {Object}   props         Props.
 * @param {Object[]} props.plans   `plans[]` from /entitlements.
 * @param {boolean}  props.compact Fewer columns (popover).
 * @param {string}   props.tour    Optional data-bbai-tour value.
 * @return {Element|null} Table.
 */
export default function PlansTable( { plans, compact = false, tour } ) {
	const wrap = useRef( null );
	const over = useOverflowX( wrap );
	if ( ! Array.isArray( plans ) || plans.length === 0 ) {
		return null;
	}
	const priced = plans.some(
		( p ) => p.price_usd_year !== null && p.price_usd_year !== undefined
	);
	const cols = [
		{
			id: 'suggestions',
			head: __(
				'Suggestions a month',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			cell: ( p ) => {
				const n = Number( p.suggestions_per_month );
				return n < 0
					? NO_LIMIT()
					: sprintf(
							/* translators: %d: number of suggestions. */
							_n(
								'%d suggestion',
								'%d suggestions',
								n,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							n
						);
			},
		},
		{
			id: 'posts',
			head: __(
				'New posts a month',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			cell: ( p ) => {
				const n = Number( p.new_posts_per_month );
				return n < 0
					? NO_LIMIT()
					: sprintf(
							/* translators: %d: number of posts. */
							_n(
								'%d post',
								'%d posts',
								n,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							n
						);
			},
		},
		{
			id: 'schedule',
			head: __(
				'Scheduled runs',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			cell: ( p ) => cadenceText( p.scheduled_min_interval_hours ),
		},
		{
			id: 'checks',
			head: __(
				'Checks',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			skipCompact: true,
			cell: ( p ) => (
				<ul className="bbai-plans-table__list">
					{ checks( p.detectors ).map( ( t ) => (
						<li key={ t }>{ t }</li>
					) ) }
				</ul>
			),
		},
		{
			id: 'services',
			head: __(
				'AI services',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			skipCompact: true,
			cell: ( p ) => {
				const n = Number( p.providers_connected );
				return n < 0
					? NO_LIMIT()
					: sprintf(
							/* translators: %d: number of AI services. */
							_n(
								'%d service',
								'%d services',
								n,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							n
						);
			},
		},
		{
			id: 'history',
			head: __(
				'History kept',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			skipCompact: true,
			cell: ( p ) => {
				const n = Number( p.history_retention_days );
				return n < 0
					? NO_LIMIT()
					: sprintf(
							/* translators: %d: number of days. */
							_n(
								'%d day',
								'%d days',
								n,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							n
						);
			},
		},
		{
			id: 'sites',
			head: __(
				'Sites',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			cell: ( p ) => {
				const n = Number( p.sites );
				return sprintf(
					/* translators: %d: number of sites. */
					_n(
						'%d site',
						'%d sites',
						n,
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					n
				);
			},
		},
	];
	if ( priced ) {
		cols.push( {
			id: 'price',
			head: __(
				'Price a year',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			cell: ( p ) =>
				p.price_usd_year === null || p.price_usd_year === undefined
					? ''
					: sprintf(
							/* translators: %d: price in US dollars. */
							__(
								'$%d',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							Number( p.price_usd_year )
						),
		} );
	}
	const shown = cols.filter( ( c ) => ! ( compact && c.skipCompact ) );
	return (
		<>
			<div
				className="bbai-plans-table-wrap"
				ref={ wrap }
				role="region"
				tabIndex={ 0 }
				aria-label={ __(
					'What each plan includes',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				<table
					className={ `bbai-plans-table${ compact ? ' is-compact' : '' }` }
					data-bbai-tour={ tour }
				>
					<caption className="screen-reader-text">
						{ __(
							'What each plan includes',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</caption>
					<thead>
						<tr>
							<th scope="col">
								{ __(
									'Plan',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							{ shown.map( ( c ) => (
								<th key={ c.id } scope="col">
									{ c.head }
								</th>
							) ) }
						</tr>
					</thead>
					<tbody>
						{ plans.map( ( p ) => (
							<tr
								key={ p.plan }
								className={
									p.current ? 'is-current' : undefined
								}
							>
								<th scope="row">
									{ p.label }
									{ p.current && (
										<span className="bbai-plans-table__you">
											{ __(
												'Your plan',
												'buddybot-ai-custom-ai-assistant-and-chat-agent'
											) }
										</span>
									) }
								</th>
								{ shown.map( ( c ) => (
									<td key={ c.id } data-label={ c.head }>
										{ c.cell( p ) }
									</td>
								) ) }
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
			{ over && (
				<p className="bbai-plans-table__hint">
					{ __(
						'Scroll sideways to see every column.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
		</>
	);
}
