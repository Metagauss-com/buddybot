import apiFetch from '@wordpress/api-fetch';
import { normaliseError, path, request } from '../client';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

describe( 'client', () => {
	it( 'builds bbai/v1 paths with query args', () => {
		expect( path( '/status' ) ).toBe( '/bbai/v1/status' );
		expect( path( 'notices', { group: 'all' } ) ).toBe(
			'/bbai/v1/notices?group=all'
		);
	} );

	it( 'maps a bad nonce to the session-expired state', () => {
		const e = normaliseError( {
			code: 'rest_cookie_invalid_nonce',
			message: 'Cookie check failed',
			data: { status: 403 },
		} );
		expect( e.kind ).toBe( 'expired' );
		expect( e.message ).toMatch( /session has expired/ );
	} );

	it( 'maps 503 bbai_module_disabled to module off', () => {
		const e = normaliseError( {
			code: 'bbai_module_disabled',
			message: 'x',
			data: { status: 503 },
		} );
		expect( e.kind ).toBe( 'module_off' );
		expect( e.data.status ).toBe( 503 );
	} );

	it( 'keeps the catalogue message of a 4xx', () => {
		const e = normaliseError( {
			code: 'bbai_rate_limited',
			message: 'Too many requests in a short time.',
			data: { status: 429 },
		} );
		expect( e ).toEqual( {
			code: 'bbai_rate_limited',
			message: 'Too many requests in a short time.',
			data: { status: 429 },
			kind: 'error',
		} );
	} );

	it( 'falls back to the generic message', () => {
		expect( normaliseError( null ).message ).toMatch(
			/Something went wrong/
		);
		expect( normaliseError( { code: 'fetch_error' } ).kind ).toBe(
			'network'
		);
	} );

	it( 'rejects with a normalised error', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'bbai_module_disabled',
			data: { status: 503 },
		} );
		await expect( request( '/status' ) ).rejects.toMatchObject( {
			kind: 'module_off',
		} );
		apiFetch.mockResolvedValueOnce( { ok: 1 } );
		await expect(
			request( '/status', { query: { a: 1 } } )
		).resolves.toEqual( { ok: 1 } );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/bbai/v1/status?a=1',
		} );
	} );
} );
