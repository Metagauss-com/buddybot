import apiFetch from '@wordpress/api-fetch';
import { act, fireEvent, screen } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import Setup from '../Screen';
import { suggestCap } from '../util';
import { mockRoutes, onboarding, renderWith } from './helpers';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

const open = ( n ) =>
	window.history.replaceState(
		null,
		'',
		`/wp-admin/admin.php?page=bbai#task-${ n }`
	);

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
	price_table_version: 'x',
	ai_calls: 0,
};

const CONNECTED = { consent: true, google: true, ai: true };

beforeEach( () => apiFetch.mockReset() );

describe( 'util', () => {
	it( 'suggests 1.4 x expected rounded up with a $5 floor', () => {
		expect( suggestCap( 0 ) ).toBe( 5000000 );
		expect( suggestCap( 10000000 ) ).toBe( 14000000 );
		expect( suggestCap( 10100000 ) ).toBe( 15000000 );
	} );
} );

describe( 'task 4: voice', () => {
	it( 'learn is locked until AI is connected; save calls PUT /voice then /onboarding/voice', async () => {
		open( 4 );
		const calls = mockRoutes( {
			'GET /onboarding': onboarding( { consent: true } ),
			'GET /voice': { exists: false },
		} );
		const { container } = renderWith( Setup );
		const learn = await screen.findByRole( 'button', {
			name: 'Learn from my posts',
		} );
		expect( learn.disabled ).toBe( true );
		expect(
			document.getElementById( learn.getAttribute( 'aria-describedby' ) )
				.textContent
		).toMatch( /Connect an AI service \(step 3\)/ );
		expect( await axe( container ) ).toHaveNoViolations();
		fireEvent.change( screen.getByLabelText( 'Guidelines' ), {
			target: { value: 'Short and friendly.' },
		} );
		expect( screen.getByText( /19 of 500 characters/ ) ).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save and continue' } )
			);
		} );
		await screen.findByText( 'Step 4 saved' );
		const routes = calls
			.filter( ( c ) => c.method !== 'GET' )
			.map( ( c ) => `${ c.method } ${ c.route }` );
		expect( routes ).toEqual( [ 'PUT /voice', 'POST /onboarding/voice' ] );
		expect( calls.find( ( c ) => c.method === 'PUT' ).data.fields ).toEqual(
			{
				summary: 'Short and friendly.',
				formality: 'conversational',
				humour: 'light',
			}
		);
	} );
} );

describe( 'task 4: voice learn needs an estimate first (WP-21d, F-12)', () => {
	it( 'asks for a dry-run estimate, then sends its id with POST /voice/redetect', async () => {
		open( 4 );
		const calls = mockRoutes( {
			'GET /onboarding': onboarding( { consent: true, ai: true } ),
			'GET /voice': { exists: false },
			'POST /runs': { ...LEVELS, estimate_id: 'est_abc' },
			'POST /voice/redetect': { id: 9, status: 'queued', stage: '' },
		} );
		renderWith( Setup );
		const learn = await screen.findByRole( 'button', {
			name: 'Learn from my posts',
		} );
		await act( async () => {
			fireEvent.click( learn );
		} );
		const posts = calls
			.filter( ( c ) => c.method === 'POST' )
			.map( ( c ) => `${ c.route } ${ JSON.stringify( c.data ) }` );
		expect( posts.slice( 0, 2 ) ).toEqual( [
			'/runs {"mode":"dry_run"}',
			'/voice/redetect {"estimate_id":"est_abc"}',
		] );
	} );
} );

describe( 'task 5: budget', () => {
	it( 'suggests 1.4 x the estimate and saves month_cap_micros', async () => {
		open( 5 );
		const calls = mockRoutes( {
			'GET /onboarding': onboarding( { consent: true } ),
			'GET /budget': { caps: { month_cap_micros: 0 } },
			'POST /runs': LEVELS,
		} );
		const { container } = renderWith( Setup );
		const field = await screen.findByLabelText( /Monthly limit/ );
		expect( field.value ).toBe( '5' );
		expect( screen.getByText( /about \$0\.80/ ) ).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
		fireEvent.change( field, { target: { value: '12' } } );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save and continue' } )
			);
		} );
		await screen.findByText( 'Step 5 saved' );
		const save = calls.find( ( c ) => c.route === '/onboarding/budget' );
		expect( save.data ).toEqual( { month_cap_micros: 12000000 } );
	} );
} );

describe( 'task 6: estimate', () => {
	it( 'shows a range, the 1.5x figure and states no AI calls', async () => {
		open( 6 );
		mockRoutes( {
			'GET /onboarding': onboarding( CONNECTED ),
			'POST /estimate': LEVELS,
		} );
		const { container } = renderWith( Setup );
		expect( await screen.findByText( /The estimate counts/ ) ).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Run estimate' } )
			);
		} );
		expect(
			( await screen.findAllByText( /about \$0\.40 to \$0\.80/ ) ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getAllByText( /could charge is \$1\.20/ ).length
		).toBeGreaterThan( 0 );
		expect( screen.getByText( 'Posts counted: 40' ) ).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
	} );
} );

describe( 'task 7: finish', () => {
	it( 'run first calls /onboarding/finish then /runs and shows progress', async () => {
		open( 7 );
		let done = false;
		const calls = mockRoutes( {
			'GET /onboarding': () =>
				onboarding( { ...CONNECTED, finish: done } ),
			'GET /ui-state': { v: 1, settings: { setup_quality: 'economy' } },
			'POST /onboarding/finish': () => {
				done = true;
				return onboarding( { ...CONNECTED, finish: true } );
			},
			'POST /runs': ( o ) =>
				o.data.mode === 'dry_run'
					? { ...LEVELS, estimate_id: 'est_def' }
					: { id: 9, status: 'queued' },
			'GET /status': {
				active_run: {
					id: 9,
					status: 'running',
					jobs_done: 1,
					jobs_total: 4,
				},
			},
		} );
		const { container } = renderWith( Setup );
		const tours = await screen.findByRole( 'checkbox', {
			name: /short tour/,
		} );
		expect( tours.checked ).toBe( true );
		expect( await axe( container ) ).toHaveNoViolations();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Run BuddyBot now' } )
			);
		} );
		expect(
			await screen.findByText( /Run #9 is running: 1 of 4/ )
		).toBeTruthy();
		const writes = calls
			.filter( ( c ) => c.method === 'POST' )
			.map( ( c ) => [ c.route, c.data ] );
		expect( writes ).toEqual( [
			[ '/onboarding/finish', { run_first: true, tours: true } ],
			[ '/runs', { mode: 'dry_run', quality: 'economy' } ],
			[
				'/runs',
				{
					mode: 'analysis',
					quality: 'economy',
					estimate_id: 'est_def',
				},
			],
		] );
	} );

	it( 'Change links reopen tasks; skip calls finish only', async () => {
		open( 7 );
		const calls = mockRoutes( {
			'GET /onboarding': onboarding( CONNECTED ),
			'GET /ui-state': { v: 1 },
			'POST /onboarding/finish': onboarding( {
				...CONNECTED,
				finish: true,
			} ),
		} );
		renderWith( Setup );
		fireEvent.click(
			await screen.findByRole( 'button', {
				name: 'Change: Set a spending limit',
			} )
		);
		expect( window.location.hash ).toBe( '#task-5' );
		fireEvent.click( screen.getByRole( 'button', { name: /Finish/ } ) );
		const skip = await screen.findByRole( 'button', {
			name: 'Skip the run for now',
		} );
		await act( async () => {
			fireEvent.click( skip );
		} );
		expect( await screen.findByText( 'Open BuddyBot' ) ).toBeTruthy();
		expect(
			calls
				.filter( ( c ) => c.method === 'POST' && c.route !== '/runs' )
				.map( ( c ) => c.route )
		).toEqual( [ '/onboarding/finish' ] );
		expect(
			calls.filter( ( c ) => c.route === '/runs' ).map( ( c ) => c.data )
		).toEqual( [ { mode: 'dry_run', quality: 'balanced' } ] );
	} );

	it.each( [
		[
			409,
			'bbai_invalid_transition',
			'Connect Google and an AI service first.',
		],
		[ 412, 'bbai_consent_required', 'Agree to the data use terms first.' ],
		[ 429, 'bbai_rate_limited', 'Too many tries. Wait a minute.' ],
	] )( '%d shows catalogue text', async ( status, code, message ) => {
		open( 7 );
		mockRoutes( {
			'GET /onboarding': onboarding( CONNECTED ),
			'GET /ui-state': { v: 1 },
			'POST /onboarding/finish': {
				reject: { code, message, data: { status } },
			},
		} );
		renderWith( Setup );
		const btn = await screen.findByRole( 'button', {
			name: 'Run BuddyBot now',
		} );
		await act( async () => {
			fireEvent.click( btn );
		} );
		expect(
			( await screen.findAllByText( message ) ).length
		).toBeGreaterThan( 0 );
	} );
} );
