/**
 * Filter box (SRS 09 4.4): SearchControl, `/` focuses it from anywhere outside a field, Esc
 * clears it.
 */
import { useEffect, useRef } from '@wordpress/element';
import { SearchControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Whether the event target is a text entry.
 *
 * @param {EventTarget} el Target.
 * @return {boolean} Typing.
 */
function isTyping( el ) {
	if ( ! el || ! el.tagName ) {
		return false;
	}
	const tag = el.tagName.toLowerCase();
	return (
		tag === 'input' ||
		tag === 'textarea' ||
		tag === 'select' ||
		el.isContentEditable
	);
}

export default function FilterBox( { value, onChange } ) {
	const ref = useRef();
	const live = useRef( { value, onChange } );
	live.current = { value, onChange };

	useEffect( () => {
		const onKey = ( event ) => {
			if (
				event.key === 'Escape' &&
				live.current.value &&
				ref.current &&
				ref.current.contains( event.target )
			) {
				event.stopPropagation();
				live.current.onChange( '' );
				return;
			}
			if (
				event.key === '/' &&
				! event.ctrlKey &&
				! event.metaKey &&
				! event.altKey &&
				! isTyping( event.target )
			) {
				event.preventDefault();
				const input =
					ref.current &&
					( ref.current.querySelector
						? ref.current.querySelector( 'input' )
						: null );
				if ( input ) {
					input.focus();
				}
			}
		};
		window.addEventListener( 'keydown', onKey );
		return () => window.removeEventListener( 'keydown', onKey );
	}, [] );

	return (
		<div
			className="bbai-settings__filter"
			ref={ ref }
			data-bbai-tour="settings-filter"
		>
			<SearchControl
				__nextHasNoMarginBottom
				label={ __(
					'Filter settings',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				placeholder={ __(
					'Filter settings',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				value={ value }
				onChange={ ( v ) => onChange( v || '' ) }
			/>
		</div>
	);
}
