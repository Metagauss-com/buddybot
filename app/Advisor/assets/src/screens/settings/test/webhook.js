import { act, fireEvent, screen } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import Screen from '../Screen';
import { mockRoutes, renderWith } from '../../setup/test/helpers';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

const KEY = 'notify.webhook_url';
const FAKE = 'https://hooks.example.invalid/services/abcd1234';
const ADMIN = {
	caps: { manage: true, review: true, secrets: true },
	plan: { key: 'pro', label: 'BuddyBot Pro' },
	features: {},
	siteTz: 'UTC',
};
const MANAGER = { ...ADMIN, caps: { manage: true, review: true } };
const PREFS = {
	digest: 'daily',
	effective_digest: 'daily',
	clamped: false,
	critical: true,
	hour: null,
	recipient: true,
	muted: false,
	enabled: true,
};

function routes( settings, extra = {} ) {
	return mockRoutes( {
		'GET /settings': {
			email_recipients: [ 1 ],
			email_html: false,
			email_hour: 9,
			schedule: { cadence: 'off', weekday: 1, hour: 3 },
			authorship: { mode: 'approver' },
			...settings,
		},
		'GET /notifications/prefs': PREFS,
		'GET /ui-state': { v: 1, tours: {} },
		'PUT /ui-state': ( o ) => ( { v: 1, ...o.data } ),
		'GET /entitlements': { plan: 'pro', limits: {} },
		'GET /connections': { ai: [], google: [] },
		'POST /settings': ( o ) => ( {
			email_recipients: [ 1 ],
			email_html: false,
			email_hour: 9,
			[ KEY ]: o.data[ KEY ] ? 'hooks.example.invalid/...6789' : '',
		} ),
		...extra,
	} );
}

async function mount( boot = ADMIN ) {
	const r = renderWith( Screen, boot );
	await act( async () => {} );
	await act( async () => {} );
	return r;
}

const save = async () =>
	act( async () =>
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		)
	);

const posts = ( calls ) =>
	calls.filter( ( c ) => c.method === 'POST' && c.route === '/settings' );

describe( 'webhook address field (WP-21c)', () => {
	beforeEach( () =>
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai-settings&section=notifications'
		)
	);

	it( 'is absent when the settings schema has no webhook key (free)', async () => {
		routes( {} );
		const r = await mount();
		expect( screen.queryByText( 'Webhook address' ) ).toBeNull();
		expect( r.container.textContent ).not.toMatch( /upgrade|webhook/i );
	} );

	it( 'is absent for a manager without bbai_secrets even when the key exists', async () => {
		routes( { [ KEY ]: true } );
		await mount( MANAGER );
		expect( screen.queryByText( 'Webhook address' ) ).toBeNull();
	} );

	it( 'shows the input with the right attributes when nothing is stored', async () => {
		const calls = routes( { [ KEY ]: '' } );
		const r = await mount();
		const input = screen.getByLabelText( 'Webhook address' );
		expect( input.getAttribute( 'type' ) ).toBe( 'url' );
		expect( input.getAttribute( 'autocomplete' ) ).toBe( 'off' );
		expect(
			screen.getByText(
				'BuddyBot sends the title and link of each new notice, never post text.'
			)
		).toBeTruthy();
		expect(
			screen.queryByRole( 'button', { name: /Replace/ } )
		).toBeNull();
		fireEvent.change( input, { target: { value: FAKE } } );
		await save();
		expect( posts( calls )[ 0 ].data ).toEqual( { [ KEY ]: FAKE } );
		expect( await axe( r.container ) ).toHaveNoViolations();
	} );

	it( 'shows only the masked hint, never an address, and replaces it', async () => {
		const calls = routes( { [ KEY ]: 'hooks.example.invalid/...1234' } );
		const r = await mount();
		expect(
			screen.getByText( 'hooks.example.invalid/...1234' )
		).toBeTruthy();
		expect(
			screen.queryByRole( 'textbox', { name: /Webhook/ } )
		).toBeNull();
		expect( await axe( r.container ) ).toHaveNoViolations();
		fireEvent.click( screen.getByRole( 'button', { name: /Replace/ } ) );
		const input = screen.getByLabelText( 'Webhook address' );
		expect( input.value ).toBe( '' );
		// Replace alone and an empty box change nothing: nothing can be saved.
		expect(
			screen
				.getByRole( 'button', { name: 'Save changes' } )
				.hasAttribute( 'disabled' )
		).toBe( true );
		fireEvent.change( input, { target: { value: FAKE } } );
		await save();
		expect( posts( calls )[ 0 ].data ).toEqual( { [ KEY ]: FAKE } );
		expect(
			screen.getByText( 'hooks.example.invalid/...6789' )
		).toBeTruthy();
	} );

	it( 'Cancel leaves the stored address alone', async () => {
		routes( { [ KEY ]: 'hooks.example.invalid/...1234' } );
		await mount();
		fireEvent.click( screen.getByRole( 'button', { name: /Replace/ } ) );
		fireEvent.change( screen.getByLabelText( 'Webhook address' ), {
			target: { value: FAKE },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect(
			screen.getByText( 'hooks.example.invalid/...1234' )
		).toBeTruthy();
		expect(
			screen
				.getByRole( 'button', { name: 'Save changes' } )
				.hasAttribute( 'disabled' )
		).toBe( true );
	} );

	it( 'Remove sends an empty address; Undo takes it back', async () => {
		const calls = routes( { [ KEY ]: 'hooks.example.invalid/...1234' } );
		await mount();
		fireEvent.click( screen.getByRole( 'button', { name: /Remove/ } ) );
		expect(
			screen.getByText( 'The address will be removed when you save.' )
		).toBeTruthy();
		fireEvent.click( screen.getByRole( 'button', { name: 'Undo' } ) );
		expect(
			screen
				.getByRole( 'button', { name: 'Save changes' } )
				.hasAttribute( 'disabled' )
		).toBe( true );
		fireEvent.click( screen.getByRole( 'button', { name: /Remove/ } ) );
		await save();
		expect( posts( calls )[ 0 ].data ).toEqual( { [ KEY ]: '' } );
		expect( screen.getByLabelText( 'Webhook address' ).value ).toBe( '' );
	} );

	it( 'explains the HTTPS rule for an http address', async () => {
		routes( { [ KEY ]: '' } );
		const r = await mount();
		fireEvent.change( screen.getByLabelText( 'Webhook address' ), {
			target: { value: 'http://hooks.example.invalid/x' },
		} );
		expect(
			screen.getByText( 'Use a secure address that starts with https.' )
		).toBeTruthy();
		expect(
			screen
				.getByLabelText( 'Webhook address' )
				.getAttribute( 'aria-invalid' )
		).toBe( 'true' );
		expect( await axe( r.container ) ).toHaveNoViolations();
	} );

	it( 'shows the server refusal under the field', async () => {
		routes(
			{ [ KEY ]: '' },
			{
				'POST /settings': {
					reject: {
						code: 'bbai_invalid_param',
						message: 'That address is not allowed.',
						data: { status: 400, field: KEY },
					},
				},
			}
		);
		await mount();
		fireEvent.change( screen.getByLabelText( 'Webhook address' ), {
			target: { value: FAKE },
		} );
		await save();
		expect(
			screen.getByText( 'That address is not allowed.' )
		).toBeTruthy();
	} );
} );
