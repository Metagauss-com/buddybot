/**
 * Progress ring: SVG with role="img" and a text alternative (UIX-030); the
 * visible "n/7" in its centre is decorative (DQ-10: the heading says it in words).
 */
import { __, sprintf } from '@wordpress/i18n';

export default function ProgressRing( { done = 0, total = 7, busy = false } ) {
	const r = 34;
	const c = 2 * Math.PI * r;
	const ratio = total > 0 ? Math.min( 1, done / total ) : 0;
	const label = sprintf(
		/* translators: 1: steps done, 2: total steps. */
		__(
			'%1$d of %2$d steps done',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		done,
		total
	);
	return (
		<div className="bbai-ring">
			<svg
				role="img"
				aria-label={ busy ? undefined : label }
				aria-hidden={ busy ? 'true' : undefined }
				width="80"
				height="80"
				viewBox="0 0 80 80"
			>
				<circle
					className="bbai-ring__track"
					cx="40"
					cy="40"
					r={ r }
					fill="none"
					strokeWidth="6"
				/>
				{ ! busy && (
					<circle
						className="bbai-ring__value"
						cx="40"
						cy="40"
						r={ r }
						fill="none"
						strokeWidth="6"
						strokeDasharray={ `${ c * ratio } ${ c }` }
						transform="rotate(-90 40 40)"
					/>
				) }
			</svg>
			{ ! busy && (
				<span className="bbai-ring__text" aria-hidden="true">
					{ `${ done }/${ total }` }
				</span>
			) }
		</div>
	);
}
