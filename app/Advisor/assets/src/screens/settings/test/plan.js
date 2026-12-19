import apiFetch from '@wordpress/api-fetch';
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import Screen from '../Screen';
import { mockRoutes, renderWith } from '../../setup/test/helpers';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );
window.scrollTo = jest.fn();

const ADMIN = {
	caps: { manage: true, review: true, secrets: true },
	plan: { key: 'free', label: 'BuddyBot Free' },
	features: {},
	siteTz: 'Europe/London',
	adminUrl: 'https://example.test/wp-admin/',
};

const PLANS = [
	[ 'free', 'BuddyBot Free', 1 ],
	[ 'plus', 'BuddyBot Plus', 1 ],
	[ 'pro', 'BuddyBot Pro', 5 ],
	[ 'agency', 'BuddyBot Agency', 25 ],
].map( ( [ plan, label, sites ], i ) => ( {
	plan,
	label,
	current: false,
	price_usd_year: null,
	sites,
	impact_estimates: i === 0 ? 'basic' : 'full',
	extras: {
		multi_provider: i > 1,
		webhook_notifications: i > 1,
		refine_panel: i > 1,
		image_generation: i > 1,
		client_reports: i === 3,
		white_label: i === 3,
	},
	detectors: {
		content_decay: i > 0,
		cannibalisation: i > 1,
		yoy: i > 1,
	},
} ) );

function ent( key, extra = {} ) {
	const row = PLANS.find( ( p ) => p.plan === key );
	return {
		plan: key,
		label: row.label,
		is_trial: false,
		trial_ends_gmt: null,
		source: 'default',
		upgrade_url: '',
		premium_missing: false,
		plan_toast: null,
		plans: PLANS.map( ( p ) => ( { ...p, current: p.plan === key } ) ),
		trial: { available: false, url: '', label: '', note: '' },
		account_url: '',
		licence: { renews_gmt: null },
		...extra,
	};
}

function routes( entitlements, extra = {} ) {
	return mockRoutes( {
		'GET /settings': {},
		'GET /notifications/prefs': {
			digest: 'weekly',
			critical: true,
			hour: null,
			recipient: true,
			muted: false,
			enabled: true,
		},
		'GET /ui-state': { v: 1 },
		'GET /entitlements': entitlements,
		'GET /budget': { spent_month: 0, caps: {} },
		'GET /connections': { ai: [], google: [] },
		'GET /voice': { model: {} },
		'GET /discards': [],
		...extra,
	} );
}

async function mount( boot = ADMIN ) {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=bbai-settings&section=plan'
	);
	const r = renderWith( Screen, boot );
	await act( async () => {} );
	await act( async () => {} );
	return r;
}

async function check( node ) {
	let res;
	await act( async () => {} );
	await act( async () => {
		res = await axe( node );
	} );
	return res;
}

function snackbars( text ) {
	return Array.from(
		document.querySelectorAll( '.components-snackbar' )
	).filter( ( n ) => n.textContent.includes( text ) ).length;
}

afterEach( () => {
	apiFetch.mockReset();
} );

describe( 'Plans section (WP-20c)', () => {
	it.each( [
		[ 'free', 'BuddyBot Free' ],
		[ 'plus', 'BuddyBot Plus' ],
		[ 'pro', 'BuddyBot Pro' ],
		[ 'agency', 'BuddyBot Agency' ],
	] )(
		'%s: card, table, FAQ, no meters, no axe violations',
		async ( key, label ) => {
			routes(
				ent(
					key,
					key === 'free'
						? {}
						: { licence: { renews_gmt: '2027-12-31 00:00:00' } }
				)
			);
			const r = await mount();
			expect( screen.getAllByText( label ).length ).toBeGreaterThan( 0 );
			// No meters, no allowance wording (F-01).
			expect( r.container.querySelectorAll( 'progress' ).length ).toBe(
				0
			);
			expect( r.container.textContent ).not.toMatch(
				/Allowance|allowance|used this month|suggestions a month/
			);
			expect(
				screen.getByText(
					'No. Every plan runs on your own AI key. Plans differ by features.'
				)
			).toBeTruthy();
			expect(
				screen.getByLabelText( 'Keep history for (days)' )
			).toBeTruthy();
			// Table: caption, header cells, four plan rows, current plan marked in text.
			const table = r.container.querySelector( 'table.bbai-plans-table' );
			expect( table.querySelector( 'caption' ).textContent ).toBe(
				'What each plan includes'
			);
			expect(
				table.querySelectorAll( 'thead th' ).length
			).toBeGreaterThan( 4 );
			expect( table.querySelectorAll( 'tbody tr' ).length ).toBe( 4 );
			expect(
				table.querySelector( 'tr.is-current th' ).textContent
			).toContain( label );
			expect(
				table.querySelector( 'tr.is-current th' ).textContent
			).toContain( 'Your plan' );
			// No price column without prices in the payload.
			expect( screen.queryByText( 'Price a year' ) ).toBeNull();
			// Source line.
			expect( screen.queryAllByText( /Your subscription/ ).length ).toBe(
				key === 'free' ? 0 : 1
			);
			expect( /Renews on /.test( r.container.textContent ) ).toBe(
				key !== 'free'
			);
			// FAQ: four questions in one accordion block, plain text answers.
			expect(
				r.container.querySelectorAll( '.bbai-plan-faq details' ).length
			).toBe( 4 );
			expect(
				screen.getByText(
					'BuddyBot charges for the plugin, never for AI usage. You pay your AI provider directly.'
				)
			).toBeTruthy();
			expect(
				screen.getByText( 'See your account page for billing terms.' )
			).toBeTruthy();
			expect( await check( r.container ) ).toHaveNoViolations();
		}
	);

	it( 'history retention is a setting on every plan and saves through /settings', async () => {
		const calls = routes( ent( 'free' ), {
			'GET /settings': { history_retention_days: 90 },
			'POST /settings': ( o ) => ( {
				history_retention_days: 90,
				...o.data,
			} ),
		} );
		await mount();
		const field = screen.getByLabelText( 'Keep history for (days)' );
		expect( field.value ).toBe( '90' );
		fireEvent.change( field, { target: { value: '45' } } );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save changes' } )
			)
		);
		const posted = calls.filter(
			( c ) => c.method === 'POST' && c.route === '/settings'
		);
		expect( posted[ 0 ].data ).toEqual( { history_retention_days: 45 } );
	} );

	it( 'tour targets are plain attributes on the card and the table', async () => {
		routes( ent( 'free' ) );
		const r = await mount();
		expect(
			r.container.querySelector( '[data-bbai-tour="plan-card"]' )
		).toBeTruthy();
		expect(
			r.container.querySelector( '[data-bbai-tour="plan-table"]' )
		).toBeTruthy();
	} );

	it( 'trial state shows the trial source line and end date', async () => {
		routes(
			ent( 'pro', {
				is_trial: true,
				trial_ends_gmt: '2027-01-10 00:00:00',
			} )
		);
		await mount();
		expect( screen.getByText( /^Trial/ ).textContent ).toMatch(
			/Trial ends on /
		);
		expect( screen.queryByText( /Your subscription/ ) ).toBeNull();
	} );

	it( 'trial ended: back on the free plan with no trial button', async () => {
		routes(
			ent( 'free', {
				trial: { available: false, url: '', label: '', note: '' },
			} )
		);
		await mount();
		expect( screen.getAllByText( 'BuddyBot Free' ).length ).toBeGreaterThan(
			0
		);
		expect( screen.queryByRole( 'link', { name: /trial/i } ) ).toBeNull();
	} );

	it( 'the trial button shows only when the payload says the trial is available', async () => {
		routes(
			ent( 'free', {
				trial: {
					available: true,
					url: 'https://example.test/wp-admin/admin.php?page=bbai-pricing&trial=true',
					label: 'Trial button text',
					note: 'Trial note text',
				},
			} )
		);
		await mount();
		const link = screen.getByRole( 'link', { name: 'Trial button text' } );
		expect( link.getAttribute( 'href' ) ).toContain( 'trial=true' );
		expect( screen.getByText( 'Trial note text' ) ).toBeTruthy();
	} );

	it( 'paid without premium code: install sentence; SDK absent: no account button', async () => {
		routes( ent( 'free', { premium_missing: true, account_url: '' } ) );
		await mount();
		expect(
			screen.getByText(
				'Your licence includes BuddyBot premium features. Install the premium version from your account page to use them.'
			)
		).toBeTruthy();
		expect(
			screen.queryByRole( 'link', { name: 'Manage account' } )
		).toBeNull();
		expect(
			screen.getByRole( 'button', { name: 'Check licence again' } )
		).toBeTruthy();
	} );

	it( 'Manage account links to the account page; upgrade link uses upgrade_url', async () => {
		routes(
			ent( 'plus', {
				account_url:
					'https://example.test/wp-admin/admin.php?page=bbai-account',
				upgrade_url:
					'https://example.test/wp-admin/admin.php?page=bbai-pricing',
			} )
		);
		await mount();
		expect(
			screen
				.getByRole( 'link', { name: 'Manage account' } )
				.getAttribute( 'href' )
		).toContain( 'page=bbai-account' );
		expect(
			screen
				.getByRole( 'link', { name: 'See plan options' } )
				.getAttribute( 'href' )
		).toContain( 'page=bbai-pricing' );
		expect(
			screen.getByText( 'Your licence key is on your account page.' )
		).toBeTruthy();
	} );

	it( 'prices appear only when the payload carries them', async () => {
		const e = ent( 'free' );
		e.plans = e.plans.map( ( p, i ) => ( {
			...p,
			price_usd_year: [ 0, 1, 2, 3 ][ i ],
		} ) );
		routes( e );
		await mount();
		expect( screen.getByText( 'Price a year' ) ).toBeTruthy();
	} );

	it( 'Check licence again posts and shows "No change."', async () => {
		const calls = routes( ent( 'free' ), {
			'POST /entitlements/refresh': {
				plan: 'free',
				label: 'BuddyBot Free',
				changed: false,
			},
		} );
		await mount();
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Check licence again' } )
			)
		);
		await waitFor( () =>
			expect( screen.getByText( 'No change.' ) ).toBeTruthy()
		);
		expect(
			calls.filter(
				( c ) =>
					c.method === 'POST' && c.route === '/entitlements/refresh'
			)
		).toHaveLength( 1 );
	} );

	it( 'Check licence again with a change shows one success toast and reloads the plan', async () => {
		let n = 0;
		const calls = routes( ent( 'free' ), {
			'GET /entitlements': () =>
				n++ === 0 ? ent( 'free' ) : ent( 'pro' ),
			'POST /entitlements/refresh': {
				plan: 'pro',
				label: 'BuddyBot Pro',
				changed: true,
			},
		} );
		await mount();
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Check licence again' } )
			)
		);
		await waitFor( () =>
			expect( snackbars( 'Plan updated to BuddyBot Pro' ) ).toBe( 1 )
		);
		await waitFor( () =>
			expect(
				screen.getAllByText( 'BuddyBot Pro' ).length
			).toBeGreaterThan( 0 )
		);
		expect(
			calls.filter(
				( c ) => c.method === 'GET' && c.route === '/entitlements'
			).length
		).toBe( 2 );
	} );

	it( 'a failed check says what to do and the page stays usable', async () => {
		routes( ent( 'free' ), {
			'POST /entitlements/refresh': {
				reject: {
					code: 'bbai_rate_limited',
					message: 'Too many requests.',
					data: { status: 429 },
				},
			},
		} );
		await mount();
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Check licence again' } )
			)
		);
		await waitFor( () =>
			expect(
				screen.getByText( /couldn't check your licence/ )
			).toBeTruthy()
		);
	} );

	it( 'plan-change toast: once, on page load, from /entitlements plan_toast', async () => {
		routes(
			ent( 'pro', {
				plan_toast: {
					plan: 'pro',
					message: 'Plan updated to BuddyBot Pro',
				},
			} )
		);
		await mount();
		await waitFor( () =>
			expect( snackbars( 'Plan updated to BuddyBot Pro' ) ).toBe( 1 )
		);
	} );

	it( 'no control in the Plans section is disabled or greyed for a plan reason', async () => {
		routes( ent( 'free' ) );
		const r = await mount();
		const panel = r.container.querySelector( '#bbai-settings-panel' );
		expect(
			panel.querySelectorAll( '[disabled], [aria-disabled="true"]' )
		).toHaveLength( 0 );
	} );

	it( 'is not offered without manage_options', async () => {
		routes( ent( 'free' ) );
		await mount( {
			...ADMIN,
			caps: { manage: true, review: true, secrets: false },
		} );
		expect(
			screen.queryByRole( 'tab', { name: /Plan and licence/ } )
		).toBeNull();
	} );

	it( 'the table turns into cards at 782px by CSS (data labels on every cell)', async () => {
		routes( ent( 'free' ) );
		const r = await mount();
		const cells = r.container.querySelectorAll(
			'table.bbai-plans-table tbody td'
		);
		expect( cells.length ).toBeGreaterThan( 0 );
		cells.forEach( ( c ) =>
			expect( c.getAttribute( 'data-label' ) ).toBeTruthy()
		);
	} );
} );
