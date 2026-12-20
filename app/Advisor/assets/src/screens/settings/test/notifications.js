import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import Screen from '../Screen';
import { tourUrl } from '../sections/Tours';
import Overview from '../../overview/Screen';
import { mockRoutes, renderWith } from '../../setup/test/helpers';
import { navigate } from '../../../shell/useTour';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '../../../shell/useTour', () => ( {
	__esModule: true,
	...jest.requireActual( '../../../shell/useTour' ),
	navigate: jest.fn(),
} ) );
expect.extend( toHaveNoViolations );

const ADMIN = {
	caps: { manage: true, review: true, secrets: true },
	plan: { key: 'free', label: 'free' },
	features: {},
	siteTz: 'UTC',
};
const REVIEWER = { ...ADMIN, caps: { manage: false, review: true } };

const PREFS = {
	digest: 'daily',
	critical: true,
	hour: null,
	recipient: true,
	muted: false,
	enabled: true,
};

function routes( extra = {} ) {
	return mockRoutes( {
		'GET /settings': {
			email_recipients: [ 1, 2, 3 ],
			email_html: false,
			email_hour: 9,
			schedule: { cadence: 'off', weekday: 1, hour: 3 },
			authorship: { mode: 'approver' },
		},
		'GET /notifications/prefs': PREFS,
		'PUT /notifications/prefs': ( o ) => ( { ...PREFS, ...o.data } ),
		'GET /ui-state': {
			v: 1,
			tours: { overview: 'done', review: 'hidden', settings: 'done' },
		},
		// The server merges `tours` (depth 2), as StatusController does.
		'PUT /ui-state': ( o ) => ( {
			v: 1,
			...o.data,
			tours: {
				overview: 'done',
				review: 'hidden',
				settings: 'done',
				...( o.data.tours || {} ),
			},
		} ),
		'GET /entitlements': { plan: 'free', limits: {} },
		'GET /connections': { ai: [], google: [] },
		...extra,
	} );
}

async function mount( boot = ADMIN ) {
	const r = renderWith( Screen, boot );
	await act( async () => {} );
	await act( async () => {} );
	return r;
}

function setUrl( search ) {
	window.history.replaceState( null, '', '/wp-admin/admin.php' + search );
}

describe( 'notifications section', () => {
	beforeEach( () => setUrl( '?page=bbai-settings&section=notifications' ) );

	it( 'the email opt-out link lands on Email notifications', async () => {
		// PHP: page=bbai&tab=settings&section=notifications -> page=bbai-settings&section=notifications (AdminRedirectsTest).
		routes();
		const r = await mount();
		expect(
			screen
				.getByRole( 'tab', { name: /Email notifications/ } )
				.getAttribute( 'aria-selected' )
		).toBe( 'true' );
		expect(
			screen.getByRole( 'heading', { name: 'Your emails' } )
		).toBeTruthy();
		expect(
			screen.getByRole( 'heading', { name: 'Site settings' } )
		).toBeTruthy();
		expect( screen.getByText( 'Daily, 3 recipients' ) ).toBeTruthy();
		expect( screen.getByText( '3 people get these emails.' ) ).toBeTruthy();
		expect( await axe( r.container ) ).toHaveNoViolations();
	} );

	it( 'the summary email help says weekly and the 3-a-week rail honestly (WP-21g)', async () => {
		routes();
		await mount();
		expect(
			screen.getByText(
				/Weekly sends one email every 7 days\. Daily sends at most 3 emails in any 7 days, so it can skip days/
			)
		).toBeTruthy();
	} );

	it( 'daily stays daily on every plan, no plan note, and saves only the digest', async () => {
		const calls = routes();
		await mount();
		expect(
			screen.queryByText( /Your plan sends this summary/ )
		).toBeNull();
		expect( screen.getByLabelText( 'Summary email' ).value ).toBe(
			'daily'
		);
		fireEvent.change( screen.getByLabelText( 'Summary email' ), {
			target: { value: 'weekly' },
		} );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save changes' } )
			)
		);
		const puts = calls.filter(
			( c ) => c.method === 'PUT' && c.route === '/notifications/prefs'
		);
		expect( puts ).toHaveLength( 1 );
		expect( puts[ 0 ].data ).toEqual( { digest: 'weekly' } );
		expect(
			calls.some(
				( c ) => c.method === 'POST' && c.route === '/settings'
			)
		).toBe( false );
	} );

	it( 'site keys go to /settings', async () => {
		const calls = routes( {
			'POST /settings': ( o ) => ( {
				email_recipients: [ 1, 2, 3 ],
				email_html: o.data.email_html,
				email_hour: 9,
			} ),
		} );
		await mount();
		fireEvent.click( screen.getByLabelText( 'Send HTML emails' ) );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save changes' } )
			)
		);
		const posted = calls.filter(
			( c ) => c.method === 'POST' && c.route === '/settings'
		);
		expect( posted[ 0 ].data ).toEqual( { email_html: true } );
	} );

	it( 'test email: sent, then the 429 message', async () => {
		let n = 0;
		routes( {
			'POST /notifications/test-email': () => {
				n++;
				return n === 1
					? { sent: true, enabled: true }
					: {
							reject: {
								code: 'bbai_rate_limited',
								message: 'Too many',
								data: { status: 429 },
							},
						};
			},
		} );
		await mount();
		const btn = screen.getByRole( 'button', { name: 'Send test email' } );
		await act( async () => fireEvent.click( btn ) );
		expect(
			screen.getByText( 'Test email sent. Check your inbox.' )
		).toBeTruthy();
		await act( async () => fireEvent.click( btn ) );
		expect(
			screen.getByText(
				'You just sent a test email. Wait a minute, then try again.'
			)
		).toBeTruthy();
	} );

	it( 'muted notice', async () => {
		routes( { 'GET /notifications/prefs': { ...PREFS, muted: true } } );
		await mount();
		expect( screen.getByText( /Emails are paused/ ) ).toBeTruthy();
	} );

	it( 'a reviewer sees only Your emails: no site settings, no test email', async () => {
		const calls = routes();
		setUrl( '?page=bbai-settings' );
		const r = await mount( REVIEWER );
		expect( screen.getAllByRole( 'tab' ) ).toHaveLength( 1 );
		expect(
			screen.getByRole( 'heading', { name: 'Your emails' } )
		).toBeTruthy();
		expect(
			screen.queryByRole( 'heading', { name: 'Site settings' } )
		).toBeNull();
		expect(
			screen.queryByRole( 'button', { name: 'Send test email' } )
		).toBeNull();
		expect( calls.some( ( c ) => c.route === '/settings' ) ).toBe( false );
		expect( await axe( r.container ) ).toHaveNoViolations();
	} );
} );

describe( 'tours section', () => {
	beforeEach( () => setUrl( '?page=bbai-settings&section=tours' ) );

	it( 'shows status, replays one tour and resets all after confirm', async () => {
		const calls = routes();
		const r = await mount();
		expect( screen.getByText( '2 completed' ) ).toBeTruthy();
		expect( screen.getAllByText( 'Completed' ) ).toHaveLength( 2 );
		expect( screen.getByText( 'Turned off' ) ).toBeTruthy();
		// Turn back on: null, no navigation.
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Turn back on: Review suggestions',
				} )
			)
		);
		expect(
			calls.find( ( c ) => c.method === 'PUT' && c.data.tours ).data
		).toEqual( { tours: { review: null } } );
		expect( navigate ).not.toHaveBeenCalled();
		// Replay (WP-19e): null, then the page opens with the tour arg.
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Replay: Overview' } )
			)
		);
		expect(
			calls.filter( ( c ) => c.method === 'PUT' && c.data.tours )[ 1 ]
				.data
		).toEqual( { tours: { overview: null } } );
		expect( navigate ).toHaveBeenCalledWith(
			'admin.php?page=bbai&tour=overview'
		);
		expect( tourUrl( '/wp-admin/', 'connect' ) ).toBe(
			'/wp-admin/admin.php?page=bbai-settings&section=conn&tour=connect'
		);
		expect( tourUrl( '/wp-admin/', 'budget' ) ).toBe(
			'/wp-admin/admin.php?page=bbai-settings&section=budget&tour=budget'
		);
		expect( tourUrl( '/wp-admin/', 'setup' ) ).toBe(
			'/wp-admin/admin.php?page=bbai&view=setup&tour=setup'
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Reset all tours' } )
		);
		expect( screen.getByText( 'Reset all tours?' ) ).toBeTruthy();
		expect( await axe( r.container ) ).toHaveNoViolations();
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Reset tours' } )
			)
		);
		const last = calls
			.filter( ( c ) => c.method === 'PUT' && c.data.tours )
			.pop();
		expect( Object.values( last.data.tours ) ).toEqual(
			new Array( 7 ).fill( null )
		);
		await waitFor( () =>
			expect( screen.queryByText( 'Reset all tours?' ) ).toBeNull()
		);
	} );

	it( 'shortcuts toggle saves review.shortcuts with the save bar', async () => {
		const calls = routes();
		await mount();
		fireEvent.click( screen.getByLabelText( 'Single-key shortcuts' ) );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save changes' } )
			)
		);
		expect(
			calls.some(
				( c ) =>
					c.method === 'PUT' &&
					c.route === '/ui-state' &&
					c.data.review &&
					c.data.review.shortcuts === false
			)
		).toBe( true );
	} );
} );

describe( 'reviewer email preferences on the Overview path', () => {
	it( 'Overview > Notifications shows Your emails and saves prefs only', async () => {
		setUrl( '?page=bbai&tab=notifications' );
		const calls = routes();
		const r = renderWith( Overview, REVIEWER );
		await act( async () => {} );
		await act( async () => {} );
		expect(
			await screen.findByRole( 'heading', { name: 'Your emails' } )
		).toBeTruthy();
		expect(
			screen.queryByRole( 'heading', { name: 'Site settings' } )
		).toBeNull();
		fireEvent.change( screen.getByLabelText( 'Summary email' ), {
			target: { value: 'off' },
		} );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save changes' } )
			)
		);
		const puts = calls.filter(
			( c ) => c.method === 'PUT' && c.route === '/notifications/prefs'
		);
		expect( puts[ 0 ].data ).toEqual( { digest: 'off' } );
		expect( calls.some( ( c ) => c.route === '/settings' ) ).toBe( false );
		expect( await axe( r.container ) ).toHaveNoViolations();
	} );
} );
