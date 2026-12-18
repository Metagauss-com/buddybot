/**
 * Inline SVG sparkline (WP-18c). The SVG is `role="img"` with a text summary as its name,
 * and the same summary is printed as text, so nothing depends on the drawing.
 *
 * @param {Object}   props         Props.
 * @param {number[]} props.values  Values, oldest first.
 * @param {string}   props.summary Text summary (required for meaning).
 * @return {Element} SVG.
 */
export default function Sparkline( { values = [], summary = '' } ) {
	const nums = values.map( ( v ) => Number( v ) || 0 );
	const max = Math.max( 1, ...nums );
	const min = Math.min( 0, ...nums );
	const w = 80;
	const h = 20;
	const step = nums.length > 1 ? w / ( nums.length - 1 ) : w;
	const span = max - min || 1;
	const points = nums
		.map(
			( v, i ) =>
				`${ Math.round( i * step * 10 ) / 10 },${
					Math.round(
						( h - 1 - ( ( v - min ) / span ) * ( h - 2 ) ) * 10
					) / 10
				}`
		)
		.join( ' ' );
	return (
		<svg
			className="bbai-sparkline"
			width={ w }
			height={ h }
			viewBox={ `0 0 ${ w } ${ h }` }
			role="img"
			aria-label={ summary }
			focusable="false"
		>
			{ nums.length > 1 && (
				<polyline
					points={ points }
					fill="none"
					stroke="currentColor"
					strokeWidth="2"
				/>
			) }
		</svg>
	);
}
