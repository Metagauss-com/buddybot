/**
 * Guided tour (WP-19e, UIX-100, SRS 09 section 8). Targets are elements with
 * `data-bbai-tour="<target id>"`; each screen passes its own definition. A "Show tip" beacon
 * sits right after each present target in DOM order (inside it, first, when the target is a
 * grid cell, so the beacon never takes a grid cell of its own: WP-QA-d1); it opens a Popover with a
 * `role="dialog"` step (title, text, Step n of m, Back / Next / Done, Skip tour,
 * Don't show again, X). Focus moves in on open, stays inside, and returns to the beacon.
 */
import {
	createPortal,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { Button, CheckboxControl, Popover } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import useTour, { findTarget } from './useTour';

const FOCUSABLE =
	'a[href], button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])';

const VOID_TAGS = /^(INPUT|TEXTAREA|SELECT|IMG|BR|HR)$/;

/**
 * Puts the beacon host next to its target. A sibling of a grid item would become a grid
 * item itself and push the real columns into the next cells (WP-QA-d1 root cause), and a
 * sibling of a flex item can wrap a toolbar onto a new row, so a target whose parent is a
 * grid or flex container gets the host as its own first child, laid over its corner.
 *
 * @param {Element} el   Target.
 * @param {Element} span Host.
 */
export function placeHost( el, span ) {
	const parent = el.parentElement;
	const display =
		parent && window.getComputedStyle
			? window.getComputedStyle( parent ).display
			: '';
	if ( /grid|flex/.test( display || '' ) && ! VOID_TAGS.test( el.tagName ) ) {
		span.className += ' bbai-beacon-host--inside';
		const pos = window.getComputedStyle( el ).position;
		if ( ! pos || 'static' === pos ) {
			el.style.position = 'relative';
		}
		el.prepend( span );
		return;
	}
	el.after( span );
}

/** Below this width the open step is a bottom card instead of an anchored popover (WP-QA-d2). */
export const SHEET_QUERY = '(max-width: 599px)';

function matches( query ) {
	return !! ( window.matchMedia && window.matchMedia( query ).matches );
}

/**
 * Popover props for the open step (WP-QA-d2). Core Popover's `resize` writes the space left
 * below the target as an inline max-height (popovers were clipped to about 200 px), so it is
 * off and the dialog caps its own height. `shift` keeps the box inside the viewport, `flip`
 * moves it above the target when there is no room below, so it never covers the target.
 *
 * @param {boolean} sheet Narrow viewport: bottom card.
 * @return {Object} Props.
 */
export function popoverProps( sheet ) {
	return {
		placement: 'bottom-start',
		offset: sheet ? 0 : 8,
		flip: ! sheet,
		shift: ! sheet,
		resize: false,
		noArrow: sheet,
		className: sheet ? 'bbai-tour bbai-tour--sheet' : 'bbai-tour',
	};
}

function useSheet() {
	const [ sheet, setSheet ] = useState( () => matches( SHEET_QUERY ) );
	useEffect( () => {
		if ( ! window.matchMedia ) {
			return undefined;
		}
		const mql = window.matchMedia( SHEET_QUERY );
		const on = () => setSheet( mql.matches );
		if ( mql.addEventListener ) {
			mql.addEventListener( 'change', on );
			return () => mql.removeEventListener( 'change', on );
		}
		return undefined;
	}, [] );
	return sheet;
}

function reducedMotion() {
	return !! (
		window.matchMedia &&
		window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches
	);
}

function Beacon( { title, onOpen, beaconRef } ) {
	const label = sprintf(
		/* translators: %s: tour step title. */
		__( 'Show tip: %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		title
	);
	// WP-QA-d11 (DQ-37): a dot, not a text pill. The name is the aria-label and the tooltip;
	// the button keeps a 24 px hit area around the 12 px dot.
	return (
		<button
			type="button"
			ref={ beaconRef }
			className={ `bbai-beacon${
				reducedMotion() ? ' bbai-beacon--static' : ''
			}` }
			aria-label={ label }
			title={ label }
			onClick={ onOpen }
		>
			<span className="bbai-beacon__ring" aria-hidden="true" />
		</button>
	);
}

/**
 * @param {Object}  props
 * @param {Object}  props.def   Tour definition { id, steps, auto }.
 * @param {boolean} props.ready Page data loaded without error.
 * @return {Element} Beacons and the open step.
 */
export default function Tour( { def, ready } ) {
	const tour = useTour( def, ready );
	const { steps, index } = tour;
	const [ hosts, setHosts ] = useState( [] );
	const [ dontShow, setDontShow ] = useState( false );
	const beacons = useRef( [] );
	const dialog = useRef( null );
	const sheet = useSheet();

	// One host span right after each present target.
	useLayoutEffect( () => {
		const made = steps.map( ( s ) => {
			const el = findTarget( s.target );
			const span = document.createElement( 'span' );
			span.className = 'bbai-beacon-host';
			if ( el ) {
				placeHost( el, span );
			}
			return span;
		} );
		setHosts( made );
		return () => made.forEach( ( span ) => span.remove() );
	}, [ steps ] );

	const open = index >= 0 && steps[ index ];

	useEffect( () => {
		if ( open && dialog.current ) {
			dialog.current.focus();
		}
	}, [ open, index ] );

	const finish = ( how ) => {
		const back = beacons.current[ index ];
		tour.close( how, dontShow );
		setDontShow( false );
		window.setTimeout( () => {
			if ( back && back.isConnected ) {
				back.focus();
			}
		}, 0 );
	};

	const onKeyDown = ( event ) => {
		if ( event.key === 'Escape' ) {
			event.preventDefault();
			event.stopPropagation();
			finish( 'x' );
			return;
		}
		if ( event.key !== 'Tab' ) {
			return;
		}
		const items = [ ...dialog.current.querySelectorAll( FOCUSABLE ) ];
		const doc = dialog.current.ownerDocument;
		const head = items[ 0 ];
		const tail = items[ items.length - 1 ];
		if (
			event.shiftKey &&
			( doc.activeElement === head ||
				doc.activeElement === dialog.current )
		) {
			event.preventDefault();
			tail.focus();
		} else if ( ! event.shiftKey && doc.activeElement === tail ) {
			event.preventDefault();
			head.focus();
		}
	};

	const titleId = `bbai-tour-${ def.id }-title`;
	const textId = `bbai-tour-${ def.id }-text`;
	const last = index === steps.length - 1;

	return (
		<>
			{ steps.map(
				( s, i ) =>
					hosts[ i ] &&
					createPortal(
						<Beacon
							title={ s.title }
							beaconRef={ ( el ) =>
								( beacons.current[ i ] = el )
							}
							onOpen={ () => tour.setIndex( i ) }
						/>,
						hosts[ i ]
					)
			) }
			{ open && (
				<Popover
					anchor={ findTarget( open.target ) }
					{ ...popoverProps( sheet ) }
					focusOnMount={ false }
					onFocusOutside={ () => {} }
				>
					{ /* eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- dialog: Esc closes, Tab stays inside. */ }
					<div
						ref={ dialog }
						className="bbai-tour__dialog"
						role="dialog"
						aria-labelledby={ titleId }
						aria-describedby={ textId }
						tabIndex={ -1 }
						onKeyDown={ onKeyDown }
					>
						<div className="bbai-tour__head">
							<h2 id={ titleId } className="bbai-tour__title">
								{ open.title }
							</h2>
							<Button
								icon="no-alt"
								size="small"
								label={ __(
									'Closing hides this tour until your next visit.',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
								showTooltip
								onClick={ () => finish( 'x' ) }
							/>
						</div>
						<p id={ textId }>{ open.text }</p>
						<p className="bbai-tour__count">
							{ sprintf(
								/* translators: 1: step number, 2: number of steps. */
								__(
									'Step %1$d of %2$d',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								index + 1,
								steps.length
							) }
						</p>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								"Don't show again",
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
							checked={ dontShow }
							onChange={ setDontShow }
						/>
						<div className="bbai-tour__actions">
							<Button
								variant="link"
								onClick={ () => finish( 'skip' ) }
							>
								{ __(
									'Skip tour',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</Button>
							{ index > 0 && (
								<Button
									variant="secondary"
									onClick={ () => tour.setIndex( index - 1 ) }
								>
									{ __(
										'Back',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</Button>
							) }
							<Button
								variant="primary"
								onClick={ () =>
									last
										? finish( 'done' )
										: tour.setIndex( index + 1 )
								}
							>
								{ last
									? __(
											'Done',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										)
									: __(
											'Next',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
							</Button>
						</div>
					</div>
				</Popover>
			) }
		</>
	);
}
