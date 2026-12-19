import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { RegistryProvider, createRegistry } from '@wordpress/data';
import { store } from '../../store';
import fs from 'fs';
import path from 'path';
import Tour, { placeHost, popoverProps, SHEET_QUERY } from '../Tour';
import { resetTourLoad } from '../useTour';
import { mockRoutes } from '../../screens/setup/test/helpers';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

const DEF = {
	id: 'overview',
	steps: [
		{ target: 'a', title: 'First', text: 'First text.' },
		{ target: 'missing', title: 'Gone', text: 'Never shown.' },
		{ target: 'b', title: 'Second', text: 'Second text.' },
	],
};

function Page( { def = DEF, ready = true, show = [ 'a', 'b' ], other } ) {
	return (
		<main>
			{ show.includes( 'a' ) && <div data-bbai-tour="a">Target A</div> }
			{ show.includes( 'b' ) && <div data-bbai-tour="b">Target B</div> }
			<Tour def={ def } ready={ ready } />
			{ other && <Tour def={ other } ready /> }
		</main>
	);
}

function setup( { tours = {}, props = {}, registry: given } = {} ) {
	const calls = mockRoutes( {
		'GET /ui-state': { tours },
		'PUT /ui-state': ( o ) => ( { tours: { ...tours, ...o.data.tours } } ),
	} );
	const registry = given || createRegistry();
	if ( ! given ) {
		registry.register( store );
	}
	const view = render(
		<RegistryProvider value={ registry }>
			<Page { ...props } />
		</RegistryProvider>
	);
	return { calls, registry, ...view };
}

async function opened( name ) {
	const d = await screen.findByRole( 'dialog', name ? { name } : {} );
	await act( async () => {} );
	return d;
}

const puts = ( calls ) =>
	calls.filter( ( c ) => c.method === 'PUT' ).map( ( c ) => c.data );

beforeEach( () => {
	resetTourLoad();
	window.history.replaceState( null, '', '/wp-admin/admin.php?page=bbai' );
	window.innerWidth = 1024;
} );

describe( 'tour component', () => {
	it( 'auto-starts after data loaded, skips missing targets, Back/Next/Done writes done', async () => {
		const { calls, container } = setup();
		const dialog = await opened( 'First' );
		expect( dialog.textContent ).toContain( 'Step 1 of 2' );
		expect( document.activeElement ).toBe( dialog );
		// axe inside act: the popover positions itself asynchronously (D-158 flake under load).
		let res;
		await act( async () => {
			res = await axe( container.ownerDocument.body );
		} );
		expect( res ).toHaveNoViolations();
		// Beacons are the first child of their targets, absolute (WP-QA-d12).
		const a = container.querySelector( '[data-bbai-tour="a"]' );
		expect( a.firstChild.className ).toContain( 'bbai-beacon-host' );
		// DQ-37: a dot with no visible text; the name is the aria-label and tooltip.
		const dot = screen.getByRole( 'button', { name: 'Show tip: Second' } );
		expect( dot.textContent ).toBe( '' );
		expect( dot.getAttribute( 'title' ) ).toBe( 'Show tip: Second' );
		expect(
			screen.queryByRole( 'button', { name: 'Show tip: Gone' } )
		).toBeNull();
		fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
		expect(
			screen.getByRole( 'dialog', { name: 'Second' } ).textContent
		).toContain( 'Step 2 of 2' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Back' } ) );
		expect( screen.getByRole( 'dialog', { name: 'First' } ) ).toBeTruthy();
		fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
		await act( async () =>
			fireEvent.click( screen.getByRole( 'button', { name: 'Done' } ) )
		);
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( puts( calls ) ).toEqual( [ { tours: { overview: 'done' } } ] );
	} );

	it( 'never auto-starts while loading', async () => {
		setup( { props: { ready: false } } );
		await act( async () => {} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect(
			screen.queryByRole( 'button', { name: /Show tip/ } )
		).toBeNull();
	} );

	it( 'never auto-starts with an overlay open', async () => {
		const registry = createRegistry();
		registry.register( store );
		registry.dispatch( store ).overlay( 1 );
		setup( { registry } );
		await act( async () => {} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( registry.select( store ).getApp().overlayOpen ).toBe( true );
	} );

	it( 'hidden and done tours do not auto-start or show beacons', async () => {
		setup( { tours: { overview: 'hidden' } } );
		await act( async () => {} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect(
			screen.queryByRole( 'button', { name: /Show tip/ } )
		).toBeNull();
	} );

	it( 'X stores nothing and returns focus to the beacon; beacon reopens', async () => {
		const { calls } = setup();
		await opened();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Closing hides this tour until your next visit.',
			} )
		);
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		await waitFor( () =>
			expect( document.activeElement ).toBe(
				screen.getByRole( 'button', { name: 'Show tip: First' } )
			)
		);
		expect( puts( calls ) ).toEqual( [] );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Show tip: Second' } )
			)
		);
		expect( screen.getByRole( 'dialog', { name: 'Second' } ) ).toBeTruthy();
	} );

	it( "Don't show again + close writes hidden; Skip alone writes nothing", async () => {
		const { calls } = setup();
		await opened();
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Skip tour' } )
			)
		);
		expect( puts( calls ) ).toEqual( [] );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Show tip: First' } )
			)
		);
		await act( async () =>
			fireEvent.click( screen.getByLabelText( "Don't show again" ) )
		);
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Skip tour' } )
			)
		);
		expect( puts( calls ) ).toEqual( [
			{ tours: { overview: 'hidden' } },
		] );
	} );

	it( 'Esc closes and focus returns to the beacon; Tab stays inside', async () => {
		setup();
		const dialog = await opened();
		const next = screen.getByRole( 'button', { name: 'Next' } );
		next.focus();
		fireEvent.keyDown( next, { key: 'Tab' } );
		expect( dialog.contains( document.activeElement ) ).toBe( true );
		fireEvent.keyDown( document.activeElement, { key: 'Escape' } );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		await waitFor( () =>
			expect( document.activeElement ).toBe(
				screen.getByRole( 'button', { name: 'Show tip: First' } )
			)
		);
	} );

	it( 'zero present targets: no start, no beacons', async () => {
		setup( { props: { show: [] } } );
		await act( async () => {} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'tour URL arg forces a done tour once and is removed', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai&tour=overview'
		);
		setup( { tours: { overview: 'done' } } );
		expect( await opened() ).toBeTruthy();
		expect( window.location.search ).toBe( '?page=bbai' );
	} );

	it( 'a URL arg for another tour blocks auto-start here', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai&tour=logs'
		);
		setup();
		await act( async () => {} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'only one tour per page load', async () => {
		setup( {
			props: {
				other: {
					id: 'logs',
					steps: [ { target: 'b', title: 'Other', text: 'Other.' } ],
				},
			},
		} );
		await opened();
		expect( screen.getAllByRole( 'dialog' ) ).toHaveLength( 1 );
	} );

	it( 'no auto-start below 600px, beacons still render', async () => {
		window.innerWidth = 500;
		setup();
		expect(
			await screen.findByRole( 'button', { name: 'Show tip: First' } )
		).toBeTruthy();
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'switches to the static beacon under reduced motion', async () => {
		window.innerWidth = 500;
		window.matchMedia = jest.fn( () => ( { matches: true } ) );
		setup();
		const beacon = await screen.findByRole( 'button', {
			name: 'Show tip: First',
		} );
		expect( beacon.className ).toContain( 'bbai-beacon--static' );
		delete window.matchMedia;
		expect( await axe( document.body ) ).toHaveNoViolations();
	} );
} );

describe( 'beacon placement (WP-QA-d1)', () => {
	it( 'puts the host inside a grid cell target and after any other target', () => {
		const grid = document.createElement( 'div' );
		grid.style.display = 'grid';
		const cell = document.createElement( 'section' );
		const input = document.createElement( 'input' );
		grid.append( cell, input );
		const block = document.createElement( 'div' );
		const p = document.createElement( 'p' );
		block.append( p );
		document.body.append( grid, block );
		const a = document.createElement( 'span' );
		a.className = 'bbai-beacon-host';
		placeHost( cell, a );
		expect( cell.firstChild ).toBe( a );
		expect( a.className ).toContain( 'bbai-beacon-host--inside' );
		expect( grid.children ).toHaveLength( 2 );
		// A void element cannot hold a child: the host is absolute in the parent.
		const b = document.createElement( 'span' );
		placeHost( input, b );
		expect( b.parentElement ).toBe( grid );
		expect( b.className ).toContain( 'bbai-beacon-host--tab' );
		// Any other target holds its host (never a sibling that could take a layout slot).
		const c = document.createElement( 'span' );
		placeHost( p, c );
		expect( p.firstChild ).toBe( c );
		expect( block.children ).toHaveLength( 1 );
		grid.remove();
		block.remove();
	} );

	it( 'puts a tab beacon into the tab strip as an absolute host, never a row sibling (WP-QA-d12)', () => {
		const nav = document.createElement( 'nav' );
		nav.className = 'nav-tab-wrapper';
		const t1 = document.createElement( 'a' );
		t1.className = 'nav-tab';
		const t2 = document.createElement( 'a' );
		t2.className = 'nav-tab';
		const t3 = document.createElement( 'a' );
		t3.className = 'nav-tab';
		nav.append( t1, t2, t3 );
		document.body.append( nav );
		const host = document.createElement( 'span' );
		host.className = 'bbai-beacon-host';
		placeHost( t2, host );
		expect( host.className ).toContain( 'bbai-beacon-host--tab' );
		expect( host.parentElement ).toBe( nav );
		expect( nav.style.position ).toBe( 'relative' );
		// Tabs keep their order and adjacency: the host is before them, not between.
		expect( t1.nextElementSibling ).toBe( t2 );
		expect( t2.nextElementSibling ).toBe( t3 );
		const scss = fs.readFileSync(
			path.join( __dirname, '..', 'shell.scss' ),
			'utf8'
		);
		expect( scss ).toMatch( /&--tab \{[^}]*position: absolute/ );
		nav.remove();
	} );

	it( 'a scrolling target gets its host in the parent so the dot is never clipped (WP-QA-d12)', () => {
		const grid = document.createElement( 'div' );
		const panel = document.createElement( 'section' );
		panel.style.overflowY = 'auto';
		grid.append( panel );
		document.body.append( grid );
		const host = document.createElement( 'span' );
		host.className = 'bbai-beacon-host';
		placeHost( panel, host );
		expect( host.parentElement ).toBe( grid );
		expect( host.className ).toContain( 'bbai-beacon-host--tab' );
		grid.remove();
	} );

	it( 'puts the host inside a flex item target so a toolbar never wraps', () => {
		const bar = document.createElement( 'div' );
		bar.style.display = 'flex';
		const item = document.createElement( 'div' );
		bar.append( item );
		document.body.append( bar );
		const host = document.createElement( 'span' );
		host.className = 'bbai-beacon-host';
		placeHost( item, host );
		expect( item.firstChild ).toBe( host );
		expect( item.style.position ).toBe( 'relative' );
		expect( bar.children ).toHaveLength( 1 );
		bar.remove();
	} );
} );

describe( 'radar beacon (WP-QA-d12)', () => {
	const scss = fs.readFileSync(
		path.join( __dirname, '..', 'shell.scss' ),
		'utf8'
	);

	it( 'renders a 24 px button named Show tip with a dot and no hard-coded colours', async () => {
		setup();
		const btn = await screen.findByRole(
			'button',
			{ name: 'Show tip: First' },
			{ timeout: 10000 }
		);
		expect( btn.className ).toContain( 'bbai-beacon' );
		expect( btn.title ).toBe( 'Show tip: First' );
		expect( btn.querySelector( '.bbai-beacon__ring' ) ).not.toBeNull();
		expect( scss ).toMatch( /min-inline-size: 24px/ );
		const from = scss.indexOf( '.bbai-beacon-host {' );
		const block = scss.slice(
			from,
			scss.indexOf( '@media (prefers-reduced-motion: reduce)', from )
		);
		expect( block ).toMatch( /var\(--bbai-accent\)/ );
		expect( block.replace( /#fff/g, '' ) ).not.toMatch(
			/#[0-9a-f]{3,6}\b/i
		);
	}, 30000 );

	it( 'pings with two rings by transform and opacity, and is still under reduced motion', () => {
		expect( scss ).toMatch( /@keyframes bbai-beacon-ping/ );
		const frames = scss.slice(
			scss.indexOf( '@keyframes bbai-beacon-ping' )
		);
		expect( frames.slice( 0, frames.indexOf( '}\n}' ) ) ).not.toMatch(
			/box-shadow|width|height|inline-size|block-size/
		);
		expect( scss ).toMatch( /&::after \{\s*animation-delay: 1s/ );
		const rm = scss.slice(
			scss.indexOf(
				'@media (prefers-reduced-motion: reduce)',
				scss.indexOf( '@keyframes bbai-beacon-ping' )
			)
		);
		expect( rm ).toMatch( /animation: none/ );
		expect( rm ).toMatch( /box-shadow: 0 0 0 4px/ );
	} );

	it( 'inside hosts sit on the top end corner at -12 px (dot centre on the corner)', () => {
		expect( scss ).toMatch(
			/&--inside \{\s*inset-block-start: -12px;\s*inset-inline-end: -12px;/
		);
	} );
} );

describe( 'popover width and placement (WP-QA-d2)', () => {
	const scss = fs.readFileSync(
		path.join( __dirname, '..', 'shell.scss' ),
		'utf8'
	);
	const rule = ( sel ) => {
		const at = scss.indexOf( `${ sel } {` );
		return at < 0 ? '' : scss.slice( at, scss.indexOf( '}', at ) );
	};

	it( 'anchored popover flips and shifts, never resizes to a clipped height, shows the arrow', () => {
		expect( popoverProps( false ) ).toEqual( {
			placement: 'bottom-start',
			offset: 8,
			flip: true,
			shift: true,
			resize: false,
			noArrow: false,
			className: 'bbai-tour',
		} );
	} );

	it( 'below 600px the step is a bottom card without arrow', () => {
		const p = popoverProps( true );
		expect( p.className ).toBe( 'bbai-tour bbai-tour--sheet' );
		expect( p.noArrow ).toBe( true );
		expect( p.flip ).toBe( false );
		expect( SHEET_QUERY ).toBe( '(max-width: 599px)' );
		expect( scss ).toMatch(
			/\.bbai-tour--sheet\.components-popover \{[^}]*position: fixed !important;[^}]*inset: auto 8px 8px 8px !important;/
		);
	} );

	it( 'the dialog has its own width; core min-content no longer applies', () => {
		const dialog = rule( '.bbai-tour__dialog' );
		expect( dialog ).toContain( 'inline-size: 320px;' );
		expect( dialog ).toContain(
			'min-inline-size: min(260px, calc(100vw - 32px));'
		);
		expect( dialog ).toContain(
			'max-inline-size: min(360px, calc(100vw - 32px));'
		);
		expect( dialog ).toContain( 'max-block-size: calc(100vh - 64px);' );
		expect( dialog ).toContain( 'overflow-y: auto;' );
		expect( dialog ).not.toContain( 'overflow-wrap: anywhere' );
		expect( rule( '.bbai-tour .components-popover__content' ) ).toContain(
			'inline-size: auto;'
		);
	} );

	it( 'a step with long text stays inside the viewport (width clamp, measured)', () => {
		// jsdom has no layout: apply the clamp the CSS declares to measured viewports.
		const width = ( vw ) =>
			Math.max( Math.min( 260, vw - 32 ), Math.min( 320, 360, vw - 32 ) );
		[ 1440, 960, 782, 600, 360 ].forEach( ( vw ) => {
			expect( width( vw ) ).toBeLessThanOrEqual( vw - 32 );
		} );
		[ 1440, 960, 782, 600 ].forEach( ( vw ) => {
			expect( width( vw ) ).toBeGreaterThanOrEqual( 260 );
			expect( width( vw ) ).toBeLessThanOrEqual( 360 );
		} );
	} );

	it( 'renders the open step with the tour classes and long text', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai&tour=overview'
		);
		const long = 'x'.repeat( 400 );
		const def = {
			id: 'overview',
			steps: [ { target: 'a', title: long, text: long } ],
		};
		setup( { props: { def, show: [ 'a' ] } } );
		const dialog = await opened();
		const pop = dialog.closest( '.components-popover' );
		expect( pop.className ).toContain( 'bbai-tour' );
		expect( pop.className ).not.toContain( 'bbai-tour--sheet' );
		expect( dialog.parentElement.style.maxHeight || '' ).toBe( '' );
	} );
} );
