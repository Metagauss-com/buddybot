/**
 * One-time 1.x upgrade notice (WP-21d, audit F-02 and F-03).
 */
import { render, screen, fireEvent, act } from '@testing-library/react';
import { RegistryProvider, createRegistry } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import apiFetch from '@wordpress/api-fetch';
import { axe, toHaveNoViolations } from 'jest-axe';
import { store } from '../../store';
import Shell from '../Shell';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

const LEGACY = {
	tables: [
		'wp_buddybot_threads',
		'wp_buddybot_chatbot',
		'wp_buddybot_settings',
		'wp_buddybot_logs',
	],
	options: [ 'buddybot_', 'buddybot-' ],
};

function mount( boot ) {
	const registry = createRegistry();
	registry.register( store );
	registry.register( noticesStore );
	registry.dispatch( store ).setBoot( boot );
	return render(
		<RegistryProvider value={ registry }>
			<Shell screen="overview">
				<p>Body</p>
			</Shell>
		</RegistryProvider>
	);
}

describe( 'legacy 1.x notice', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { v: 1 } );
	} );

	it( 'names what is left, how to remove it, and has no violations', async () => {
		const { container } = mount( {
			caps: { manage: true },
			legacy: LEGACY,
		} );
		expect(
			screen.getByText( 'BuddyBot 2.0 is now an AI content advisor.' )
		).toBeTruthy();
		expect( screen.getByText( 'wp_buddybot_settings' ) ).toBeTruthy();
		expect( screen.getByText( 'buddybot_' ) ).toBeTruthy();
		expect(
			screen.getByText( /still in the database, untouched/ )
		).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'does not render without boot.legacy', () => {
		mount( { caps: { manage: true } } );
		expect( screen.queryByText( /AI content advisor/ ) ).toBeNull();
	} );

	it( 'Dismiss hides it and stores it for this user only through /ui-state', async () => {
		mount( { caps: { manage: true }, legacy: LEGACY } );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Dismiss' } )
			);
		} );
		expect( screen.queryByText( /AI content advisor/ ) ).toBeNull();
		const put = apiFetch.mock.calls.find(
			( c ) => ( c[ 0 ].method || '' ).toUpperCase() === 'PUT'
		);
		expect( put[ 0 ].path ).toMatch( /\/ui-state$/ );
		expect( put[ 0 ].data ).toEqual( { legacy_notice: true } );
	} );
} );
