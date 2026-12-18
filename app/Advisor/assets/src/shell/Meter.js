/**
 * Usage meter (value of max) with a text label.
 *
 * @param {Object} props       Props.
 * @param {number} props.value Value.
 * @param {number} props.max   Maximum.
 * @param {string} props.label Accessible label.
 * @return {Element} Meter.
 */
export default function Meter( { value = 0, max = 100, label } ) {
	const safeMax = max > 0 ? max : 1;
	const pct = Math.max( 0, Math.min( 100, ( value / safeMax ) * 100 ) );
	return (
		<div className="bbai-meter">
			<div
				className="bbai-meter__bar"
				role="meter"
				aria-label={ label }
				aria-valuemin={ 0 }
				aria-valuemax={ safeMax }
				aria-valuenow={ value }
			>
				<span style={ { inlineSize: `${ pct }%` } } />
			</div>
			{ label && <span className="bbai-meter__label">{ label }</span> }
		</div>
	);
}
