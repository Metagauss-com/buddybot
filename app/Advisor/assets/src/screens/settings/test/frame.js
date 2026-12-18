import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import Settings from '../Settings';
import { Select, Text } from '../fields';
import { mockRoutes, renderWith } from '../../setup/test/helpers';
import { parseTokens, parseMoney, splitChanges } from '../util';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

const BOOT = { caps: { manage: true, review: true, secrets: true } };

const SECTIONS = [
	{
		id: 'conn',
		title: 'Connections',
		labels: [ 'Log level' ],
		status: () => '1 connected',
		Component: () => (
			<Select
				k="log_level"
				label="Log level"
				options={ [
					{ value: 'error', label: 'Errors' },
					{ value: 'warning', label: 'Warnings' },
				] }
			/>
		),
	},
	{
		id: 'budget',
		title: 'Token budget',
		labels: [ 'Ideas per run' ],
		status: () => 'about $1',
		Component: () => (
			<>
				<Text
					k="bbai_max_candidates"
					label="Ideas per run"
					toValue={ ( v ) => ( /^\d+$/.test( v ) ? Number( v ) : v ) }
				/>
				<Text k="disclosure_text" label="Note" />
			</>
		),
	},
	{
		id: 'tours',
		title: 'Onboarding tours',
		status: () => '0 completed',
		Component: () => <p>Tours body</p>,
	},
];

function routes( extra = {} ) {
	return mockRoutes( {
		'GET /settings': {
			log_level: 'warning',
			bbai_max_candidates: 25,
			disclosure_text: '',
		},
		'GET /ui-state': { v: 1 },
		'PUT /ui-state': ( o ) => ( { v: 1, ...o.data } ),
		'GET /notifications/prefs': {},
		...extra,
	} );
}

async function mount( boot = BOOT ) {
	const r = renderWith( () => <Settings sections={ SECTIONS } />, boot );
	await act( async () => {} );
	await act( async () => {} );
	return r;
}

function setUrl( search ) {
	window.history.replaceState( null, '', '/wp-admin/admin.php' + search );
}

describe( 'settings frame', () => {
	beforeEach( () => setUrl( '?page=bbai-settings' ) );

	it( 'opens the section named in the URL; unknown falls back to conn', async () => {
		routes();
		setUrl( '?page=bbai-settings&section=budget' );
		let r = await mount();
		expect(
			screen
				.getByRole( 'tab', { name: /Token budget/ } )
				.getAttribute( 'aria-selected' )
		).toBe( 'true' );
		r.unmount();
		setUrl( '?page=bbai-settings&section=bogus' );
		r = await mount();
		expect(
			screen
				.getByRole( 'tab', { name: /Connections/ } )
				.getAttribute( 'aria-selected' )
		).toBe( 'true' );
		r.unmount();
	} );

	it( 'roving tabindex: one tab stop, arrows move focus, Enter selects', async () => {
		routes();
		await mount();
		const tabs = screen.getAllByRole( 'tab' );
		expect( tabs.map( ( t ) => t.tabIndex ) ).toEqual( [ 0, -1, -1 ] );
		tabs[ 0 ].focus();
		fireEvent.keyDown( tabs[ 0 ], { key: 'ArrowDown' } );
		expect( document.activeElement ).toBe( tabs[ 1 ] );
		fireEvent.keyDown( tabs[ 1 ], { key: 'ArrowUp' } );
		expect( document.activeElement ).toBe( tabs[ 0 ] );
		fireEvent.keyDown( tabs[ 0 ], { key: 'End' } );
		expect( document.activeElement ).toBe( tabs[ 2 ] );
		await act( async () => fireEvent.click( tabs[ 2 ] ) );
		expect( tabs[ 2 ].getAttribute( 'aria-selected' ) ).toBe( 'true' );
		expect( screen.getByText( 'Tours body' ) ).toBeTruthy();
		expect( window.location.search ).toContain( 'section=tours' );
		expect( tabs[ 2 ].getAttribute( 'aria-describedby' ) ).toBe(
			'bbai-tab-tours-status'
		);
	} );

	it( 'saves only the changed keys of the section', async () => {
		const calls = routes( {
			'POST /settings': ( o ) => ( {
				log_level: 'warning',
				bbai_max_candidates: o.data.bbai_max_candidates,
				disclosure_text: '',
			} ),
		} );
		setUrl( '?page=bbai-settings&section=budget' );
		await mount();
		const input = await screen.findByLabelText( 'Ideas per run' );
		await waitFor( () => expect( input.value ).toBe( '25' ) );
		const save = screen.getByRole( 'button', { name: 'Save changes' } );
		expect( save.disabled ).toBe( true );
		expect( screen.getByText( 'All changes saved' ) ).toBeTruthy();
		fireEvent.change( input, { target: { value: '12' } } );
		expect( screen.getByText( 'You have unsaved changes' ) ).toBeTruthy();
		expect( save.disabled ).toBe( false );
		await act( async () => fireEvent.click( save ) );
		const posted = calls.filter(
			( c ) => c.method === 'POST' && c.route === '/settings'
		);
		expect( posted ).toHaveLength( 1 );
		expect( posted[ 0 ].data ).toEqual( { bbai_max_candidates: 12 } );
		await screen.findByText( 'All changes saved' );
	} );

	it( 'Ctrl+S saves; a 400 shows the error under the field and focuses it', async () => {
		routes( {
			'POST /settings': {
				reject: {
					code: 'bbai_invalid_param',
					message: 'This value is not allowed.',
					data: { status: 400, field: 'bbai_max_candidates' },
				},
			},
		} );
		setUrl( '?page=bbai-settings&section=budget' );
		const r = await mount();
		const input = await screen.findByLabelText( 'Ideas per run' );
		await waitFor( () => expect( input.value ).toBe( '25' ) );
		fireEvent.change( input, { target: { value: '99' } } );
		await act( async () =>
			fireEvent.keyDown( window, { key: 's', ctrlKey: true } )
		);
		await screen.findByText( 'This value is not allowed.' );
		expect( input.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		await waitFor( () => expect( document.activeElement ).toBe( input ) );
		expect( await axe( r.container ) ).toHaveNoViolations();
	} );

	it( 'dirty guard: beforeunload and leave confirm on section change', async () => {
		routes();
		setUrl( '?page=bbai-settings&section=budget' );
		await mount();
		const input = await screen.findByLabelText( 'Ideas per run' );
		await waitFor( () => expect( input.value ).toBe( '25' ) );
		fireEvent.change( input, { target: { value: '3' } } );
		const ev = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( ev );
		expect( ev.defaultPrevented ).toBe( true );
		fireEvent.click( screen.getByRole( 'tab', { name: /Connections/ } ) );
		expect(
			await screen.findByText( 'Leave without saving?' )
		).toBeTruthy();
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect(
			screen
				.getByRole( 'tab', { name: /Token budget/ } )
				.getAttribute( 'aria-selected' )
		).toBe( 'true' );
		fireEvent.click( screen.getByRole( 'tab', { name: /Connections/ } ) );
		const leave = await screen.findByRole( 'button', { name: 'Leave' } );
		await act( async () => fireEvent.click( leave ) );
		expect(
			screen
				.getByRole( 'tab', { name: /Connections/ } )
				.getAttribute( 'aria-selected' )
		).toBe( 'true' );
		const after = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( after );
		expect( after.defaultPrevented ).toBe( false );
	} );

	it( 'filter: / focuses, labels match, highlight, empty state, Esc clears', async () => {
		routes();
		const r = await mount();
		fireEvent.keyDown( document.body, { key: '/' } );
		const box = screen.getByRole( 'searchbox', {
			name: 'Filter settings',
		} );
		expect( document.activeElement ).toBe( box );
		fireEvent.change( box, { target: { value: 'per run' } } );
		expect( screen.getAllByRole( 'tab' ) ).toHaveLength( 1 );
		fireEvent.change( box, { target: { value: 'budg' } } );
		expect(
			screen.getByRole( 'tab' ).querySelector( 'mark' ).textContent
		).toBe( 'budg' );
		fireEvent.change( box, { target: { value: 'zzz' } } );
		expect( screen.getByText( 'No settings match "zzz".' ) ).toBeTruthy();
		expect( screen.queryAllByRole( 'tab' ) ).toHaveLength( 0 );
		expect( await axe( r.container ) ).toHaveNoViolations();
		fireEvent.keyDown( box, { key: 'Escape' } );
		expect( screen.getAllByRole( 'tab' ) ).toHaveLength( 3 );
	} );

	it( 'restores the last section from /ui-state when the URL has none', async () => {
		const calls = routes( {
			'GET /ui-state': { v: 1, settings: { last_section: 'tours' } },
		} );
		await mount();
		await screen.findByText( 'Tours body' );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'tab', { name: /Connections/ } )
			)
		);
		await waitFor( () =>
			expect(
				calls.some(
					( c ) =>
						c.method === 'PUT' &&
						c.route === '/ui-state' &&
						c.data.settings.last_section === 'conn'
				)
			).toBe( true )
		);
	} );

	it( 'is accessible clean and dirty; 782px disclosure names the section', async () => {
		routes();
		const r = await mount();
		const toggle = screen.getByRole( 'button', {
			name: 'Section: Connections',
		} );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		fireEvent.click( toggle );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( await axe( r.container ) ).toHaveNoViolations();
		expect(
			screen.getByRole( 'region', { name: 'Save changes' } )
		).toBeTruthy();
	} );
} );

describe( 'settings util', () => {
	it( 'parses tokens with k/M and separators, money in dollars', () => {
		expect( parseTokens( '1,500,000' ) ).toBe( 1500000 );
		expect( parseTokens( '1.5M' ) ).toBe( 1500000 );
		expect( parseTokens( '412k' ) ).toBe( 412000 );
		expect( parseTokens( 'abc' ) ).toBeNull();
		expect( parseMoney( '12.50' ) ).toBe( 12500000 );
		expect( parseMoney( '-1' ) ).toBeNull();
	} );

	it( 'routes draft keys to their stores', () => {
		const out = splitChanges(
			{
				a: 1,
				'prefs.digest': 'off',
				'voice.summary': 'x',
				'ui.quality': 'economy',
			},
			[ 'a', 'prefs.digest', 'voice.summary', 'ui.quality' ]
		);
		expect( out ).toEqual( {
			settings: { a: 1 },
			prefs: { digest: 'off' },
			voice: { summary: 'x' },
			ui: { quality: 'economy' },
		} );
	} );
} );
