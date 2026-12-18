import apiFetch from '@wordpress/api-fetch';
import { createRegistry } from '@wordpress/data';
import { store, reducer } from '..';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

function setup() {
	const registry = createRegistry();
	registry.register( store );
	return registry;
}

describe( 'store bbai', () => {
	it( 'starts every slice as { data, isLoading, error }', () => {
		const state = reducer( undefined, { type: '@@INIT' } );
		expect( state.status ).toEqual( {
			data: null,
			isLoading: false,
			error: null,
		} );
	} );

	it( 'loads status', async () => {
		const registry = setup();
		apiFetch.mockResolvedValueOnce( { active_run: null } );
		const p = registry.dispatch( store ).fetchStatus();
		expect( registry.select( store ).getStatus().isLoading ).toBe( true );
		await p;
		expect( registry.select( store ).getStatus() ).toEqual( {
			data: { active_run: null },
			isLoading: false,
			error: null,
		} );
		expect( registry.select( store ).isRunActive() ).toBe( false );
	} );

	it( 'records errors and the session-expired state', async () => {
		const registry = setup();
		apiFetch.mockRejectedValueOnce( {
			code: 'rest_cookie_invalid_nonce',
			data: { status: 403 },
		} );
		await registry.dispatch( store ).fetchStatus();
		expect( registry.select( store ).getStatus().error.kind ).toBe(
			'expired'
		);
		expect( registry.select( store ).getApp().sessionExpired ).toBe( true );
	} );

	it( 'records module off', async () => {
		const registry = setup();
		apiFetch.mockRejectedValueOnce( {
			code: 'bbai_module_disabled',
			data: { status: 503 },
		} );
		await registry.dispatch( store ).fetchUiState();
		expect( registry.select( store ).getApp().moduleOff ).toBe( true );
	} );
} );
