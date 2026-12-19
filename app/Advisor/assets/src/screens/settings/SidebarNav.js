/**
 * Vertical tablist of sections (SRS 09 4.4): roving tabindex, Up/Down/Home/End move focus,
 * Enter or Space selects; each tab has a live status line linked by aria-describedby. Below
 * 782px the list sits behind a disclosure button that shows the current section.
 * WP-QA-d4 (DQ-02): a group label before the first tab of each group (hidden from assistive
 * tech and never focusable, so the tablist holds tabs only) and a line icon per tab.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import SectionIcon from './icons';
import { GROUPS } from './sections';

/**
 * Title with the filter match wrapped in <mark>.
 *
 * @param {Object} props
 * @param {string} props.text  Text.
 * @param {string} props.query Filter.
 * @return {Element} Text.
 */
export function Highlight( { text, query } ) {
	const q = String( query || '' ).trim();
	const at = q ? text.toLowerCase().indexOf( q.toLowerCase() ) : -1;
	if ( at < 0 ) {
		return text;
	}
	return (
		<>
			{ text.slice( 0, at ) }
			<mark>{ text.slice( at, at + q.length ) }</mark>
			{ text.slice( at + q.length ) }
		</>
	);
}

export default function SidebarNav( {
	sections,
	current,
	onSelect,
	statuses,
	query,
} ) {
	const refs = useRef( {} );
	const [ focusId, setFocusId ] = useState( current );
	const [ open, setOpen ] = useState( false );
	const ids = sections.map( ( s ) => s.id );
	let tabStop = ids[ 0 ];
	if ( ids.includes( focusId ) ) {
		tabStop = focusId;
	} else if ( ids.includes( current ) ) {
		tabStop = current;
	}

	useEffect( () => setFocusId( current ), [ current ] );

	const move = ( id ) => {
		setFocusId( id );
		if ( refs.current[ id ] ) {
			refs.current[ id ].focus();
		}
	};

	const onKeyDown = ( event ) => {
		const at = ids.indexOf( tabStop );
		let next = null;
		if ( event.key === 'ArrowDown' ) {
			next = ids[ ( at + 1 ) % ids.length ];
		} else if ( event.key === 'ArrowUp' ) {
			next = ids[ ( at - 1 + ids.length ) % ids.length ];
		} else if ( event.key === 'Home' ) {
			next = ids[ 0 ];
		} else if ( event.key === 'End' ) {
			next = ids[ ids.length - 1 ];
		}
		if ( next ) {
			event.preventDefault();
			move( next );
		}
	};

	const currentSection = sections.find( ( s ) => s.id === current );

	return (
		<div
			className={ `bbai-settings__nav${ open ? ' is-open' : '' }` }
			data-bbai-tour="settings-nav"
		>
			<Button
				className="bbai-settings__disclosure"
				variant="secondary"
				aria-expanded={ open }
				aria-controls="bbai-settings-tabs"
				onClick={ () => setOpen( ! open ) }
			>
				{ sprintf(
					/* translators: %s: section name. */
					__(
						'Section: %s',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					currentSection ? currentSection.title : ''
				) }
			</Button>
			<div
				id="bbai-settings-tabs"
				role="tablist"
				aria-orientation="vertical"
				aria-label={ __(
					'Settings sections',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				onKeyDown={ onKeyDown }
				tabIndex={ -1 }
				className="bbai-settings__tabs"
			>
				{ sections.map( ( s, i ) => [
					s.group &&
						GROUPS[ s.group ] &&
						( i === 0 || sections[ i - 1 ].group !== s.group ) && (
							<div
								key={ `group-${ s.group }` }
								className="bbai-settings__group"
								aria-hidden="true"
							>
								{ GROUPS[ s.group ] }
							</div>
						),
					<button
						key={ s.id }
						type="button"
						role="tab"
						id={ `bbai-tab-${ s.id }` }
						ref={ ( el ) => ( refs.current[ s.id ] = el ) }
						aria-selected={ s.id === current }
						aria-controls="bbai-settings-panel"
						aria-describedby={ `bbai-tab-${ s.id }-status` }
						tabIndex={ s.id === tabStop ? 0 : -1 }
						className={ `bbai-settings__tab${
							s.id === current ? ' is-current' : ''
						}` }
						onFocus={ () => setFocusId( s.id ) }
						onClick={ () => {
							setOpen( false );
							onSelect( s.id );
						} }
					>
						<SectionIcon name={ s.icon } />
						<span className="bbai-settings__tab-text">
							<span className="bbai-settings__tab-title">
								<Highlight text={ s.title } query={ query } />
							</span>
							<small id={ `bbai-tab-${ s.id }-status` }>
								{ statuses[ s.id ] || '' }
							</small>
						</span>
					</button>,
				] ) }
			</div>
		</div>
	);
}
