import {
	act,
	configure,
	fireEvent,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import Screen from '../Screen';
import { mockRoutes, renderWith } from '../../setup/test/helpers';
import { ACTIONS, actionLabel, scopeText } from '../History';
import { kindLabel, pairText, trendText, viewRows } from '../Results';
import { exportError } from '../ExportButton';
import { postText } from '../../../shell/PostLink';

// D-158: generous async limits so axe and findBy* do not flake under full-suite load.
configure( { asyncUtilTimeout: 10000 } );
jest.setTimeout( 30000 );

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
expect.extend( toHaveNoViolations );

// saveBlob clicks a blob: link; jsdom cannot navigate. Snackbars call scrollTo (as 18e).
beforeAll( () => {
	window.scrollTo = jest.fn();
	jest.spyOn(
		window.HTMLAnchorElement.prototype,
		'click'
	).mockImplementation( () => {} );
} );

const BOOT = { caps: { manage: true, review: true }, adminUrl: '/wp-admin/' };
const CAUTION =
	"Search results change for many reasons. This compares before and after. It doesn't prove the change made the difference.";

function resp( body, headers = {} ) {
	return {
		json: () => Promise.resolve( body ),
		headers: { get: ( k ) => ( k in headers ? headers[ k ] : null ) },
	};
}

function outcome( id, extra = {} ) {
	return {
		suggestion_id: id,
		verdict: 'improved',
		change_kind: 'title_meta',
		before: { clicks: 10, impressions: 100, ctr: 0.1, position: 14.2 },
		after: { clicks: 30, impressions: 150, ctr: 0.2, position: 9.1 },
		site_trend_pct: 3.2,
		queries: 2,
		confounders: [],
		measured_gmt: '2026-12-01 10:00:00',
		type: 'edit_existing',
		post_id: 40 + id,
		post_title: `Widget guide ${ id }`,
		edit_link: `/wp-admin/post.php?post=${ 40 + id }&action=edit`,
		...extra,
	};
}

const OUTCOMES = [
	outcome( 1 ),
	outcome( 2, {
		verdict: 'declined',
		change_kind: 'mystery',
		after: { clicks: 5, impressions: 90, ctr: 0.05, position: 18 },
		site_trend_pct: -2,
		post_title: '',
		edit_link: null,
	} ),
	outcome( 3, {
		verdict: 'flat',
		before: {},
		after: {},
		site_trend_pct: null,
	} ),
];

function hist( id, action, extra = {} ) {
	return {
		id,
		decided_gmt: '2026-12-10 09:00:00',
		action,
		type: 'edit_existing',
		user_id: id % 2 ? 2 : 3,
		user: id % 2 ? 'Asha' : 'Ravi',
		post_id: 70 + id,
		post_title: `Post ${ id }`,
		edit_link: `/wp-admin/post.php?post=${ 70 + id }&action=edit`,
		scope: '',
		verdict: '',
		...extra,
	};
}

const HISTORY = [
	hist( 1, 'applied', { scope: '3/3', verdict: 'improved' } ),
	hist( 2, 'partial', { scope: '2/5' } ),
	hist( 3, 'task_done', { type: 'manual_task' } ),
	hist( 4, 'discarded', { scope: 'idea:not_relevant' } ),
	hist( 5, 'discarded', { scope: 'permanent:off_brand' } ),
	hist( 6, 'regenerated' ),
	hist( 7, 'undone', { post_title: '', edit_link: null } ),
];

function routes( extra = {} ) {
	return mockRoutes( {
		'GET /status': { active_run: null, pending_review: 0 },
		'GET /ui-state': { v: 1 },
		'GET /suggestions': resp( [], { 'X-WP-Total': '0' } ),
		'GET /outcomes': resp(
			{ summary: [ 'Title changes: 1 of 2 improved.' ], rows: OUTCOMES },
			{ 'X-WP-Total': '30' }
		),
		'GET /history': resp( HISTORY, { 'X-WP-Total': '7' } ),
		...extra,
	} );
}

function setUrl( search ) {
	window.history.replaceState( null, '', '/wp-admin/admin.php' + search );
}

async function mount( boot = BOOT ) {
	const r = renderWith( () => <Screen />, boot );
	await act( async () => {} );
	await act( async () => {} );
	return r;
}

async function a11y( node ) {
	let res;
	await act( async () => {
		res = await axe( node );
	} );
	return res;
}

describe( 'results and history helpers', () => {
	it( 'position direction is in words; lower is better', () => {
		expect( pairText( OUTCOMES[ 0 ], 'position' ) ).toBe(
			'14.2 to 9.1 (up)'
		);
		expect( pairText( OUTCOMES[ 1 ], 'position' ) ).toBe(
			'14.2 to 18 (down)'
		);
		expect( pairText( OUTCOMES[ 0 ], 'ctr' ) ).toBe( '10% to 20%' );
		expect( pairText( OUTCOMES[ 2 ], 'clicks' ) ).toBeNull();
		expect( trendText( 3.2 ) ).toBe( 'up 3.2%' );
		expect( trendText( -2 ) ).toBe( 'down 2%' );
		expect( trendText( 0 ) ).toBe( 'no change' );
		expect( trendText( null ) ).toBeNull();
	} );

	it( 'unknown change kinds read "Other change"', () => {
		expect( kindLabel( 'title_meta' ) ).toBe( 'Title and description' );
		expect( kindLabel( 'mystery' ) ).toBe( 'Other change' );
	} );

	it( 'verdict sort and change kind filter work within the page', () => {
		const f = { kind: '', sort: 'verdict' };
		expect( viewRows( OUTCOMES, f ).map( ( r ) => r.verdict ) ).toEqual( [
			'improved',
			'flat',
			'declined',
		] );
		expect(
			viewRows( OUTCOMES, { kind: 'mystery', sort: 'newest' } )
		).toHaveLength( 1 );
	} );

	it( 'history has a label for every action', () => {
		ACTIONS.forEach( ( a ) => {
			expect( actionLabel( a ) ).not.toBe( 'Other decision' );
		} );
		expect( actionLabel( 'discarded', 'idea:x' ) ).toBe( 'Discarded' );
		expect( actionLabel( 'discarded', 'permanent:x' ) ).toBe(
			'Discarded permanently'
		);
		expect( scopeText( '2/5' ) ).toBe( '2 of 5 changes' );
	} );

	it( 'post text falls back without a title', () => {
		expect( postText( 'A', null, 4 ) ).toBe( 'A' );
		expect( postText( '', '/e', 4 ) ).toBe( 'Post #4' );
		expect( postText( '', null, 4 ) ).toBe( "A post you can't view" );
	} );

	it( '429 export text', () => {
		expect(
			exportError( {
				code: 'bbai_rate_limited',
				data: { status: 429 },
				message: 'x',
			} )
		).toBe( 'You can export 6 files an hour. Try again later.' );
	} );
} );

describe( 'results view', () => {
	beforeEach( () => {
		window.URL.createObjectURL = jest.fn( () => 'blob:x' );
		window.URL.revokeObjectURL = jest.fn();
	} );

	it( 'shows the caution, verdict words with icons, titles and cards labels', async () => {
		setUrl( '?page=bbai-review&view=results' );
		routes();
		const { container } = await mount();
		expect( screen.getByText( CAUTION ) ).toBeTruthy();
		expect(
			screen.getByText( 'Title changes: 1 of 2 improved.' )
		).toBeTruthy();
		const table = container.querySelector( '.bbai-results__table' );
		expect( table.querySelector( 'caption' ) ).not.toBeNull();
		const improved = within( table ).getByText( 'Improved' );
		expect(
			improved.querySelector( 'svg, .dashicon, .dashicons' )
		).not.toBeNull();
		expect( within( table ).getByText( 'Declined' ) ).toBeTruthy();
		expect(
			within( table )
				.getByRole( 'link', { name: 'Widget guide 1' } )
				.getAttribute( 'href' )
		).toBe( '/wp-admin/post.php?post=41&action=edit' );
		expect(
			within( table ).getByText( "A post you can't view" )
		).toBeTruthy();
		expect( within( table ).getByText( '14.2 to 9.1 (up)' ) ).toBeTruthy();
		expect( within( table ).getByText( 'Other change' ) ).toBeTruthy();
		expect(
			within( table ).getAllByText( 'no data' ).length
		).toBeGreaterThan( 0 );
		table.querySelectorAll( 'tbody td' ).forEach( ( td ) => {
			expect( td.getAttribute( 'data-label' ) ).toBeTruthy();
		} );
		expect( container.textContent ).not.toMatch(
			new RegExp(
				[ 'cau' + 'sed', 'thanks' + ' to', 'because' + ' of' ].join(
					'|'
				),
				'i'
			)
		);
		expect(
			screen
				.getByRole( 'link', { name: 'Results' } )
				.getAttribute( 'aria-current' )
		).toBe( 'page' );
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'filter row has no per-field help; one muted note sits under the row (WP-QA-d12)', async () => {
		setUrl( '?page=bbai-review&view=results' );
		routes();
		const { container } = await mount();
		const row = container.querySelector( '.bbai-filters' );
		expect(
			row.querySelector( '.components-base-control__help' )
		).toBeNull();
		const note = container.querySelector( '.bbai-filters__note' );
		expect( note ).not.toBeNull();
		expect( note.previousElementSibling ).toBe( row );
		expect( row.contains( note ) ).toBe( false );
	}, 30000 );

	it( 'filters change the query and the URL', async () => {
		setUrl( '?page=bbai-review&view=results' );
		const calls = routes();
		await mount();
		fireEvent.change( screen.getByLabelText( 'Verdict' ), {
			target: { value: 'declined' },
		} );
		await act( async () => {} );
		fireEvent.change( screen.getByLabelText( 'From' ), {
			target: { value: '2026-11-01' },
		} );
		await act( async () => {} );
		const last = calls.filter( ( c ) => c.route === '/outcomes' ).pop();
		expect( last.path ).toMatch( /verdict=declined/ );
		expect( last.path ).toMatch( /from=2026-11-01/ );
		expect( last.path ).toMatch( /per_page=25/ );
		expect( window.location.search ).toMatch( /verdict=declined/ );
		expect( window.location.search ).toMatch( /from=2026-11-01/ );
		fireEvent.change( screen.getByLabelText( 'Sort by' ), {
			target: { value: 'oldest' },
		} );
		await act( async () => {} );
		expect(
			calls.filter( ( c ) => c.route === '/outcomes' ).pop().path
		).toMatch( /order=asc/ );
	} );

	it( 'loading, empty and error states', async () => {
		setUrl( '?page=bbai-review&view=results' );
		let resolve;
		routes( {
			'GET /outcomes': () =>
				new Promise( ( r ) => {
					resolve = r;
				} ),
		} );
		const { container } = await mount();
		expect(
			container.querySelector( '[aria-busy="true"]' )
		).not.toBeNull();
		expect( screen.getByText( CAUTION ) ).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
		await act( async () => {
			resolve( resp( { summary: [], rows: [] }, { 'X-WP-Total': '0' } ) );
		} );
		expect(
			screen.getByText(
				'No results yet. BuddyBot measures each applied change about 31 days later.'
			)
		).toBeTruthy();
		expect( screen.getByText( CAUTION ) ).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'error shows Retry that loads again', async () => {
		setUrl( '?page=bbai-review&view=results' );
		let fail = true;
		const calls = routes( {
			'GET /outcomes': () =>
				fail
					? { reject: { code: 'x', message: 'Could not load.' } }
					: resp(
							{ summary: [], rows: OUTCOMES },
							{ 'X-WP-Total': '3' }
						),
		} );
		const { container } = await mount();
		expect( screen.getByText( 'Could not load.' ) ).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
		fail = false;
		fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		await act( async () => {} );
		await act( async () => {} );
		expect( calls.filter( ( c ) => c.route === '/outcomes' ) ).toHaveLength(
			2
		);
		expect( screen.getByText( 'Widget guide 1' ) ).toBeTruthy();
	} );

	it( 'export sends kind and dates, saves a blob, keeps the body out of the store', async () => {
		setUrl(
			'?page=bbai-review&view=results&from=2026-10-01&to=2026-11-30'
		);
		const secret = 'CSV-BODY-SECRET';
		const calls = routes( {
			'GET /reports/export': {
				blob: () => Promise.resolve( secret ),
				headers: {
					get: () =>
						'attachment; filename="bbai-outcomes-20261219.csv"',
				},
			},
		} );
		const { registry } = await mount();
		fireEvent.click( screen.getByRole( 'button', { name: 'Export CSV' } ) );
		await act( async () => {} );
		await act( async () => {} );
		const call = calls.find( ( c ) => c.route === '/reports/export' );
		expect( call.path ).toMatch( /kind=outcomes/ );
		expect( call.path ).toMatch( /from=2026-10-01/ );
		expect( call.path ).toMatch( /to=2026-11-30/ );
		expect( window.URL.createObjectURL ).toHaveBeenCalledWith( secret );
		const state = registry.select( 'bbai' );
		expect( JSON.stringify( state.getOutcomes() ) ).not.toContain( secret );
		expect( JSON.stringify( state.getHistory() ) ).not.toContain( secret );
	} );

	it( 'export 429 shows the hourly limit', async () => {
		setUrl( '?page=bbai-review&view=results' );
		routes( {
			'GET /reports/export': {
				reject: {
					json: () =>
						Promise.resolve( {
							code: 'bbai_rate_limited',
							message: 'Too many.',
							data: { status: 429 },
						} ),
				},
			},
		} );
		await mount();
		fireEvent.click( screen.getByRole( 'button', { name: 'Export CSV' } ) );
		await waitFor( () =>
			expect(
				screen.getByText(
					'You can export 6 files an hour. Try again later.'
				)
			).toBeTruthy()
		);
	} );

	it( 'the export privacy statement is visible text, not a tooltip (R-60)', async () => {
		setUrl( '?page=bbai-review&view=results' );
		routes();
		await mount();
		const note = screen.getByText(
			'Downloads a spreadsheet of this list. It has no passwords, keys or article text.'
		);
		expect( note.tagName ).toBe( 'P' );
		const button = screen.getByRole( 'button', { name: 'Export CSV' } );
		expect( button.getAttribute( 'title' ) ).toBeNull();
		expect( button.getAttribute( 'aria-describedby' ) ).toBe( note.id );
	} );

	it( 'export is hidden without manage', async () => {
		setUrl( '?page=bbai-review&view=results' );
		routes();
		await mount( {
			caps: { manage: false, review: true },
			adminUrl: '/wp-admin/',
		} );
		expect(
			screen.queryByRole( 'button', { name: 'Export CSV' } )
		).toBeNull();
		expect( screen.getByText( CAUTION ) ).toBeTruthy();
	} );
} );

describe( 'history view', () => {
	it( 'lists every action with labels, titles and a caption', async () => {
		setUrl( '?page=bbai-review&view=history' );
		routes();
		const { container } = await mount();
		const table = container.querySelector( '.bbai-history__table' );
		expect( table.querySelector( 'caption' ) ).not.toBeNull();
		[
			'Applied',
			'Partly applied',
			'Task done',
			'Discarded',
			'Discarded permanently',
			'Asked for a new version',
			'Undone',
		].forEach( ( label ) =>
			expect( within( table ).getByText( label ) ).toBeTruthy()
		);
		expect( within( table ).getByText( '3 of 3 changes' ) ).toBeTruthy();
		expect(
			within( table )
				.getByRole( 'link', { name: 'Post 1' } )
				.getAttribute( 'href' )
		).toBe( '/wp-admin/post.php?post=71&action=edit' );
		expect(
			within( table ).getByText( "A post you can't view" )
		).toBeTruthy();
		expect( within( table ).getByText( 'Improved' ) ).toBeTruthy();
		table.querySelectorAll( 'tbody td' ).forEach( ( td ) => {
			expect( td.getAttribute( 'data-label' ) ).toBeTruthy();
		} );
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'user, action and date filters change the query and URL; per-page note', async () => {
		setUrl( '?page=bbai-review&view=history' );
		const calls = routes( {
			'GET /history': ( o ) =>
				/action=applied/.test( o.path )
					? resp( [ HISTORY[ 0 ] ], { 'X-WP-Total': '7' } )
					: resp( HISTORY, { 'X-WP-Total': '7' } ),
		} );
		await mount();
		const who = screen.getByLabelText( 'Who' );
		expect(
			within( who )
				.getAllByRole( 'option' )
				.map( ( o ) => o.textContent )
		).toEqual( [ 'Any', 'Asha', 'Ravi' ] );
		fireEvent.change( who, { target: { value: '3' } } );
		await act( async () => {} );
		fireEvent.change( screen.getByLabelText( 'Action' ), {
			target: { value: 'applied' },
		} );
		await act( async () => {} );
		fireEvent.change( screen.getByLabelText( 'To' ), {
			target: { value: '2026-12-15' },
		} );
		await act( async () => {} );
		const last = calls.filter( ( c ) => c.route === '/history' ).pop();
		expect( last.path ).toMatch( /user=3/ );
		expect( last.path ).toMatch( /action=applied/ );
		expect( last.path ).toMatch( /to=2026-12-15/ );
		expect( last.path ).toMatch( /per_page=50/ );
		expect( window.location.search ).toMatch( /haction=applied/ );
		expect(
			screen.getByText( 'Filters apply to this page only.' )
		).toBeTruthy();
	} );

	it( 'empty and export kind', async () => {
		setUrl( '?page=bbai-review&view=history' );
		window.URL.createObjectURL = jest.fn( () => 'blob:x' );
		const calls = routes( {
			'GET /history': resp( [], { 'X-WP-Total': '0' } ),
			'GET /reports/export': {
				blob: () => Promise.resolve( 'x' ),
				headers: { get: () => null },
			},
		} );
		const { container } = await mount();
		expect(
			screen.getByText(
				'No decisions yet. Everything you apply or discard appears here.'
			)
		).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
		fireEvent.click( screen.getByRole( 'button', { name: 'Export CSV' } ) );
		await act( async () => {} );
		expect(
			calls.find( ( c ) => c.route === '/reports/export' ).path
		).toMatch( /kind=history/ );
	} );

	it( 'nav switches views; list view exports suggestions', async () => {
		setUrl( '?page=bbai-review&view=list' );
		window.URL.createObjectURL = jest.fn( () => 'blob:x' );
		const calls = routes( {
			'GET /reports/export': {
				blob: () => Promise.resolve( 'x' ),
				headers: { get: () => null },
			},
		} );
		await mount();
		expect(
			screen.getByRole( 'navigation', { name: 'Review views' } )
		).toBeTruthy();
		fireEvent.click( screen.getByRole( 'button', { name: 'Export CSV' } ) );
		await act( async () => {} );
		expect(
			calls.find( ( c ) => c.route === '/reports/export' ).path
		).toMatch( /kind=suggestions/ );
		fireEvent.click( screen.getByRole( 'link', { name: 'History' } ) );
		await act( async () => {} );
		expect( window.location.search ).toMatch( /view=history/ );
		expect(
			screen.getByRole( 'heading', { name: 'History' } )
		).toBeTruthy();
	} );
} );
