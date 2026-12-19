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
	[ 'free', 'BuddyBot Free', 10 ],
	[ 'plus', 'BuddyBot Plus', 50 ],
	[ 'pro', 'BuddyBot Pro', 200 ],
	[ 'agency', 'BuddyBot Agency', 1000 ],
].map( ( [ plan, label, s ], i ) => ( {
	plan,
	label,
	current: i === 0,
	price_usd_year: null,
	sites: 1,
	suggestions_per_month: s,
	new_posts_per_month: 3,
	scheduled_min_interval_hours: 168,
	providers_connected: 1,
	history_retention_days: 30,
	detectors: { content_decay: false, cannibalisation: false, yoy: false },
} ) );

function routes( used, extra = {}, entitlements = {} ) {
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
			usage: {
				suggestions: {
					used,
					limit: 10,
					window_end_gmt: '2027-01-01 00:00:00',
				},
			},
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
	await screen.findByText( 'Plan usage' );
	await act( async () => {} );
	return r;
}

afterEach( () => {
	apiFetch.mockReset();
} );

describe( 'plan meter (WP-20c)', () => {
	it( 'shows the plan label, the usage in text and a meter', async () => {
		routes( 2 );
		const r = await mount();
		expect( screen.getByText( 'BuddyBot Free plan' ) ).toBeTruthy();
		expect(
			screen.getAllByText( '2 of 10 suggestions used this month' ).length
		).toBeGreaterThan( 0 );
		expect(
			r.container.querySelector(
				'[data-bbai-tour="plan-meter"] [role="meter"]'
			)
		).toBeTruthy();
	} );

	it( 'Compare plans opens a dialog with the table, Esc closes it and focus returns to the link', async () => {
		routes( 2 );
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

	it( 'the higher-plan sentence shows only at 80% or more', async () => {
		routes( 7 );
		await mount();
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Compare plans' } )
			)
		);
		expect(
			await screen.findByRole( 'dialog', { name: 'Compare plans' } )
		).toBeTruthy();
		expect(
			screen.queryByText( /A higher plan raises this limit/ )
		).toBeNull();
	} );

	it( 'at 80% the popover says what a higher plan does', async () => {
		routes( 8 );
		await mount();
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Compare plans' } )
			)
		);
		expect(
			await screen.findByText(
				'Your plan includes 10 suggestions a month. A higher plan raises this limit.'
			)
		).toBeTruthy();
		expect(
			screen
				.getByRole( 'link', { name: 'Plan settings' } )
				.getAttribute( 'href' )
		).toContain( 'page=bbai-settings&section=plan' );
	} );

	it( 'a reviewer without manage sees the meter but no Compare plans link', async () => {
		routes( 2 );
		await mount( { ...BOOT, caps: { manage: false, review: true } } );
		expect( screen.getByText( 'BuddyBot Free plan' ) ).toBeTruthy();
		expect(
			screen.queryByRole( 'button', { name: 'Compare plans' } )
		).toBeNull();
	} );

	it( 'shows the plan-change toast once', async () => {
		routes(
			2,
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
		routes( 10 );
		const r = await mount();
		const meter = r.container.querySelector(
			'[data-bbai-tour="plan-meter"]'
		);
		expect(
			meter.querySelectorAll( '[disabled], [aria-disabled="true"]' )
		).toHaveLength( 0 );
	} );
} );
