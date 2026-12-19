/**
 * Inline SVG sparkline (WP-18c). The SVG is `role="img"` with a text summary as its name,
 * and the same summary is printed as text, so nothing depends on the drawing.
 *
 * @param {Object}   props         Props.
 * @param {number[]} props.values  Values, oldest first.
 * @param {string}   props.summary Text summary (required for meaning).
 * @param {boolean}  props.fluid   Fill the container width (viewBox scales, stroke stays 2 px).
 * @param {boolean}  props.fit     Scale between the series minimum and maximum instead of from 0, so a
 *                                 steady series still shows its small ups and downs (KPI tiles).
 * @param {number}   props.height  Height in px (default 20; 32 with `fluid` in the KPI tiles).
 * @return {Element} SVG.
 */
export default function Sparkline( {
	values = [],
	summary = '',
	fluid = false,
	fit = false,
	height = 20,
} ) {
	const nums = values.map( ( v ) => Number( v ) || 0 );
	const max = Math.max( 1, ...nums );
	const min = fit ? Math.min( ...nums ) : Math.min( 0, ...nums );
	const w = 80;
	const h = height;
	const step = nums.length > 1 ? w / ( nums.length - 1 ) : w;
	const span = max - min || 1;
	const pad = fit ? 2 : 1; // Room for half of the 2 px stroke at the extremes.
	const points = nums
		.map(
			( v, i ) =>
				`${ Math.round( i * step * 10 ) / 10 },${
					Math.round(
						( h - pad - ( ( v - min ) / span ) * ( h - 2 * pad ) ) *
							10
					) / 10
				}`
		)
		.join( ' ' );
	return (
		<svg
			className={ `bbai-sparkline${ fluid ? ' bbai-sparkline--fluid' : '' }` }
			width={ fluid ? '100%' : w }
			height={ h }
			viewBox={ `0 0 ${ w } ${ h }` }
			preserveAspectRatio={ fluid ? 'none' : undefined }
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
					vectorEffect={ fluid ? 'non-scaling-stroke' : undefined }
				/>
			) }
		</svg>
	);
}
