/**
 * Compact comparison of the plans (SRS 11 10.1). Shared by Settings > Plan and the Overview plan
 * popover. Rows come from GET /entitlements `plans[]` (values from plans.php); labels are the
 * resolver's, so no plan name lives in JS (LIC-004). The price column appears only when the
 * payload carries prices (owner approval pending). Below 783 px each row is a card.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import './plans.scss';

function extras( x ) {
	const out = [];
	const add = ( key, text ) => {
		if ( x && x[ key ] ) {
			out.push( text );
		}
	};
	add(
		'multi_provider',
		__(
			'Several AI services',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		)
	);
	add(
		'webhook_notifications',
		__( 'Webhook alerts', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
	);
	add(
		'refine_panel',
		__( 'Refine panel', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
	);
	add(
		'image_generation',
		__(
			'Image suggestions',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		)
	);
	add(
		'client_reports',
		__( 'Client reports', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
	);
	add(
		'white_label',
		__( 'White label', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
	);
	return out;
}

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
			id: 'checks',
			head: __(
				'Checks',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			cell: ( p ) => (
				<ul className="bbai-plans-table__list">
					{ checks( p.detectors ).map( ( t ) => (
						<li key={ t }>{ t }</li>
					) ) }
				</ul>
			),
		},
		{
			id: 'estimates',
			head: __(
				'Impact estimates',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			cell: ( p ) =>
				p.impact_estimates === 'full'
					? __(
							'Full',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						)
					: __(
							'Basic',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
		},
		{
			id: 'extras',
			head: __(
				'Other features',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			skipCompact: true,
			cell: ( p ) => {
				const list = extras( p.extras );
				return list.length === 0 ? (
					'\u2014'
				) : (
					<ul className="bbai-plans-table__list">
						{ list.map( ( t ) => (
							<li key={ t }>{ t }</li>
						) ) }
					</ul>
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
