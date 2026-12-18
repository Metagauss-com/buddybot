/**
 * Evidence section (WP-19b). Stored evidence today is a list of { key, text } lines (Finalize
 * stage); a `{ metrics, prev, sources_missing, trend, data_age }` object is also understood.
 * The sparkline is used only with two or more points.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Sparkline } from '../../shell';

export default function Evidence( { evidence } ) {
	if ( ! evidence || typeof evidence !== 'object' ) {
		return null;
	}
	let lines = Array.isArray( evidence ) ? evidence : [];
	if ( ! lines.length && Array.isArray( evidence.lines ) ) {
		lines = evidence.lines;
	}
	const metrics = Array.isArray( evidence.metrics ) ? evidence.metrics : [];
	const trend = Array.isArray( evidence.trend )
		? evidence.trend.map( Number ).filter( Number.isFinite )
		: [];
	const prev =
		evidence.prev && typeof evidence.prev === 'object'
			? evidence.prev
			: null;
	if (
		! lines.length &&
		! metrics.length &&
		! prev &&
		! evidence.sources_missing
	) {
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
			{ evidence.sources_missing && (
				<p>
					{ __(
						'Suggestion made without Analytics data',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ lines.length > 0 && (
				<ul className="bbai-side__list">
					{ lines.map( ( l, i ) => (
						<li key={ i }>
							{ typeof l === 'string'
								? l
								: String( ( l && l.text ) || '' ) }
						</li>
					) ) }
				</ul>
			) }
			{ metrics.length > 0 && (
				<table className="widefat striped bbai-side__table">
					<caption>
						{ __(
							'Search numbers for this post',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</caption>
					<tbody>
						{ metrics.map( ( m, i ) => (
							<tr key={ i }>
								<th scope="row">
									{ String( m.label || m.key || '' ) }
								</th>
								<td>{ String( m.value ?? '' ) }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ prev && (
				<p>
					{ sprintf(
						/* translators: 1: earlier value, 2: current value. */
						__(
							'Before: %1$s. Now: %2$s.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						String( prev.before ?? '' ),
						String( prev.after ?? '' )
					) }
				</p>
			) }
			{ trend.length > 1 && (
				<p>
					<Sparkline
						values={ trend }
						summary={ __(
							'Trend over the last 8 weeks',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					/>
				</p>
			) }
			{ evidence.data_age && (
				<p className="bbai-side__help">
					{ sprintf(
						/* translators: %s: date of the data. */
						__(
							'Data from %s',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						String( evidence.data_age )
					) }
				</p>
			) }
		</section>
	);
}
