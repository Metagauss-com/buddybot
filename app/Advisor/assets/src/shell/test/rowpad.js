/**
 * Guard (WP-QA-d12): every divider rule in the Settings and Setup stylesheets pads its content
 * with the shared token, and every block after a row divider starts one token below the line.
 */
import fs from 'fs';
import path from 'path';

const SRC = path.join( __dirname, '..', '..' );
const read = ( rel ) => fs.readFileSync( path.join( SRC, rel ), 'utf8' );

// Rules that draw a line and are meant to carry the row padding.
const FILES = [ 'screens/settings/settings.scss', 'screens/setup/setup.scss' ];
// Frames and bars (not row dividers): their own spacing is designed with the frame.
const FRAMES = [
	'&__nav',
	'&__panel',
	'.bbai-savebar',
	'&__actions',
	'.bbai-settings__savebar',
	'&__savebar',
];

function innerRules( css ) {
	const out = [];
	const re = /([^{};]+)\{([^{}]*)\}/g;
	let m;
	while ( ( m = re.exec( css ) ) ) {
		out.push( {
			sel: m[ 1 ].trim().split( '\n' ).pop().trim(),
			body: m[ 2 ],
		} );
	}
	return out;
}

describe( 'row padding token (WP-QA-d12)', () => {
	it( 'is defined once on the app root', () => {
		expect( read( 'shell/shell.scss' ) ).toMatch(
			/\.bbai-app \{[^}]*--bbai-row-pad-y: 16px;/
		);
	} );

	it( 'a divider rule in settings and setup pads its content with the token', () => {
		const bad = [];
		FILES.forEach( ( f ) => {
			innerRules( read( f ) ).forEach( ( { sel, body } ) => {
				const line = /border-block-(start|end): 1px solid/.test( body );
				if ( ! line || FRAMES.some( ( x ) => sel.includes( x ) ) ) {
					return;
				}
				// Top lines need padding above, bottom lines below; the token covers both.
				if (
					! /padding-block[^:]*:[^;]*var\(--bbai-row-pad-y\)/.test(
						body
					)
				) {
					bad.push( `${ f }: ${ sel }` );
				}
			} );
		} );
		expect( bad ).toEqual( [] );
	} );

	it( 'a block after a row divider starts one token below the line', () => {
		const css = read( 'screens/settings/settings.scss' );
		expect( css ).toMatch(
			/\.bbai-field--row \+ :not\(\.bbai-field--row\),\s*hr \+ \* \{\s*padding-block-start: var\(--bbai-row-pad-y\);/
		);
		expect( css ).toMatch(
			/\.bbai-field--row \{[^}]*padding-block: var\(--bbai-row-pad-y\);/s
		);
	} );
} );

describe( 'one centre line (WP-QA-d12b)', () => {
	const shell = read( 'shell/shell.scss' );

	it( 'inline control rows centre every item and take no space for a screen-reader-only help', () => {
		const at = shell.indexOf( '.bbai-inline-controls {' );
		const block = shell.slice(
			at,
			shell.indexOf( '.bbai-skeleton__line', at )
		);
		expect( block ).toMatch( /align-items: center/ );
		expect( block ).toMatch(
			/:has\(\.screen-reader-text\)[^}]*position: absolute/s
		);
		expect( read( 'screens/logs/ControlStrip.js' ) ).toContain(
			'bbai-strip__debug bbai-inline-controls'
		);
	} );

	it( 'beacon dot and rings share one centre: inset 0 with auto margins, no translate in the animation', () => {
		const at = shell.indexOf( '.bbai-beacon {' );
		const block = shell.slice( at, shell.indexOf( '@media', at ) );
		expect( block.match( /inset: 0;/g ).length ).toBeGreaterThanOrEqual(
			2
		);
		expect( block.match( /margin: auto;/g ).length ).toBeGreaterThanOrEqual(
			2
		);
		expect( block ).toMatch( /transform-origin: center/ );
		expect( block ).toMatch( /box-sizing: border-box/ );
		const frames = block.slice(
			block.indexOf( '@keyframes bbai-beacon-ping' )
		);
		expect( frames ).not.toMatch( /translate/ );
		expect( block ).not.toMatch( /translate\(-50%/ );
		expect( block ).not.toMatch( /margin: -6px/ );
	} );

	it( 'the review bar centres the pill, the meter text and the Run now button', () => {
		const css = read( 'screens/review/review.scss' );
		const at = css.indexOf( '.bbai-review-bar {' );
		expect( css.slice( at, at + 400 ) ).toMatch( /align-items: center/ );
		expect( css ).toMatch( /\.bbai-meter__bar \{\s*position: absolute/ );
	} );
} );
