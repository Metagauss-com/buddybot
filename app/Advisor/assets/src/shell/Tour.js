/**
 * Guided tour (WP-19e, UIX-100, SRS 09 section 8). Targets are elements with
 * `data-bbai-tour="<target id>"`; each screen passes its own definition. A "Show tip" radar
 * beacon is laid absolutely over the top end corner of each present target (WP-QA-d12: inside
 * the target, or by coordinates in the parent for tabs and void elements) so it never takes
 * layout space; it opens a Popover with a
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
 * Whether the host must live next to the target instead of inside it: tabs of a WordPress
 * tab strip (a button inside a link is invalid and the tabs are floated siblings) and void
 * elements (no children).
 *
 * @param {Element} el Target.
 * @return {boolean} True when the host is placed by coordinates in the parent.
 */
export function isTabTarget( el ) {
	const parent = el.parentElement;
	if ( ! parent ) {
		return false;
	}
	const style = window.getComputedStyle( el );
	// A scrolling or clipping target (a panel with overflow) would cut the dot in half.
	const clips =
		( style.overflowX && 'visible' !== style.overflowX ) ||
		( style.overflowY && 'visible' !== style.overflowY );
	return !! (
		el.classList.contains( 'nav-tab' ) ||
		parent.classList.contains( 'nav-tab-wrapper' ) ||
		VOID_TAGS.test( el.tagName ) ||
		clips
	);
}

/**
 * Centres a parent-hosted beacon on the target's top end corner using rectangles (host and
 * target share the parent as containing block), and flips it inside when it would leave the
 * viewport.
 *
 * @param {Element} el   Target.
 * @param {Element} span Host.
 */
export function positionTabHost( el, span ) {
	const parent = span.parentElement;
	if ( ! parent ) {
		return;
	}
	const pr = parent.getBoundingClientRect();
	const r = el.getBoundingClientRect();
	// A target that is not shown (sidebar below 1100 px) has no corner to sit on.
	span.style.display = r.width || r.height ? '' : 'none';
	const rtl = 'rtl' === document.documentElement.dir;
	const edge = rtl ? r.left : r.right;
	span.style.left = `${ edge - pr.left - 12 - parent.clientLeft }px`;
	span.style.top = `${ r.top - pr.top - 12 - parent.clientTop }px`;
	flipIfOutside( span, el );
}

/**
 * Moves a beacon that would leave the screen onto the top border, 16 px in from the end.
 *
 * @param {Element} span Host.
 * @param {Element} el   Target.
 */
export function flipIfOutside( span, el ) {
	span.classList.remove( 'bbai-beacon-host--flip' );
	const b = span.getBoundingClientRect();
	// Bound: the screen root (its edge is where the page content ends), else the viewport.
	const root =
		document.querySelector( '.bbai-wrap' ) ||
		document.getElementById( 'bbai-root' );
	const rr = root ? root.getBoundingClientRect() : null;
	const max =
		rr && rr.width
			? Math.min( rr.right, window.innerWidth )
			: window.innerWidth;
	const min = rr && rr.width ? Math.max( rr.left, 0 ) : 0;
	if ( b.width && ( b.right > max - 2 || b.left < min + 2 ) ) {
		span.classList.add( 'bbai-beacon-host--flip' );
		if ( span.classList.contains( 'bbai-beacon-host--tab' ) ) {
			const pr = span.parentElement.getBoundingClientRect();
			const r = el.getBoundingClientRect();
			// On the top border, 16 px in from the end: clear of corner-aligned text.
			const rtl = 'rtl' === document.documentElement.dir;
			const edge = rtl ? r.left + 16 : r.right - 16;
			span.style.left = `${ edge - pr.left - 12 - span.parentElement.clientLeft }px`;
		}
	}
}

/**
 * Puts the beacon host on its target without taking layout space (WP-QA-d12). The host is
 * always absolutely positioned over the target's top end corner: inside the target (first
 * child, target made `position: relative` when static), or, for tabs and void elements, in
 * the parent placed by coordinates. It is never a sibling in a row of floated, flex or grid
 * children (WP-QA-d1, the tab strip bug), so a beacon cannot move or wrap its neighbours.
 *
 * @param {Element} el   Target.
 * @param {Element} span Host.
 */
export function placeHost( el, span ) {
	const parent = el.parentElement;
	if ( isTabTarget( el ) ) {
		span.className += ' bbai-beacon-host--tab';
		const pos = window.getComputedStyle( parent ).position;
		if ( ! pos || 'static' === pos ) {
			parent.style.position = 'relative';
		}
		parent.prepend( span );
		positionTabHost( el, span );
		return;
	}
	span.className += ' bbai-beacon-host--inside';
	const pos = window.getComputedStyle( el ).position;
	if ( ! pos || 'static' === pos ) {
		el.style.position = 'relative';
	}
	el.prepend( span );
	flipIfOutside( span, el );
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
			className={ `bbai-beacon${ reducedMotion() ? ' bbai-beacon--static' : '' }` }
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
		const again = () =>
			made.forEach( ( span, i ) => {
				const el = findTarget( steps[ i ].target );
				if ( ! el ) {
					return;
				}
				if ( span.classList.contains( 'bbai-beacon-host--tab' ) ) {
					positionTabHost( el, span );
				} else {
					flipIfOutside( span, el );
				}
			} );
		window.addEventListener( 'resize', again );
		const watch = window.ResizeObserver
			? new window.ResizeObserver( again )
			: null;
		if ( watch ) {
			made.forEach( ( span, i ) => {
				const el = findTarget( steps[ i ].target );
				if ( span.parentElement ) {
					watch.observe( span.parentElement );
				}
				if ( el ) {
					watch.observe( el );
				}
			} );
		}
		return () => {
			window.removeEventListener( 'resize', again );
			if ( watch ) {
				watch.disconnect();
			}
			made.forEach( ( span ) => span.remove() );
		};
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
