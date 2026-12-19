import apiFetch from '@wordpress/api-fetch';
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { mockRoutes, onboarding, renderWith } from '../../setup/test/helpers';
import { selectors } from '../../../store';
import Overview from '../Screen';
import { deltaChip, runBadge, timeUntil } from '../util';
import { num } from '../Insights';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );
window.scrollTo = jest.fn();

const DONE = onboarding( {
	consent: true,
	google: true,
	ai: true,
	finish: true,
} );
const IDLE = { id: 0, status: '', stage: '', next_scheduled_gmt: null };
const BOOT = {
	caps: { manage: true, review: true },
	adminUrl: 'https://example.test/wp-admin/',
	features: {},
};

function status( extra = {} ) {
	return {
		active_run: IDLE,
		pending_review: 0,
		usage: {
			suggestions: {
				used: 2,
				limit: 10,
				window_end_gmt: '2027-01-01 00:00:00',
			},
		},
		setup: { setup_complete: true, done: 7, total: 7 },
		...extra,
	};
}

const INSIGHTS = {
	kpis: {
		clicks_w0: 120,
		clicks_w1: 100,
		impressions_w0: 5000,
		impressions_w1: 4000,
		applied_30d: 3,
	},
	lists: {
		close_to_page_one: [
			{
				post_id: 5,
				post_title: 'Blue widget guide',
				edit_link: '/wp-admin/post.php?post=5&action=edit',
				query: 'blue widgets',
				position: 12.3,
				impressions: 90,
			},
		],
		losing_traffic: [ { post_id: 6, clicks_w0: 1, clicks_w1: 9 } ],
		competing_pages: [
			{
				query: 'secret phrase',
				post_ids: [ 5, 6 ],
				post_title: 'Blue widget guide',
				edit_link: null,
				related_post_title: '',
				related_edit_link: null,
			},
		],
	},
	generated_gmt: '2026-12-18 10:00:00',
};

function routes( extra = {} ) {
	return mockRoutes( {
		'GET /onboarding': DONE,
		'GET /status': status(),
		'GET /insights': INSIGHTS,
		'GET /dashboard': {
			status: {
				last_run: {
					id: 4,
					status: 'completed',
					finished_gmt: '2026-12-17 10:00:00',
				},
			},
		},
		'GET /connections': {
			google: [
				{
					method: 'sitekit',
					status: 'connected',
					active: [ 'gsc', 'ga4' ],
				},
			],
		},
		'GET /entitlements': { upgrade_url: '' },
		'GET /notices/unread-count': { count: 0 },
		'GET /notices': {
			json: () => Promise.resolve( [] ),
			headers: { get: () => null },
		},
		...extra,
	} );
}

function primaries( container ) {
	return container.querySelectorAll( '.is-primary' );
}

/**
 * Flushes late ariakit TabPanel / Popover state updates (they land after the first render and,
 * under load, outside any act), then runs axe inside act so no update is left unwrapped.
 *
 * @param {Element} node Node to check.
 * @return {Promise<Object>} axe result.
 */
async function check( node ) {
	let res;
	await act( async () => {} );
	await act( async () => {
		res = await axe( node );
	} );
	return res;
}

afterEach( () => {
	jest.useRealTimers();
	apiFetch.mockReset();
	Object.defineProperty( document, 'visibilityState', {
		value: 'visible',
		configurable: true,
	} );
} );

describe( 'overview', () => {
	it( 'has exactly one primary button: Review n suggestions', async () => {
		routes( { 'GET /status': status( { pending_review: 3 } ) } );
		const { container } = renderWith( Overview, BOOT );
		await screen.findByText( 'Review 3 suggestions' );
		await screen.findByText( 'blue widgets' );
		// Flush late TabPanel (ariakit) state updates; timing dependent under load (WP-18d).
		await act( async () => {} );
		expect( primaries( container ).length ).toBe( 1 );
		expect(
			screen
				.getByText( 'Review 3 suggestions' )
				.closest( 'a' )
				.getAttribute( 'href' )
		).toContain( 'page=bbai-review' );
		expect( await check( container ) ).toHaveNoViolations();
	} );

	it( 'zero pending: Run BuddyBot now is the one primary and runs after a dry-run confirm', async () => {
		const calls = routes( {
			'POST /runs': ( o ) =>
				o.data.mode === 'dry_run'
					? {
							estimate_id: 'est_abc',
							levels: {
								balanced: {
									low_micros: 1000000,
									max_micros: 3000000,
								},
							},
						}
					: { id: 9 },
		} );
		const { container } = renderWith( Overview, BOOT );
		const run = await screen.findByRole( 'button', {
			name: 'Run BuddyBot now',
		} );
		await screen.findByText( 'blue widgets' );
		// Flush late TabPanel (ariakit) state updates; timing dependent under load (WP-18d).
		await act( async () => {} );
		expect( primaries( container ).length ).toBe( 1 );
		fireEvent.click( run );
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Run now' } )
		);
		await waitFor( () =>
			expect(
				calls.some(
					( c ) => c.route === '/runs' && c.data.mode === 'analysis'
				)
			).toBe( true )
		);
		expect( calls.find( ( c ) => c.route === '/runs' ).data.mode ).toBe(
			'dry_run'
		);
		// JOB-051: the confirmed run carries the estimate_id of the dry run.
		expect(
			calls.find(
				( c ) => c.route === '/runs' && c.data.mode === 'analysis'
			).data.estimate_id
		).toBe( 'est_abc' );
	} );

	it( 'a locked flag from the server shows the sentence even when the boot says the feature is on', async () => {
		routes( {
			'GET /insights': {
				...INSIGHTS,
				locked: { losing_traffic: true, competing_pages: true },
			},
		} );
		renderWith( Overview, {
			...BOOT,
			features: {
				'detector.content_decay': true,
				'detector.cannibalisation': true,
			},
		} );
		await screen.findByText(
			'Competing-page checks are part of the Pro plan.'
		);
		fireEvent.click(
			screen.getByRole( 'tab', { name: 'Losing traffic' } )
		);
		expect(
			await screen.findByText(
				'Checks for pages losing traffic are part of the Plus plan.'
			)
		).toBeTruthy();
	} );

	it( 'gated sections show the sentence and no rows', async () => {
		routes();
		renderWith( Overview, BOOT );
		await screen.findByText(
			'Competing-page checks are part of the Pro plan.'
		);
		expect( screen.queryByText( /secret phrase/ ) ).toBeNull();
		fireEvent.click(
			screen.getByRole( 'tab', { name: 'Losing traffic' } )
		);
		await screen.findByText(
			'Checks for pages losing traffic are part of the Plus plan.'
		);
		expect( screen.queryByText( /down from/ ) ).toBeNull();
	} );

	it( 'shows rows when the plan includes the features', async () => {
		routes();
		renderWith( Overview, {
			...BOOT,
			features: {
				'detector.content_decay': true,
				'detector.cannibalisation': true,
			},
		} );
		await screen.findByText( /secret phrase/ );
		// H-21: titles linked to edit links, never "Post #id" when a title exists.
		expect(
			screen
				.getByRole( 'link', { name: 'Blue widget guide' } )
				.getAttribute( 'href' )
		).toBe( '/wp-admin/post.php?post=5&action=edit' );
		expect( screen.queryByText( 'Post #5' ) ).toBeNull();
		expect(
			screen.getByText(
				'"secret phrase": posts Blue widget guide, A post you can\'t view'
			)
		).toBeTruthy();
		expect(
			screen
				.getByRole( 'link', { name: 'See results' } )
				.getAttribute( 'href' )
		).toBe(
			'https://example.test/wp-admin/admin.php?page=bbai-review&view=results'
		);
		fireEvent.click(
			screen.getByRole( 'tab', { name: 'Losing traffic' } )
		);
		expect(
			await screen.findByText( '1 clicks, down from 9' )
		).toBeTruthy();
		expect( screen.getByText( "A post you can't view" ) ).toBeTruthy();
	} );

	it( 'Plus plan (D-127 boot keys): decay rows, competing stays gated', async () => {
		routes();
		renderWith( Overview, {
			...BOOT,
			plan: { key: 'plus', label: 'plus' },
			features: {
				'detector.content_decay': true,
				'detector.cannibalisation': false,
			},
		} );
		await screen.findByText(
			'Competing-page checks are part of the Pro plan.'
		);
		fireEvent.click(
			screen.getByRole( 'tab', { name: 'Losing traffic' } )
		);
		expect(
			await screen.findByText( '1 clicks, down from 9' )
		).toBeTruthy();
		expect(
			screen.queryByText(
				'Checks for pages losing traffic are part of the Plus plan.'
			)
		).toBeNull();
	} );

	it( 'KPI shows a delta chip, no fake trend line, and a text summary', async () => {
		routes();
		const { container } = renderWith( Overview, BOOT );
		await screen.findByText(
			/Clicks: 120 in the last 28 days, 100 in the 28 days before\. 20 up on the previous 28 days/
		);
		// Only two totals exist (no daily series), so no sparkline is drawn (DQ-15).
		expect(
			container.querySelector( '.bbai-kpi svg[role="img"]' )
		).toBeNull();
		const chips = container.querySelectorAll( '.bbai-delta' );
		expect( chips ).toHaveLength( 2 );
		expect( chips[ 0 ].textContent ).toBe( '20%' );
		expect( chips[ 0 ].className ).toContain( 'is-good' );
		expect( chips[ 0 ].getAttribute( 'aria-hidden' ) ).toBe( 'true' );
	} );

	it( 'KPI weekly sparklines: accessible name with first and last value, "weekly" label, nothing under 3 points (DQ-15)', async () => {
		routes( {
			'GET /insights': {
				...INSIGHTS,
				kpis: {
					...INSIGHTS.kpis,
					clicks_weekly: [ 80, 95, 1000, 120 ],
					impressions_weekly: [ 4000, 5000 ],
				},
			},
		} );
		const { container } = renderWith( Overview, BOOT );
		await screen.findByText( /Clicks: 120 in the last 28 days/ );
		const imgs = container.querySelectorAll( '.bbai-kpi svg[role="img"]' );
		expect( imgs ).toHaveLength( 1 );
		expect( imgs[ 0 ].getAttribute( 'aria-label' ) ).toBe(
			'Weekly Clicks over the last 4 weeks: from 80 to 120.'
		);
		expect(
			container.querySelectorAll( '.bbai-kpi__trend-label' )
		).toHaveLength( 1 );
		expect(
			container.querySelector( '.bbai-kpi__trend-label' ).textContent
		).toBe( 'weekly' );
		expect( imgs[ 0 ].getAttribute( 'width' ) ).toBe( '100%' );
		// "Fit" scaling: the lowest value sits at the bottom, the highest at the top.
		const ys = imgs[ 0 ]
			.querySelector( 'polyline' )
			.getAttribute( 'points' )
			.split( ' ' )
			.map( ( p ) => Number( p.split( ',' )[ 1 ] ) );
		expect( Math.max( ...ys ) ).toBe( 30 );
		expect( Math.min( ...ys ) ).toBe( 2 );
		expect( await check( container ) ).toHaveNoViolations();
	} );

	it( 'KPI weekly series is tolerated when missing or malformed', async () => {
		routes( {
			'GET /insights': {
				...INSIGHTS,
				kpis: {
					...INSIGHTS.kpis,
					clicks_weekly: 'x',
					impressions_weekly: [ 1, null, 'a', 3 ],
				},
			},
		} );
		const { container } = renderWith( Overview, BOOT );
		await screen.findByText( /Clicks: 120 in the last 28 days/ );
		expect(
			container.querySelector( '.bbai-kpi svg[role="img"]' )
		).toBeNull();
	} );

	it( 'status cards: run badges and short relative times (DQ-17)', async () => {
		const soon = new Date( Date.now() + 3 * 3600 * 1000 + 60000 )
			.toISOString()
			.slice( 0, 19 )
			.replace( 'T', ' ' );
		routes( {
			'GET /status': status( {
				active_run: { ...IDLE, next_scheduled_gmt: soon },
			} ),
		} );
		const { container } = renderWith( Overview, BOOT );
		expect( await screen.findByText( 'Completed' ) ).toBeTruthy();
		expect( screen.getByText( 'Scheduled' ) ).toBeTruthy();
		expect( screen.getByText( 'In 3 hours' ) ).toBeTruthy();
		expect( screen.getByText( /Run #4/ ) ).toBeTruthy();
		expect( container.textContent ).not.toMatch( /ended/ );
		expect( await check( container ) ).toHaveNoViolations();
	} );

	it( 'runBadge and timeUntil', () => {
		expect( runBadge( 'failed' ) ).toEqual( {
			status: 'fail',
			label: 'Failed',
		} );
		expect( runBadge( 'completed_with_errors' ).status ).toBe( 'warn' );
		expect( runBadge( 'cancelled' ).status ).toBe( 'off' );
		const now = Date.parse( '2026-12-18T10:00:00Z' );
		expect( timeUntil( '2026-12-18 10:30:00', now ) ).toBe(
			'In 30 minutes'
		);
		expect( timeUntil( '2026-12-20 10:00:00', now ) ).toBe( 'In 2 days' );
		expect( timeUntil( '2026-12-17 10:00:00', now ) ).toBe( '' );
	} );

	it( 'holds the body until status, insights, dashboard and connections answer (DQ-21)', async () => {
		let release;
		const late = new Promise( ( r ) => {
			release = r;
		} );
		routes( { 'GET /dashboard': () => late } );
		const { container } = renderWith( Overview, BOOT );
		await waitFor( () =>
			expect( container.querySelector( '.bbai-skeleton' ) ).toBeTruthy()
		);
		await act( async () => {
			await new Promise( ( r ) => setTimeout( r, 20 ) );
		} );
		expect( container.querySelector( '.bbai-row--status' ) ).toBeNull();
		expect( container.querySelector( '.bbai-row--kpis' ) ).toBeNull();
		await act( async () => {
			release( { status: { last_run: null } } );
		} );
		await waitFor( () =>
			expect( container.querySelector( '.bbai-row--kpis' ) ).toBeTruthy()
		);
		expect( container.querySelector( '.bbai-row--status' ) ).toBeTruthy();
	} );

	it( 'deltaChip: tone, percent and no percent without a base', () => {
		expect( deltaChip( 90, 100 ) ).toEqual( {
			pct: 10,
			tone: 'bad',
			up: false,
		} );
		expect( deltaChip( 5, 5 ) ).toEqual( {
			pct: 0,
			tone: 'same',
			up: false,
		} );
		expect( deltaChip( 5, 0 ).pct ).toBeNull();
		expect( deltaChip( 8, 10, true ).tone ).toBe( 'good' );
		expect( deltaChip( 3676, 4784 ).pct ).toBe( 23.2 );
	} );

	it( 'no-data state, partial GA4 and error states are accessible', async () => {
		routes( {
			'GET /insights': { kpis: {}, lists: {}, generated_gmt: '' },
			'GET /dashboard': { status: { last_run: null } },
		} );
		let r = renderWith( Overview, BOOT );
		await screen.findByText( 'No Google data yet' );
		expect( await check( r.container ) ).toHaveNoViolations();
		r.unmount();

		routes( {
			'GET /connections': {
				google: [
					{
						method: 'sitekit',
						status: 'connected',
						active: [ 'gsc' ],
					},
				],
			},
		} );
		r = renderWith( Overview, BOOT );
		const ga4 = await screen.findAllByText(
			/Google Analytics 4 isn't connected/
		);
		// DQ-20: a muted line in the KPI head with the data age, not a notice box.
		const head = ga4[ 0 ].closest( '.bbai-kpis-head' );
		expect( head ).not.toBeNull();
		expect( head.querySelector( '.bbai-age' ) ).not.toBeNull();
		expect( ga4[ 0 ].closest( '.components-notice' ) ).toBeNull();
		expect( await check( r.container ) ).toHaveNoViolations();
		r.unmount();

		routes( {
			'GET /connections': {
				google: [
					{
						method: 'sitekit',
						status: 'needs_reauth',
						active: [ 'gsc' ],
					},
				],
			},
			'GET /insights': { reject: { code: 'x', message: 'Boom' } },
		} );
		r = renderWith( Overview, BOOT );
		await screen.findByText( 'Reconnect Google' );
		await screen.findAllByText( "Couldn't load your Google numbers." );
		expect( await check( r.container ) ).toHaveNoViolations();
	} );

	it( 'setup line shows n of 7 for users who see the overview before setup ends', async () => {
		routes( {
			'GET /status': status( {
				setup: { setup_complete: false, done: 3, total: 7 },
			} ),
		} );
		renderWith( Overview, { ...BOOT, caps: { review: true } } );
		expect(
			await screen.findByText( /Setup: 3 of 7 steps done\./ )
		).toBeTruthy();
	} );

	it( 'failure banner offers Retry run', async () => {
		const calls = routes( {
			'GET /dashboard': {
				status: {
					last_run: { id: 7, status: 'failed', finished_gmt: null },
				},
			},
		} );
		renderWith( Overview, BOOT );
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Retry run' } )
		);
		await waitFor( () =>
			expect(
				calls.some( ( c ) => c.route === '/runs/7/retry-failed' )
			).toBe( true )
		);
	} );

	it( 'cancel asks first and sends keep_ready', async () => {
		const calls = routes( {
			'GET /status': status( {
				active_run: {
					id: 5,
					status: 'running',
					stage: 'plan',
					jobs_done: 1,
					jobs_total: 4,
				},
			} ),
		} );
		renderWith( Overview, BOOT );
		await screen.findByText( /Stage 5 of 8: Planning changes\./ );
		fireEvent.click( screen.getByRole( 'button', { name: 'Stop run' } ) );
		const dialog = await screen.findByRole( 'dialog' );
		expect( calls.some( ( c ) => c.route === '/runs/5/cancel' ) ).toBe(
			false
		);
		fireEvent.click( dialog.querySelector( '.is-destructive' ) );
		await waitFor( () => {
			const c = calls.find( ( x ) => x.route === '/runs/5/cancel' );
			expect( c && c.data ).toEqual( { keep_ready: true } );
		} );
	} );

	it( 'polling stops while the tab is hidden', async () => {
		jest.useFakeTimers();
		const calls = routes( {
			'GET /status': status( {
				active_run: {
					id: 5,
					status: 'running',
					stage: 'plan',
					jobs_done: 1,
					jobs_total: 4,
				},
			} ),
		} );
		renderWith( Overview, BOOT );
		await screen.findByText( /Stage 5 of 8/ );
		const count = () =>
			calls.filter( ( c ) => c.route === '/status' ).length;
		const before = count();
		await act( async () => jest.advanceTimersByTime( 5100 ) );
		expect( count() ).toBe( before + 1 );
		Object.defineProperty( document, 'visibilityState', {
			value: 'hidden',
			configurable: true,
		} );
		await act( async () => {
			document.dispatchEvent( new Event( 'visibilitychange' ) );
		} );
		const hidden = count();
		await act( async () => jest.advanceTimersByTime( 30000 ) );
		expect( count() ).toBe( hidden );
		Object.defineProperty( document, 'visibilityState', {
			value: 'visible',
			configurable: true,
		} );
	} );
} );

describe( 'opportunities numbers (DQ-18)', () => {
	it( 'formats with separators and right-aligns numeric cells', async () => {
		expect( num( 23436 ) ).toBe( ( 23436 ).toLocaleString() );
		expect( num( 'x' ) ).toBe( '0' );
		routes();
		renderWith( Overview, BOOT );
		const cell = await screen.findByText( 'blue widgets' );
		const tds = cell.closest( 'tr' ).querySelectorAll( 'td.num' );
		expect( tds ).toHaveLength( 4 );
		expect(
			screen.getByRole( 'columnheader', { name: 'Impressions' } )
				.className
		).toContain( 'num' );
	} );

	it( 'Close to page one: Clicks and Estimated extra clicks columns, query over page, potential hidden at 0 (DQ-18)', async () => {
		const row = ( id, extra ) => ( {
			post_id: id,
			post_title: `Post ${ id }`,
			edit_link: `/wp-admin/post.php?post=${ id }&action=edit`,
			query: `phrase ${ id }`,
			position: 12.3,
			impressions: 5000,
			clicks: 40,
			...extra,
		} );
		routes( {
			'GET /insights': {
				...INSIGHTS,
				lists: {
					...INSIGHTS.lists,
					close_to_page_one: [
						row( 5, { potential: 1460 } ),
						row( 6, { potential: 0 } ),
					],
				},
			},
		} );
		const { container } = renderWith( Overview, BOOT );
		const cell = await screen.findByText( 'phrase 5' );
		const heads = screen
			.getAllByRole( 'columnheader' )
			.map( ( h ) => h.textContent );
		expect( heads ).toEqual( [
			'Search phrase and page',
			'Position',
			'Impressions',
			'Clicks',
			'Estimated extra clicks',
		] );
		const td = cell.closest( 'td' );
		expect( td.querySelector( '.bbai-opps__page' ).textContent ).toBe(
			'Post 5'
		);
		expect(
			[ ...cell.closest( 'tr' ).querySelectorAll( 'td.num' ) ].map(
				( t ) => t.textContent
			)
		).toEqual( [
			( 12.3 ).toLocaleString(),
			( 5000 ).toLocaleString(),
			'40',
			( 1460 ).toLocaleString(),
		] );
		const zero = screen.getByText( 'phrase 6' ).closest( 'tr' );
		expect( zero.querySelectorAll( 'td.num' )[ 3 ].textContent ).toBe( '' );
		expect(
			screen.getByText( /rough guess at what a page-one spot/ )
		).toBeTruthy();
		expect( await check( container ) ).toHaveNoViolations();
	} );
} );

describe( 'needs you task cards (DQ-19)', () => {
	it( 'renders task cards with a count and no type tag', async () => {
		const task = {
			id: 7,
			type: 'manual_task',
			group: 'needs_you',
			title: 'Replace the hero image',
			body: 'BuddyBot cannot replace images.',
			read: false,
			done: false,
			steps: [],
			created_gmt: '2026-12-15 10:00:00',
		};
		routes( {
			'GET /notices': {
				json: () => Promise.resolve( [ task ] ),
				headers: { get: () => '1' },
			},
		} );
		const { container } = renderWith( Overview, BOOT );
		const title = await screen.findByText(
			'Replace the hero image',
			{},
			{ timeout: 10000 }
		);
		const card = title.closest( 'li' );
		expect( card.className ).toContain( 'bbai-notice--task' );
		expect( card.querySelector( '.bbai-notice__type' ) ).toBeNull();
		expect(
			container.querySelector( '.bbai-needs .bbai-count' ).textContent
		).toBe( '1' );
		expect( screen.getByText( '1 task' ) ).toBeTruthy();
		// Late tab-panel updates land inside act (flaked under full-suite load).
		expect(
			await check( container.querySelector( '.bbai-needs' ) )
		).toHaveNoViolations();
	}, 30000 );
} );

describe( 'store isRunActive (D-126)', () => {
	it( 'is false for the id-0 placeholder and true for a running run', () => {
		const s = ( run ) => ( { status: { data: { active_run: run } } } );
		const { isRunActive } = selectors;
		expect( isRunActive( s( IDLE ) ) ).toBe( false );
		expect( isRunActive( s( { id: 3, status: 'running' } ) ) ).toBe( true );
		expect( isRunActive( s( { id: 3, status: 'failed' } ) ) ).toBe( false );
	} );
} );
