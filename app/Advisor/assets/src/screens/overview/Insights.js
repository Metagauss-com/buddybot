/**
 * Row 2 KPI cards and row 3 opportunities, Needs you and competing pages (UIX-043). Gated
 * sections (decay, cannibalisation) show the 09b S10 sentence and never rows, even when the
 * REST body carries them. A feature missing from boot counts as not included.
 */
import { useEffect } from '@wordpress/element';
import { TabPanel } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import PostLink, { postText } from '../../shell/PostLink';
import NoticeItem from '../notices/NoticeItem';
import { Sparkline } from '../../shell';
import { adminPage, deltaChip, deltaText } from './util';

/**
 * Whether boot says the plan includes a feature (missing = no).
 *
 * @param {Object} boot Boot.
 * @param {string} key  Feature key.
 * @return {boolean} Included.
 */
export function hasFeature( boot, key ) {
	return !! ( boot && boot.features && boot.features[ key ] === true );
}

/**
 * Coloured change chip (DQ-16): arrow + percent; the full sentence is screen-reader text
 * in the card, so the chip itself is hidden from assistive tech. Colour is never alone:
 * the arrow shows direction.
 *
 * @param {Object} props        Props.
 * @param {number} props.now    This window.
 * @param {number} props.before Previous window.
 * @return {Element|null} Chip.
 */
export function DeltaChip( { now, before } ) {
	const c = deltaChip( now, before );
	if ( c.pct === null ) {
		return null;
	}
	return (
		<span className={ `bbai-delta is-${ c.tone }` } aria-hidden="true">
			{ c.tone !== 'same' && (
				<svg
					width="12"
					height="12"
					viewBox="0 0 12 12"
					fill="none"
					stroke="currentColor"
					strokeWidth="1.5"
					strokeLinecap="round"
					strokeLinejoin="round"
					focusable="false"
				>
					<path
						d={
							c.up
								? 'M2 9l3.5-3.5 2 2L10 3M7 3h3v3'
								: 'M2 3l3.5 3.5 2-2L10 9M7 9h3V6'
						}
					/>
				</svg>
			) }
			{ c.pct.toLocaleString() + '%' }
		</span>
	);
}

/**
 * Weekly series cleaned to finite non-negative integers (up to 12).
 *
 * @param {*} series Array from the REST kpis.
 * @return {number[]} Values, oldest first.
 */
export function weeklyValues( series ) {
	return ( Array.isArray( series ) ? series : [] )
		.filter( ( v ) => null !== v && '' !== v )
		.map( Number )
		.filter( ( v ) => Number.isFinite( v ) && v >= 0 )
		.slice( -12 );
}

/**
 * Small weekly trend under a KPI number (DQ-15). Fewer than three points: nothing is drawn.
 * The SVG is an image whose name gives the first and the last value.
 *
 * @param {Object}   props        Props.
 * @param {number[]} props.series Weekly values, oldest first.
 * @param {string}   props.unit   Metric word (Clicks, Impressions).
 * @return {Element|null} Trend.
 */
function WeeklyTrend( { series, unit } ) {
	const values = weeklyValues( series );
	if ( values.length < 3 ) {
		return null;
	}
	return (
		<div className="bbai-kpi__trend">
			<Sparkline
				fluid
				fit
				height={ 32 }
				values={ values }
				summary={ sprintf(
					/* translators: 1: metric, 2: number of weeks, 3: first weekly value, 4: last weekly value. */
					__(
						'Weekly %1$s over the last %2$d weeks: from %3$s to %4$s.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					unit,
					values.length,
					values[ 0 ].toLocaleString(),
					values[ values.length - 1 ].toLocaleString()
				) }
			/>
			<span className="bbai-kpi__trend-label" aria-hidden="true">
				{ __(
					'weekly',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</span>
		</div>
	);
}

function Kpi( { title, now, before, unit, series } ) {
	const summary = sprintf(
		/* translators: 1: metric, 2: value now, 3: value before. */
		__(
			'%1$s: %2$s in the last 28 days, %3$s in the 28 days before.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		unit,
		( Number( now ) || 0 ).toLocaleString(),
		( Number( before ) || 0 ).toLocaleString()
	);
	return (
		<div className="bbai-card bbai-kpi">
			<h3 className="bbai-card__title">{ title }</h3>
			<p className="bbai-card__big">
				{ ( Number( now ) || 0 ).toLocaleString() }
				<DeltaChip now={ now } before={ before } />
			</p>
			<WeeklyTrend series={ series } unit={ unit } />
			<p className="screen-reader-text">
				{ summary } { deltaText( now, before ) }
			</p>
		</div>
	);
}

export function Kpis( { kpis, adminUrl } ) {
	const k = kpis || {};
	return (
		<div className="bbai-row bbai-row--kpis" data-bbai-tour="kpis">
			<Kpi
				title={ __(
					'Clicks, last 28 days',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				unit={ __(
					'Clicks',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				now={ k.clicks_w0 }
				before={ k.clicks_w1 }
				series={ k.clicks_weekly }
			/>
			<Kpi
				title={ __(
					'Impressions, last 28 days',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				unit={ __(
					'Impressions',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				now={ k.impressions_w0 }
				before={ k.impressions_w1 }
				series={ k.impressions_weekly }
			/>
			<div className="bbai-card bbai-kpi">
				<h3 className="bbai-card__title">
					{ __(
						'Changes applied, last 30 days',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</h3>
				<p className="bbai-card__big">
					{ ( Number( k.applied_30d ) || 0 ).toLocaleString() }
				</p>
				<p>
					<a
						className="bbai-quiet"
						href={ adminPage( adminUrl, {
							page: 'bbai-review',
							view: 'results',
						} ) }
					>
						{ __(
							'See results',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</a>
				</p>
			</div>
		</div>
	);
}

function PostCell( { row } ) {
	return (
		<PostLink
			title={ row.post_title }
			link={ row.edit_link }
			id={ row.post_id }
		/>
	);
}

/**
 * Title (or fallback) of the n-th post of a competing-pages row (H-21).
 *
 * @param {Object} r  Row.
 * @param {number} id Post id.
 * @param {number} n  Index.
 * @return {string} Text.
 */
function competingText( r, id, n ) {
	if ( n === 0 ) {
		return postText( r.post_title, r.edit_link, id );
	}
	if ( n === 1 ) {
		return postText( r.related_post_title, r.related_edit_link, id );
	}
	// The route names only the first two posts (H-21); others keep their id.
	return '#' + Number( id );
}

/**
 * Locale number with thousands separators (DQ-18); non-numbers show as 0.
 *
 * @param {*} v Value.
 * @return {string} Text.
 */
export function num( v ) {
	return ( Number( v ) || 0 ).toLocaleString();
}

function OppTable( { name, rows } ) {
	if ( ! rows.length ) {
		return (
			<p>
				{ __(
					'No opportunities yet. They appear after a run with enough Google data.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	}
	const strike = name === 'strike';
	return (
		<table className="widefat striped bbai-opps">
			<caption className="bbai-card__muted">
				{ strike
					? __(
							'These pages rank just below page one. A small improvement could move them up. Estimated extra clicks is a rough guess at what a page-one spot could add, not a promise.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						)
					: __(
							'These pages get fewer clicks than before. They may be out of date.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
			</caption>
			<thead>
				<tr>
					{ strike ? (
						<>
							<th scope="col">
								{ __(
									'Search phrase and page',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col" className="num">
								{ __(
									'Position',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col" className="num">
								{ __(
									'Impressions',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col" className="num">
								{ __(
									'Clicks',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col" className="num">
								{ __(
									'Estimated extra clicks',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
						</>
					) : (
						<>
							<th scope="col">
								{ __(
									'Page',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col">
								{ __(
									'Change',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
						</>
					) }
				</tr>
			</thead>
			<tbody>
				{ rows.slice( 0, 10 ).map( ( r, i ) => (
					<tr key={ `${ r.post_id }-${ i }` }>
						{ strike ? (
							<>
								<td className="bbai-opps__phrase">
									<span className="bbai-opps__query">
										{ String( r.query || '' ) }
									</span>
									<span className="bbai-opps__page">
										<PostCell row={ r } />
									</span>
								</td>
								<td className="num">{ num( r.position ) }</td>
								<td className="num">
									{ num( r.impressions ) }
								</td>
								<td className="num">{ num( r.clicks ) }</td>
								<td className="num">
									{ Number( r.potential ) > 0
										? num( r.potential )
										: '' }
								</td>
							</>
						) : (
							<>
								<td>
									<PostCell row={ r } />
								</td>
								<td>
									{ sprintf(
										/* translators: 1: clicks now, 2: clicks before. */
										__(
											'%1$s clicks, down from %2$s',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										),
										num( r.clicks_w0 ),
										num( r.clicks_w1 )
									) }
								</td>
							</>
						) }
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

export function Opportunities( { lists, locked, boot } ) {
	// The server also answers `locked` per list (H-03); either signal shows the S10 sentence.
	const decay =
		hasFeature( boot, 'detector.content_decay' ) &&
		! ( locked && locked.losing_traffic );
	const l = lists || {};
	return (
		<section className="bbai-card bbai-opportunities" data-bbai-tour="opps">
			<h2 className="bbai-card__title">
				{ __(
					'Top opportunities',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			<TabPanel
				className="bbai-opps-tabs"
				tabs={ [
					{
						name: 'strike',
						title: __(
							'Close to page one',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
					{
						name: 'decay',
						title: __(
							'Losing traffic',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
				] }
			>
				{ ( tab ) => {
					if ( tab.name === 'decay' && ! decay ) {
						return (
							<p className="bbai-gated">
								{ __(
									'Checks for pages losing traffic are part of the Plus plan.',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</p>
						);
					}
					return (
						<OppTable
							name={ tab.name }
							rows={
								( tab.name === 'strike'
									? l.close_to_page_one
									: l.losing_traffic ) || []
							}
						/>
					);
				} }
			</TabPanel>
		</section>
	);
}

export function Competing( { rows, locked, boot } ) {
	const on =
		hasFeature( boot, 'detector.cannibalisation' ) &&
		! ( locked && locked.competing_pages );
	const list = on && Array.isArray( rows ) ? rows : [];
	return (
		<section className="bbai-card bbai-competing">
			<h2 className="bbai-card__title">
				{ __(
					'Pages competing with each other',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			{ ! on && (
				<p className="bbai-gated">
					{ __(
						'Competing-page checks are part of the Pro plan.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ on && (
				<p>
					{ __(
						'When two pages target the same phrase, Google may split the clicks.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ on && ! list.length && (
				<p>
					{ __(
						'No competing pages found.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ on && list.length > 0 && (
				<>
					<p>
						{ sprintf(
							/* translators: %1$d: number of warnings. */
							_n(
								'%1$d warning',
								'%1$d warnings',
								list.length,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							list.length
						) }
					</p>
					<ul className="bbai-competing__list">
						{ list.map( ( r, i ) => (
							<li key={ i }>
								{ sprintf(
									/* translators: 1: search phrase, 2: post titles. */
									__(
										'"%1$s": posts %2$s',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									String( r.query || '' ),
									( r.post_ids || [] )
										.map( ( id, n ) =>
											competingText( r, id, n )
										)
										.join( ', ' )
								) }
							</li>
						) ) }
					</ul>
				</>
			) }
		</section>
	);
}

export function NeedsYou() {
	const list = useSelect(
		( select ) => select( STORE_NAME ).getNotices( 'needs' ),
		[]
	);
	const { fetchNotices } = useDispatch( STORE_NAME );
	useEffect( () => {
		fetchNotices( 'needs', { group: 'needs_you', per_page: 5 } );
	}, [ fetchNotices ] );
	const items = list.items.filter( ( n ) => ! n.done );
	return (
		<section className="bbai-card bbai-needs" data-bbai-tour="needs-you">
			<h2 className="bbai-card__title">
				{ __(
					'Needs you',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				{ items.length > 0 && (
					<>
						<span className="bbai-count" aria-hidden="true">
							{ items.length }
						</span>
						<span className="screen-reader-text">
							{ sprintf(
								/* translators: %d: number of open tasks. */
								_n(
									'%d task',
									'%d tasks',
									items.length,
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								items.length
							) }
						</span>
					</>
				) }
			</h2>
			<p className="bbai-card__muted bbai-card__note">
				{ __(
					"Steps only you can do. BuddyBot can't do these for you.",
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			{ list.isLoading && ! items.length && (
				<p role="status">
					{ __(
						'Loading…',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ ! list.isLoading && ! items.length && (
				<p>
					{ __(
						'Nothing needs you right now.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ items.length > 0 && (
				<ul className="bbai-notices bbai-notices--tasks">
					{ items.map( ( n ) => (
						<NoticeItem key={ n.id } notice={ n } variant="task" />
					) ) }
				</ul>
			) }
		</section>
	);
}
