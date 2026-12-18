/**
 * Reason chips (WP-19c): toggle buttons with aria-pressed inside a labelled group.
 * `multiple` allows several; otherwise one at a time.
 */
import { Button } from '@wordpress/components';

export default function ReasonChips( {
	legend,
	legendId,
	options,
	value,
	onChange,
	multiple = false,
	help,
} ) {
	const on = ( c ) => value.includes( c );
	const toggle = ( c ) => {
		if ( multiple ) {
			onChange(
				on( c ) ? value.filter( ( v ) => v !== c ) : [ ...value, c ]
			);
		} else {
			onChange( on( c ) ? [] : [ c ] );
		}
	};
	return (
		<div className="bbai-chips" role="group" aria-labelledby={ legendId }>
			<p id={ legendId } className="bbai-chips__legend">
				{ legend }
			</p>
			<div className="bbai-chips__list">
				{ options.map( ( o ) => (
					<Button
						key={ o.code }
						variant="secondary"
						size="compact"
						className="bbai-chips__chip"
						aria-pressed={ on( o.code ) }
						onClick={ () => toggle( o.code ) }
					>
						{ o.label }
					</Button>
				) ) }
			</div>
			{ help && <p className="bbai-chips__help">{ help }</p> }
		</div>
	);
}
