/**
 * Empty state: heading, text and optional action.
 */
import { Icon } from '@wordpress/components';

export default function EmptyState( {
	icon = 'info-outline',
	title,
	children,
	action,
} ) {
	return (
		<div className="bbai-empty">
			<Icon icon={ icon } className="bbai-empty__icon" />
			{ title && <h2 className="bbai-empty__title">{ title }</h2> }
			{ children && <div className="bbai-empty__text">{ children }</div> }
			{ action && <div className="bbai-empty__action">{ action }</div> }
		</div>
	);
}
