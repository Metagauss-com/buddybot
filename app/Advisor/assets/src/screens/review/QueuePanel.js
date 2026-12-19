/**
 * Queue panel (WP-19a): `role="listbox"` with `aria-activedescendant`; one tab stop, Arrow
 * Up/Down, Home and End move the selection (selection follows focus), click selects.
 */
import { __ } from '@wordpress/i18n';
import { ImpactPill, StatusChip, TypeLabel } from './Chips';
import { displayTitle, queryLine } from './util';

export const optionId = ( id ) => `bbai-sug-${ id }`;

export default function QueuePanel( { items, current, onSelect, labelId } ) {
	const index = items.findIndex( ( r ) => r.id === current );
	const onKey = ( event ) => {
		let next = -1;
		switch ( event.key ) {
			case 'ArrowDown':
				next = Math.min( items.length - 1, index + 1 );
				break;
			case 'ArrowUp':
				next = Math.max( 0, index - 1 );
				break;
			case 'Home':
				next = 0;
				break;
			case 'End':
				next = items.length - 1;
				break;
			default:
				return;
		}
		event.preventDefault();
		if ( items[ next ] ) {
			onSelect( items[ next ].id );
		}
	};
	return (
		<ul
			className="bbai-queue"
			role="listbox"
			tabIndex={ 0 }
			aria-labelledby={ labelId }
			aria-activedescendant={
				index >= 0 ? optionId( items[ index ].id ) : undefined
			}
			onKeyDown={ onKey }
		>
			{ items.map( ( r ) => (
				// eslint-disable-next-line jsx-a11y/click-events-have-key-events -- keys on the listbox.
				<li
					key={ r.id }
					id={ optionId( r.id ) }
					role="option"
					aria-selected={ r.id === current }
					className={ `bbai-queue__item${ r.id === current ? ' is-current' : '' }` }
					onClick={ () => onSelect( r.id ) }
				>
					<span className="bbai-queue__pills">
						<TypeLabel type={ r.type } pill />
						<ImpactPill priority={ r.priority } />
					</span>
					<span
						className="bbai-queue__title"
						title={
							displayTitle( r.title ).cut ? r.title : undefined
						}
					>
						{ displayTitle( r.title ).text ||
							__(
								'(no title)',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
					</span>
					{ queryLine( r ) && (
						<span className="bbai-queue__query">
							{ queryLine( r ) }
						</span>
					) }
					<span className="bbai-queue__meta">
						<StatusChip
							status={ r.status }
							recheck={ !! Number( r.needs_recheck ) }
							pill
						/>
					</span>
				</li>
			) ) }
		</ul>
	);
}
