import apiFetch from '@wordpress/api-fetch';
import { act, render, screen, waitFor } from '@testing-library/react';
import { RegistryProvider, createRegistry } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { axe, toHaveNoViolations } from 'jest-axe';
import { store } from '../../store';
import Shell from '../../shell/Shell';
import Overview from '../overview/Screen';
import Settings from '../settings/Screen';
import Logs from '../logs/Screen';
import Review from '../review/Screen';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

function renderScreen( name, Screen, registry = createRegistry() ) {
	registry.register( store );
	registry.register( noticesStore );
	return {
		registry,
		...render(
			<RegistryProvider value={ registry }>
				<Shell screen={ name }>
					<Screen />
				</Shell>
			</RegistryProvider>
		),
	};
}

describe( 'screens', () => {
	it.each( [
		[ 'settings', Settings, /settings arrive/ ],
		[ 'logs', Logs, /Logs and health checks/ ],
		[ 'review', Review, /review workspace arrives/ ],
	] )(
		'%s renders an accessible empty state',
		async ( name, Screen, text ) => {
			const { container } = renderScreen( name, Screen );
			expect( screen.getByText( text ) ).toBeTruthy();
			expect( await axe( container ) ).toHaveNoViolations();
		}
	);

	it( 'overview: loading, then empty state, both accessible', async () => {
		let resolve;
		const pending = new Promise( ( r ) => ( resolve = r ) );
		apiFetch.mockImplementation( ( o ) => {
			if ( String( o.path ).startsWith( '/bbai/v1/status' ) ) {
				return pending;
			}
			if ( String( o.path ).startsWith( '/bbai/v1/insights' ) ) {
				return pending.then( () => ( { kpis: {}, lists: {} } ) );
			}
			return pending.then( () => ( {} ) );
		} );
		const { container } = renderScreen( 'overview', Overview );
		expect( container.querySelector( '[aria-busy="true"]' ) ).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
		await act( async () => resolve( { active_run: null } ) );
		await screen.findByText( /No Google data yet/ );
		expect( await axe( container ) ).toHaveNoViolations();
		apiFetch.mockReset();
	} );

	it( 'overview: error state is accessible and offers retry', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'bbai_internal',
			message: 'Boom',
			data: { status: 500 },
		} );
		const { container } = renderScreen( 'overview', Overview );
		await screen.findAllByText( /Could not load the status/ );
		expect(
			screen.getByRole( 'button', { name: 'Try again' } )
		).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'module off replaces the screen', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'bbai_module_disabled',
			data: { status: 503 },
		} );
		const { container } = renderScreen( 'overview', Overview );
		await waitFor( () =>
			expect( screen.getAllByText( /switched off/ ).length ).toBe( 1 )
		);
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'session expired shows the reload notice', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'rest_cookie_invalid_nonce',
			data: { status: 403 },
		} );
		renderScreen( 'overview', Overview );
		expect(
			( await screen.findAllByText( /session has expired/ ) )[ 0 ]
		).toBeTruthy();
	} );
} );
