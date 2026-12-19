/**
 * Accent guard (WP-QA-d5): accent blues are written once, as tokens in shell.scss, so every
 * screen follows the user's admin colour scheme.
 */
const fs = require( 'fs' );
const path = require( 'path' );

const SRC = path.join( __dirname, '..', '..' );
const BANNED =
	/#(2271b1|135e96|0a4b78|3858e9|2145e6|f0f6fc|f0f6ff|c5d9ed)\b|rgba\(\s*34,\s*113,\s*177/i;

function files( dir ) {
	return fs.readdirSync( dir, { withFileTypes: true } ).flatMap( ( d ) => {
		const p = path.join( dir, d.name );
		if ( d.isDirectory() ) {
			return d.name === 'test' ? [] : files( p );
		}
		return /\.(js|scss)$/.test( d.name ) ? [ p ] : [];
	} );
}

describe( 'theme accent tokens', () => {
	it( 'no hard-coded accent blue outside the token block', () => {
		const hits = [];
		files( SRC ).forEach( ( f ) => {
			fs.readFileSync( f, 'utf8' )
				.split( '\n' )
				.forEach( ( line, i ) => {
					if (
						BANNED.test( line ) &&
						! /--bbai-accent/.test( line )
					) {
						hits.push( `${ path.relative( SRC, f ) }:${ i + 1 }` );
					}
				} );
		} );
		expect( hits ).toEqual( [] );
	} );

	it( 'tokens follow the core accent chain', () => {
		const css = fs.readFileSync(
			path.join( SRC, 'shell', 'shell.scss' ),
			'utf8'
		);
		expect( css ).toContain(
			'--bbai-accent: var(--wp-components-color-accent, var(--wp-admin-theme-color'
		);
	} );
} );
