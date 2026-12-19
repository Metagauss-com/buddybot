/**
 * Evidence section (WP-19b, WP-QA-d7b-2). REST `evidence` is `{ lines, metrics, trend }` or null
 * (older rows: `metrics` and `trend` are null, so only the lines show). `metrics` is
 * `{ impressions, clicks, position, ctr }` (numbers or null) and maps to the 2x2 tiles of the
 * review sidebar (DQ-34); `ctr` is a fraction. `trend` is null today (no daily data): the
 * sparkline is drawn only when a real series with three or more points arrives. A bare list of
 * lines (the pre-QA shape) is still read as lines.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Sparkline } from '../../shell';

function num( v ) {
	return null !== v &&
		undefined !== v &&
		'' !== v &&
		Number.isFinite( Number( v ) )
		? Number( v )
		: null;
}

/**
 * Metric tiles in a fixed order, skipping null values.
 *
 * @param {?Object} metrics { impressions, clicks, position, ctr }.
 * @return {Array<{key:string,label:string,value:string}>} Tiles.
 */
export function metricTiles( metrics ) {
	if (
		! metrics ||
		'object' !== typeof metrics ||
		Array.isArray( metrics )
	) {
		return [];
	}
	const tiles = [];
	const impressions = num( metrics.impressions );
	const clicks = num( metrics.clicks );
	const position = num( metrics.position );
	const ctr = num( metrics.ctr );
	if ( null !== impressions ) {
		tiles.push( {
			key: 'impressions',
			label: __(
				'Impressions',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			value: impressions.toLocaleString(),
		} );
	}
	if ( null !== clicks ) {
		tiles.push( {
			key: 'clicks',
			label: __(
				'Clicks',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			value: clicks.toLocaleString(),
		} );
	}
	if ( null !== position ) {
		tiles.push( {
			key: 'position',
			label: __(
				'Position',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			value: ( Math.round( position * 10 ) / 10 ).toLocaleString(),
		} );
	}
	if ( null !== ctr ) {
		tiles.push( {
			key: 'ctr',
			label: __(
				'CTR',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			value: `${ ( Math.round( ctr * 1000 ) / 10 ).toLocaleString() }%`,
		} );
	}
	return tiles;
}

export default function Evidence( { evidence } ) {
	if ( ! evidence || typeof evidence !== 'object' ) {
		return null;
	}
	const lines = Array.isArray( evidence )
		? evidence
		: [].concat( Array.isArray( evidence.lines ) ? evidence.lines : [] );
	const tiles = metricTiles( evidence.metrics );
	const trend = Array.isArray( evidence.trend )
		? evidence.trend.map( Number ).filter( Number.isFinite )
		: [];
	if ( ! lines.length && ! tiles.length ) {
		return null;
	}
	return (
		<section
			className="bbai-side__section"
			aria-labelledby="bbai-side-evidence"
		>
			<h3 id="bbai-side-evidence">
				{ __(
					'Evidence from Google',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h3>
			<p className="bbai-side__help">
				{ __(
					'These are the real numbers that triggered this idea.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			{ tiles.length > 0 && (
				<dl className="bbai-tiles">
					{ tiles.map( ( t ) => (
						<div
							key={ t.key }
							className="bbai-tiles__tile"
							data-metric={ t.key }
						>
							<dt className="bbai-tiles__label">{ t.label }</dt>
							<dd className="bbai-tiles__num">{ t.value }</dd>
						</div>
					) ) }
				</dl>
			) }
			{ lines.length > 0 && (
				<ul className="bbai-side__list bbai-side__evidence">
					{ lines.map( ( l, i ) => (
						<li key={ i }>
							{ typeof l === 'string'
								? l
								: String( ( l && l.text ) || '' ) }
						</li>
					) ) }
				</ul>
			) }
			{ trend.length > 2 && (
				<p>
					<Sparkline
						values={ trend }
						summary={ sprintf(
							/* translators: %d: number of days. */
							__(
								'Trend over the last %d days',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							trend.length
						) }
					/>
				</p>
			) }
		</section>
	);
}
