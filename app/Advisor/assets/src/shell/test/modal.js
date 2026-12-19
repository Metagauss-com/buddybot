/**
 * Modal sizes (WP-QA-d12b): every modal carries a size class and a width cap.
 */
import { render, screen } from '@testing-library/react';
import fs from 'fs';
import path from 'path';
import ConfirmDialog from '../ConfirmDialog';

const SRC = path.join( __dirname, '..', '..' );
const read = ( rel ) => fs.readFileSync( path.join( SRC, rel ), 'utf8' );

describe( 'modal sizes', () => {
	it( 'a confirm dialog is small by default and medium on request', async () => {
		const { rerender } = render(
			<ConfirmDialog
				title="Sure?"
				confirmLabel="Yes"
				onConfirm={ () => {} }
				onCancel={ () => {} }
			>
				Body
			</ConfirmDialog>
		);
		const frame = await screen.findByRole(
			'dialog',
			{},
			{ timeout: 10000 }
		);
		expect( frame.className ).toContain( 'bbai-modal--small' );
		expect( frame.className ).toContain( 'bbai-modal' );
		rerender(
			<ConfirmDialog
				title="Sure?"
				size="medium"
				confirmLabel="Yes"
				onConfirm={ () => {} }
				onCancel={ () => {} }
			>
				Body
			</ConfirmDialog>
		);
		expect( ( await screen.findByRole( 'dialog' ) ).className ).toContain(
			'bbai-modal--medium'
		);
	}, 30000 );

	it( 'the other modals name a size class', () => {
		expect( read( 'screens/setup/tasks/TaskConsent.js' ) ).toContain(
			'bbai-modal bbai-modal--preview'
		);
		expect( read( 'screens/review/ShortcutDialog.js' ) ).toContain(
			'bbai-modal bbai-modal--medium'
		);
	} );

	it( 'the stylesheet caps each size and goes full width under 600 px', () => {
		const css = read( 'shell/shell.scss' );
		expect( css ).toMatch( /inline-size: min\(100% - 32px, 480px\)/ );
		expect( css ).toMatch(
			/bbai-modal--medium \{\s*inline-size: min\(100% - 32px, 640px\)/
		);
		expect( css ).toMatch(
			/bbai-modal--preview \{\s*inline-size: min\(100% - 32px, 720px\)/
		);
		expect( css ).toMatch(
			/bbai-modal--large \{\s*inline-size: min\(100% - 32px, 800px\)/
		);
		expect( css ).toMatch( /max-block-size: calc\(100vh - 64px\)/ );
		expect( css ).toMatch( /max-inline-size: 65ch/ );
		expect( css ).toMatch( /@media \(max-width: 599px\)/ );
		expect( read( 'screens/setup/setup.scss' ) ).toMatch(
			/\.bbai-preview \{[^}]*overflow-wrap: anywhere/s
		);
	} );

	it( 'every Modal in the plugin has a size class (no bare core Modal)', () => {
		const walk = ( dir ) =>
			fs.readdirSync( dir, { withFileTypes: true } ).flatMap( ( e ) => {
				const full = path.join( dir, e.name );
				if ( e.isDirectory() ) {
					return 'test' === e.name ? [] : walk( full );
				}
				return e.name.endsWith( '.js' ) ? [ full ] : [];
			} );
		const bare = walk( SRC ).filter( ( f ) => {
			const s = fs.readFileSync( f, 'utf8' );
			return /<Modal[\s>]/.test( s ) && ! /bbai-modal/.test( s );
		} );
		expect( bare ).toEqual( [] );
	} );
} );
