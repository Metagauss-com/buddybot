import apiFetch from '@wordpress/api-fetch';
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import Setup from '../Screen';
import { mockRoutes, onboarding, renderWith } from './helpers';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

const open = ( n ) =>
	window.history.replaceState(
		null,
		'',
		`/wp-admin/admin.php?page=bbai#task-${ n }`
	);

const CONNECTIONS = {
	ai: [
		{
			provider: 'anthropic',
			configured: false,
			source: 'missing',
			last4: '',
			active: false,
		},
		{
			provider: 'openai',
			configured: false,
			source: 'missing',
			last4: '',
			active: false,
		},
		{
			provider: 'wp_client',
			configured: false,
			source: 'WordPress',
			active: false,
			enabled: false,
		},
	],
	google: [
		{ method: 'sitekit', status: 'not_configured', active: [] },
		{ method: 'service_account', status: 'not_configured', active: [] },
		{ method: 'csv', status: 'not_configured', active: [] },
	],
};

const LEVELS = {
	posts: 40,
	levels: {
		economy: {
			low_micros: 100000,
			expected_micros: 200000,
			max_micros: 300000,
		},
		balanced: {
			low_micros: 400000,
			expected_micros: 800000,
			max_micros: 1200000,
		},
		premium: {
			low_micros: 1000000,
			expected_micros: 2000000,
			max_micros: 3000000,
		},
	},
	ai_calls: 0,
};

beforeEach( () => apiFetch.mockReset() );

describe( 'task 1: consent', () => {
	it( 'no non-bbai request before consent; saving consent unlocks tasks 2-5', async () => {
		open( 1 );
		let consented = false;
		const calls = mockRoutes( {
			'GET /onboarding': () => onboarding( { consent: consented } ),
			'POST /consent': () => {
				consented = true;
				return { granted: true };
			},
		} );
		const { container } = renderWith( Setup );
		const box = await screen.findByRole( 'checkbox' );
		expect(
			screen.getByText( /Only published, public posts are analysed/ )
		).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
		const save = screen.getByRole( 'button', {
			name: 'Save and continue',
		} );
		expect( save.disabled ).toBe( true );
		fireEvent.click( box );
		await act( async () => {
			fireEvent.click( save );
		} );
		await screen.findByText( '1 of 7 steps done' );
		const consent = calls.find( ( c ) => c.route === '/consent' );
		expect( consent.data ).toMatchObject( {
			version: 1,
			granted: true,
			payload_level: 'excerpts',
		} );
		calls.forEach( ( c ) =>
			expect( c.path.startsWith( '/bbai/v1/' ) ).toBe( true )
		);
		expect( screen.getByText( 'Step 1 saved' ) ).toBeTruthy();
		const google = screen.getByRole( 'button', {
			name: /^2\s*Connect Google/,
		} );
		expect( google.getAttribute( 'aria-describedby' ) ).toBeNull();
		const finish = screen.getByRole( 'button', { name: /Finish/ } );
		expect( finish.getAttribute( 'aria-describedby' ) ).toBeTruthy();
	} );

	it( 'preview modal opens, shows the server sample, Esc closes and focus returns', async () => {
		open( 1 );
		mockRoutes( {
			'GET /onboarding': onboarding(),
			'GET /consent/preview': {
				sample: true,
				post_id: 5,
				payload: {
					title: 'Hello',
					url: 'https://example.test/hello',
					excerpt: 'Text',
					metrics: { clicks: 1 },
				},
				external_request: false,
			},
		} );
		const { baseElement } = renderWith( Setup );
		const btn = await screen.findByRole( 'button', {
			name: 'See exactly what is sent',
		} );
		btn.focus();
		fireEvent.click( btn );
		const dialog = await screen.findByRole( 'dialog' );
		await screen.findByText( /"title": "Hello"/ );
		expect( await axe( baseElement ) ).toHaveNoViolations();
		fireEvent.keyDown( dialog, { key: 'Escape', code: 'Escape' } );
		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).toBeNull()
		);
		await waitFor( () => expect( document.activeElement ).toBe( btn ) );
	} );

	it( 'save error shows catalogue text with Retry', async () => {
		open( 1 );
		mockRoutes( {
			'GET /onboarding': onboarding(),
			'POST /consent': {
				reject: {
					code: 'bbai_rate_limited',
					message: 'Too many tries. Wait a minute.',
					data: { status: 429 },
				},
			},
		} );
		renderWith( Setup );
		fireEvent.click( await screen.findByRole( 'checkbox' ) );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save and continue' } )
			);
		} );
		expect(
			await screen.findByText( 'Too many tries. Wait a minute.' )
		).toBeTruthy();
		expect( screen.getByRole( 'button', { name: 'Retry' } ) ).toBeTruthy();
	} );
} );

describe( 'task 2: Google', () => {
	it( 'shows methods in order, hides Sign in with Google, Site Kit test then property save', async () => {
		open( 2 );
		let connected = false;
		const calls = mockRoutes( {
			'GET /onboarding': () =>
				onboarding( { consent: true, google: connected } ),
			'GET /connections': CONNECTIONS,
			'POST /connections/google/detect': {
				site_kit: { installed: true, active: true, connected: true },
			},
			'POST /connections/google/test': {
				ok: true,
				checks: [],
				properties: [
					{ family: 'gsc', id: 'sc-domain:example.test' },
					{ family: 'ga4', id: '123' },
				],
			},
			'POST /connections/google/property': () => {
				connected = true;
				return {};
			},
		} );
		const { container } = renderWith( Setup );
		const radios = await screen.findAllByRole( 'radio' );
		expect( radios.map( ( r ) => r.value ) ).toEqual( [
			'sitekit',
			'service_account',
			'csv',
		] );
		expect( screen.queryByText( 'Sign in with Google' ) ).toBeNull();
		await act( async () => {
			fireEvent.click(
				await screen.findByRole( 'button', {
					name: 'Use this connection',
				} )
			);
		} );
		expect(
			await screen.findByLabelText( 'Search Console property' )
		).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save and continue' } )
			);
		} );
		await screen.findByText( 'Step 2 saved' );
		const prop = calls.find(
			( c ) => c.route === '/connections/google/property'
		);
		expect( prop.data ).toEqual( {
			method: 'sitekit',
			gsc_property: 'sc-domain:example.test',
			ga4_property_id: '123',
		} );
	} );

	it( 'service account JSON is cleared after submit and failures show catalogue text', async () => {
		open( 2 );
		mockRoutes( {
			'GET /onboarding': onboarding( { consent: true } ),
			'GET /connections': CONNECTIONS,
			'POST /connections/google/detect': {
				site_kit: { installed: false },
			},
			'POST /connections/google/service-account': {
				reject: {
					code: 'bbai_invalid_param',
					message: 'This key file is not a service account key.',
					data: { status: 400 },
				},
			},
		} );
		const { registry } = renderWith( Setup );
		expect(
			await screen.findByText( 'Install and set up Site Kit' )
		).toBeTruthy();
		fireEvent.click(
			screen.getByRole( 'radio', { name: /Service account/ } )
		);
		const field = screen.getByLabelText( 'Service account JSON key' );
		fireEvent.change( field, {
			target: { value: '{"private_key":"SECRET-PK"}' },
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Verify key' } )
			);
		} );
		expect(
			(
				await screen.findAllByText(
					'This key file is not a service account key.'
				)
			)[ 0 ]
		).toBeTruthy();
		expect(
			screen.getByLabelText( 'Service account JSON key' ).value
		).toBe( '' );
		expect(
			JSON.stringify(
				registry.select( 'bbai' )
					? registry.stores.bbai.store.getState()
					: {}
			)
		).not.toContain( 'SECRET-PK' );
	} );
} );

describe( 'task 3: AI', () => {
	it( 'key field cleared after save and never in the store; quality shows estimates', async () => {
		open( 3 );
		let configured = false;
		const calls = mockRoutes( {
			'GET /onboarding': () =>
				onboarding( { consent: true, ai: configured } ),
			'GET /connections': () => ( {
				...CONNECTIONS,
				ai: CONNECTIONS.ai.map( ( p ) =>
					p.provider === 'anthropic'
						? {
								...p,
								configured,
								last4: configured ? 'abcd' : '',
								active: configured,
							}
						: p
				),
			} ),
			'GET /ui-state': { v: 1 },
			'POST /runs': LEVELS,
			'POST /connections/ai/anthropic': () => {
				configured = true;
				return {};
			},
			'POST /connections/ai/anthropic/test': { ok: true },
		} );
		const { container, registry } = renderWith( Setup );
		const key = await screen.findByLabelText( 'API key' );
		expect( key.type ).toBe( 'password' );
		expect( key.value ).toBe( '' );
		await screen.findByText( /about \$0\.80/ );
		expect( await axe( container ) ).toHaveNoViolations();
		fireEvent.change( key, { target: { value: 'sk-ant-SECRET123' } } );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save and continue' } )
			);
		} );
		await screen.findByText( 'Step 3 saved' );
		expect( screen.queryByLabelText( 'API key' ) ).toBeNull();
		expect(
			await screen.findByText( /A key ending in abcd is saved/ )
		).toBeTruthy();
		const save = calls.find(
			( c ) => c.route === '/connections/ai/anthropic'
		);
		expect( save.data ).toEqual( {
			api_key: 'sk-ant-SECRET123',
			make_active: true,
		} );
		expect(
			JSON.stringify( registry.stores.bbai.store.getState() )
		).not.toContain( 'SECRET123' );
		const dry = calls.find( ( c ) => c.route === '/runs' );
		expect( dry.data ).toEqual( { mode: 'dry_run' } );
		expect(
			calls.find( ( c ) => c.route === '/estimate' )
		).toBeUndefined();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Test connection' } )
			);
		} );
		expect( await screen.findByText( 'Key works.' ) ).toBeTruthy();
	} );
} );
