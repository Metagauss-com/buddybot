import apiFetch from '@wordpress/api-fetch';
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { mockRoutes, onboarding, renderWith } from '../../setup/test/helpers';
import Overview from '../Screen';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );
window.scrollTo = jest.fn();

const BOOT = {
	caps: { manage: true, review: true },
	adminUrl: 'https://example.test/wp-admin/',
	features: {},
	plan: { key: 'free', label: 'BuddyBot Free' },
};

const PLANS = [
	[ 'free', 'BuddyBot Free' ],
	[ 'plus', 'BuddyBot Plus' ],
	[ 'pro', 'BuddyBot Pro' ],
	[ 'agency', 'BuddyBot Agency' ],
].map( ( [ plan, label ], i ) => ( {
	plan,
	label,
	current: i === 0,
	price_usd_year: null,
	sites: 1,
	impact_estimates: i === 0 ? 'basic' : 'full',
	extras: {
		multi_provider: i > 1,
		webhook_notifications: i > 1,
		refine_panel: i > 1,
		image_generation: i > 1,
		client_reports: i === 3,
		white_label: i === 3,
	},
	detectors: { content_decay: false, cannibalisation: false, yoy: false },
} ) );

function routes( extra = {}, entitlements = {} ) {
	return mockRoutes( {
		'GET /onboarding': onboarding( {
			consent: true,
			google: true,
			ai: true,
			finish: true,
		} ),
		'GET /status': {
			active_run: {
				id: 0,
				status: '',
				stage: '',
				next_scheduled_gmt: null,
			},
			pending_review: 0,
			plan: { plan: 'free', label: 'BuddyBot Free' },
			setup: { setup_complete: true, done: 7, total: 7 },
		},
		'GET /insights': {
			kpis: {},
			lists: {},
			generated_gmt: '2026-12-18 10:00:00',
		},
		'GET /dashboard': { status: { last_run: null } },
		'GET /connections': { google: [] },
		'GET /entitlements': {
			plan: 'free',
			label: 'BuddyBot Free',
			upgrade_url: '',
			plans: PLANS,
			plan_toast: null,
			...entitlements,
		},
		'GET /notices/unread-count': { count: 0 },
		'GET /notices': {
			json: () => Promise.resolve( [] ),
			headers: { get: () => null },
		},
		...extra,
	} );
}

async function mount( boot = BOOT ) {
	const r = renderWith( Overview, boot );
	await screen.findByText( 'Your plan' );
	await act( async () => {} );
	return r;
}

afterEach( () => {
	apiFetch.mockReset();
} );

describe( 'plan summary (WP-20c, F-01)', () => {
	it( 'shows the plan label and no meter or limit text', async () => {
		routes();
		const r = await mount();
		expect( screen.getByText( 'BuddyBot Free plan' ) ).toBeTruthy();
		expect(
			screen.getByText(
				'All plans run on your own AI key. Plans differ by features.'
			)
		).toBeTruthy();
		const card = r.container.querySelector(
			'[data-bbai-tour="plan-summary"]'
		);
		expect( card.querySelector( '[role="meter"]' ) ).toBeNull();
		expect( card.textContent ).not.toMatch(
			/used this month|monthly limit|allowance|Plan usage/
		);
	} );

	it( 'Compare plans opens a dialog with the table, Esc closes it and focus returns to the link', async () => {
		routes();
		await mount();
		const link = screen.getByRole( 'button', { name: 'Compare plans' } );
		expect(
			screen.queryByRole( 'dialog', { name: 'Compare plans' } )
		).toBeNull();
		await act( async () => fireEvent.click( link ) );
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Compare plans',
		} );
		expect( dialog.querySelectorAll( 'tbody tr' ) ).toHaveLength( 4 );
		expect( dialog.textContent ).toContain( 'BuddyBot Pro' );
		let res;
		await act( async () => {
			res = await axe( dialog );
		} );
		expect( res ).toHaveNoViolations();
		await act( async () => fireEvent.keyDown( dialog, { key: 'Escape' } ) );
		await waitFor( () =>
			expect(
				screen.queryByRole( 'dialog', { name: 'Compare plans' } )
			).toBeNull()
		);
		expect( document.activeElement ).toBe( link );
	} );

	it( 'the popover shows the feature table and a link to the plan settings, no limit sentence', async () => {
		routes();
		await mount();
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Compare plans' } )
			)
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Compare plans',
		} );
		expect( dialog.textContent ).not.toMatch(
			/a month|raises this limit|suggestions used/
		);
		expect( dialog.textContent ).toContain( 'Basic' );
		expect( dialog.textContent ).toContain( 'Full' );
		expect(
			screen
				.getByRole( 'link', { name: 'Plan settings' } )
				.getAttribute( 'href' )
		).toContain( 'page=bbai-settings&section=plan' );
	} );

	it( 'a reviewer without manage sees the plan but no Compare plans link', async () => {
		routes();
		await mount( { ...BOOT, caps: { manage: false, review: true } } );
		expect( screen.getByText( 'BuddyBot Free plan' ) ).toBeTruthy();
		expect(
			screen.queryByRole( 'button', { name: 'Compare plans' } )
		).toBeNull();
	} );

	it( 'shows the plan-change toast once', async () => {
		routes(
			{},
			{
				plan: 'pro',
				label: 'BuddyBot Pro',
				plan_toast: {
					plan: 'pro',
					message: 'Plan updated to BuddyBot Pro',
				},
			}
		);
		await mount();
		await waitFor( () =>
			expect(
				screen.getAllByText( 'Plan updated to BuddyBot Pro' )
			).toHaveLength( 1 )
		);
	} );

	it( 'no disabled or greyed control on the Overview for a plan reason', async () => {
		routes();
		const r = await mount();
		const meter = r.container.querySelector(
			'[data-bbai-tour="plan-summary"]'
		);
		expect(
			meter.querySelectorAll( '[disabled], [aria-disabled="true"]' )
		).toHaveLength( 0 );
	} );
} );
