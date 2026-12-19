/**
 * Guard (WP-QA-d7b-2): the toast box has a real width. Core's snackbar list is `width: 100%` of
 * its container, so a shrink-to-fit fixed box showed "Nothing to delete." about 90 px wide.
 */
import fs from 'fs';
import path from 'path';

const css = fs.readFileSync(
	path.join( __dirname, '..', 'shell.scss' ),
	'utf8'
);

describe( 'toast box width', () => {
	it( 'is a fixed box with an explicit inline size, also at the folded and mobile menus', () => {
		const block = css.match( /\.bbai-toasts \{([^}]*)\}/ );
		expect( block ).toBeTruthy();
		expect( block[ 1 ] ).toMatch( /position: fixed/ );
		expect( block[ 1 ] ).toMatch( /inline-size: min\(480px/ );
		expect( css ).toMatch(
			/@media \(max-width: 960px\) \{\s*\.bbai-toasts \{[^}]*inline-size/
		);
		expect( css ).toMatch(
			/@media \(max-width: 782px\) \{\s*\.bbai-toasts \{[^}]*inline-size: calc\(100vw - 32px\)/
		);
	} );
} );
