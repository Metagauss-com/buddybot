/**
 * Sparkline placeholder (WP-18c draws it). Decorative: data is also given as text.
 *
 * @param {Object}   props        Props.
 * @param {number[]} props.values Values.
 * @return {Element} SVG.
 */
export default function Sparkline( { values = [] } ) {
	const max = Math.max( 1, ...values );
	const w = 80;
	const h = 20;
	const step = values.length > 1 ? w / ( values.length - 1 ) : w;
	const points = values
		.map( ( v, i ) => `${ i * step },${ h - ( v / max ) * h }` )
		.join( ' ' );
	return (
		<svg
			className="bbai-sparkline"
			width={ w }
			height={ h }
			viewBox={ `0 0 ${ w } ${ h }` }
			aria-hidden="true"
			focusable="false"
		>
			{ values.length > 1 && (
				<polyline points={ points } fill="none" stroke="currentColor" />
			) }
		</svg>
	);
}
