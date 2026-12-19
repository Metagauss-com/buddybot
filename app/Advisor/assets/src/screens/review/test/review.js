import {
	act,
	configure,
	fireEvent,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { speak } from '@wordpress/a11y';
import Screen from '../Screen';
import { mockRoutes, renderWith } from '../../setup/test/helpers';
import {
	displayTitle,
	impactInfo,
	readArgs,
	listQuery,
	QUEUE_STATUSES,
} from '../util';
import { ignoreEvent } from '../useShortcuts';

// D-158: generous async limits so axe and findBy* do not flake under full-suite load.
configure( { asyncUtilTimeout: 10000 } );
jest.setTimeout( 30000 );

/*
 * Focusing a core Button with a label starts the 700 ms tooltip timer (TOOLTIP_DELAY); under
 * load the test outlives it and the tooltip update lands outside act (D-158 flake). Focus inside
 * act, then let the timer fire inside act.
 */
async function focusAndSettle( el ) {
	await act( async () => {
		el.focus();
	} );
}
async function settleTooltips() {
	await act( async () => {
		await new Promise( ( r ) => setTimeout( r, 800 ) );
	} );
}

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
expect.extend( toHaveNoViolations );

const BOOT = { caps: { manage: true, review: true }, adminUrl: '/wp-admin/' };

function row( id, extra = {} ) {
	return {
		id,
		run_id: 1,
		post_id: 10 + id,
		type: 'edit_existing',
		status: 'proposed',
		priority: 50,
		title: `Suggestion ${ id }`,
		needs_recheck: 0,
		created_gmt: '2026-12-18 10:00:00',
		...extra,
	};
}

const ROWS = [
	row( 1 ),
	row( 2, { type: 'new_post', status: 'needs_input', needs_recheck: 1 } ),
	row( 3, { type: 'manual_task', status: 'stale' } ),
];

function resp( body, headers = {} ) {
	return {
		json: () => Promise.resolve( body ),
		headers: { get: ( k ) => ( k in headers ? headers[ k ] : null ) },
	};
}

function routes( extra = {}, rows = ROWS, ui = { v: 1 } ) {
	return mockRoutes( {
		'GET /suggestions': ( o ) =>
			/per_page=1(&|$)/.test( o.path )
				? resp( rows.slice( 0, 1 ), {
						'X-WP-Total': String( rows.length ),
					} )
				: resp( rows, { 'X-WP-Total': String( rows.length ) } ),
		'GET /status': {
			active_run: null,
			pending_review: rows.filter( ( r ) =>
				[ 'proposed', 'needs_input' ].includes( r.status )
			).length,
		},
		'GET /ui-state': ui,
		'PUT /ui-state': ( o ) => ( { v: 1, ...o.data } ),
		...extra,
	} );
}

async function a11y( node ) {
	let res;
	await act( async () => {
		res = await axe( node );
	} );
	return res;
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

const key = ( k, target = document.body ) =>
	act( async () => {
		fireEvent.keyDown( target, { key: k } );
	} );

const urlArg = ( k ) => new URLSearchParams( window.location.search ).get( k );

describe( 'review screen', () => {
	beforeEach( () => {
		setUrl( '?page=bbai-review' );
		window.scrollTo = jest.fn();
		window.matchMedia = undefined;
		speak.mockClear();
	} );

	it( 'top bar: run state, budget meter and Run now for managers; status bar facts and key hints (DQ-31, DQ-35)', async () => {
		const calls = routes( {
			'GET /budget': {
				caps: { month_cap_micros: 10000000 },
				spent_month: 3420000,
			},
			'GET /connections': {
				google: [ { status: 'connected', active: [ 'gsc' ] } ],
				ai: [],
			},
		} );
		const { container } = await mount();
		await screen.findByRole( 'listbox' );
		const bar = container.querySelector( '.bbai-review-bar' );
		expect( within( bar ).getByText( 'No run in progress' ) ).toBeTruthy();
		expect(
			within( bar ).getByRole( 'meter', {
				name: '$3.42 of $10.00 monthly budget',
			} )
		).toBeTruthy();
		expect(
			within( bar ).getByRole( 'button', { name: 'Run BuddyBot now' } )
		).toBeTruthy();
		const status = container.querySelector( '.bbai-review__statusbar' );
		expect(
			within( status ).getByText( '34% of the monthly budget used' )
		).toBeTruthy();
		expect( within( status ).getByText( 'Google connected' ) ).toBeTruthy();
		expect(
			[ ...status.querySelectorAll( 'kbd' ) ].map(
				( k ) => k.textContent
			)
		).toEqual( [ 'j', 'k', 'a', 'd' ] );
		expect( calls.filter( ( c ) => c.route === '/budget' ) ).toHaveLength(
			1
		);
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'top bar for a reviewer without manage: no budget, no Run now, no extra requests', async () => {
		const calls = routes();
		const { container } = await mount( {
			caps: { review: true },
			adminUrl: '/wp-admin/',
		} );
		await screen.findByRole( 'listbox' );
		const bar = container.querySelector( '.bbai-review-bar' );
		expect( within( bar ).queryByRole( 'meter' ) ).toBeNull();
		expect( within( bar ).queryByRole( 'button' ) ).toBeNull();
		expect( calls.some( ( c ) => c.route === '/budget' ) ).toBe( false );
		expect( calls.some( ( c ) => c.route === '/connections' ) ).toBe(
			false
		);
	} );

	it( 'top bar shows the active run in words and hides Run now', async () => {
		routes( {
			'GET /status': {
				active_run: {
					id: 14,
					status: 'running',
					stage: 'plan',
					jobs_done: 4,
					jobs_total: 11,
				},
				pending_review: 2,
			},
		} );
		const { container } = await mount();
		await screen.findByRole( 'listbox' );
		const bar = container.querySelector( '.bbai-review-bar' );
		expect(
			within( bar ).getByText( 'Run #14: Planning changes, 4 of 11 jobs' )
		).toBeTruthy();
		expect( within( bar ).queryByRole( 'button' ) ).toBeNull();
	} );

	it( 'sends the default queue query and shows an accessible listbox', async () => {
		const calls = routes();
		const { container } = await mount();
		const box = await screen.findByRole( 'listbox' );
		const first = calls.find( ( c ) => c.route === '/suggestions' );
		QUEUE_STATUSES.forEach( ( s ) => expect( first.path ).toContain( s ) );
		expect( first.path ).toContain( 'orderby=priority' );
		expect( first.path ).toContain( 'order=desc' );
		expect( within( box ).getAllByRole( 'option' ) ).toHaveLength( 3 );
		expect( box.getAttribute( 'aria-activedescendant' ) ).toBe(
			'bbai-sug-1'
		);
		const chip = within( box ).getByText( 'Needs your input' );
		expect(
			chip.closest( '.bbai-chip' ).querySelector( '.dashicon, svg' )
		).toBeTruthy();
		expect( within( box ).getByText( 'Try again' ) ).toBeTruthy();
		expect( within( box ).getByText( 'Post changed' ) ).toBeTruthy();
		// DQ-28: position counts the whole queue; the status bar splits ready from refresh.
		expect( screen.getByText( '1 of 3 suggestions' ) ).toBeTruthy();
		const bar = container.querySelector( '.bbai-review__statusbar-item' );
		expect( bar.textContent ).toBe(
			'2 waiting for review, 1 needs a refresh'
		);
		expect( container.querySelector( '#bbai-review-canvas' ) ).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'j/k move and update suggestion with replaceState; ignored in inputs', async () => {
		routes();
		await mount();
		await screen.findByRole( 'listbox' );
		const spy = jest.spyOn( window.history, 'replaceState' );
		await key( 'j' );
		expect( urlArg( 'suggestion' ) ).toBe( '2' );
		expect( spy ).toHaveBeenCalled();
		await key( 'j' );
		await key( 'k' );
		expect( urlArg( 'suggestion' ) ).toBe( '2' );
		const input = document.createElement( 'input' );
		document.body.appendChild( input );
		await key( 'j', input );
		expect( urlArg( 'suggestion' ) ).toBe( '2' );
		input.remove();
		await act( async () => {
			fireEvent.keyDown( document.body, { key: 'j', ctrlKey: true } );
		} );
		expect( urlArg( 'suggestion' ) ).toBe( '2' );
		expect( ignoreEvent( { target: input, ctrlKey: false } ) ).toBe( true );
		spy.mockRestore();
	} );

	it( 'shortcuts are off when review.shortcuts is false', async () => {
		routes( {}, ROWS, { v: 1, review: { shortcuts: false } } );
		await mount();
		await screen.findByRole( 'listbox' );
		await key( 'j' );
		expect( urlArg( 'suggestion' ) ).toBe( '1' );
	} );

	it( '? lists only working keys', async () => {
		routes();
		const { container } = await mount();
		await screen.findByRole( 'listbox' );
		await key( '?' );
		const dialog = await screen.findByRole( 'dialog' );
		const keys = within( dialog )
			.getAllByText( ( _, el ) => el.tagName === 'KBD' )
			.map( ( k ) => k.textContent );
		expect( keys.sort() ).toEqual(
			[ '?', '[', 'a', 'd', 'j', 'k' ].sort()
		);
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( '[ toggles the list and saves list_open', async () => {
		const calls = routes();
		await mount();
		await screen.findByRole( 'listbox' );
		const btn = screen.getByRole( 'button', { name: 'Suggestion list' } );
		expect( btn.getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		await key( '[' );
		expect( screen.queryByRole( 'listbox' ) ).toBeNull();
		expect( btn.getAttribute( 'aria-pressed' ) ).toBe( 'false' );
		await waitFor(
			() => {
				const put = calls.find( ( c ) => c.method === 'PUT' );
				expect( put.data ).toEqual( {
					review: { list_open: false, sort: 'impact' },
				} );
			},
			{ timeout: 2000 }
		);
	} );

	it( 'no ui-state request while nothing changed', async () => {
		const calls = routes();
		await mount();
		await screen.findByRole( 'listbox' );
		await act( async () => new Promise( ( r ) => setTimeout( r, 700 ) ) );
		expect( calls.some( ( c ) => c.method === 'PUT' ) ).toBe( false );
	} );

	it( 'reload restores view, suggestion and filters; filters change query and URL', async () => {
		setUrl(
			'?page=bbai-review&view=list&status=needs_input&type=bogus&s=seo'
		);
		expect( readArgs( window.location.search ) ).toMatchObject( {
			status: 'needs_input',
			type: '',
			s: 'seo',
		} );
		const calls = routes();
		const { container } = await mount();
		await screen.findByRole( 'table' );
		const q = calls.filter( ( c ) => c.route === '/suggestions' );
		expect( q[ 0 ].path ).toContain( 'needs_input' );
		expect( q[ 0 ].path ).toContain( 'search=seo' );
		expect( q[ 0 ].path ).not.toContain( 'proposed' );
		expect(
			screen.getByText( /All suggestions, page 1 of 1/ )
		).toBeTruthy();
		await act( async () => {
			fireEvent.change( screen.getByLabelText( 'Type' ), {
				target: { value: 'new_post' },
			} );
		} );
		expect( urlArg( 'type' ) ).toBe( 'new_post' );
		await act( async () => {
			fireEvent.change( screen.getByLabelText( 'Sort by' ), {
				target: { value: 'new' },
			} );
		} );
		expect( urlArg( 'sort' ) ).toBe( 'new' );
		const last = calls.filter( ( c ) => c.route === '/suggestions' ).pop();
		expect( last.path ).toContain( 'orderby=created_gmt' );
		expect( last.path ).toContain( 'new_post' );
		expect( listQuery( {} ).status ).not.toContain( 'superseded' );
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'list: / focuses the search; filtered empty', async () => {
		setUrl( '?page=bbai-review&view=list&s=zzz' );
		routes( { 'GET /suggestions': resp( [], { 'X-WP-Total': '0' } ) } );
		const { container } = await mount();
		await screen.findByText( 'No suggestions match these filters.' );
		await key( '/' );
		expect( document.activeElement.getAttribute( 'type' ) ).toBe(
			'search'
		);
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'select all selects only the page and at most 50', async () => {
		setUrl( '?page=bbai-review&view=list' );
		const many = Array.from( { length: 55 }, ( _, i ) => row( i + 1 ) );
		routes( {}, many );
		await mount();
		await screen.findByRole( 'table' );
		await act( async () => {
			fireEvent.click(
				screen.getByLabelText( 'Select all on this page' )
			);
		} );
		expect( screen.getByText( '50 selected, up to 50' ) ).toBeTruthy();
		expect( screen.getByLabelText( 'Select Suggestion 55' ).disabled ).toBe(
			true
		);
	} );

	it( 'permanent bulk discard needs exactly DISCARD; failed rows stay selected', async () => {
		setUrl( '?page=bbai-review&view=list' );
		const calls = routes( {
			'POST /suggestions/bulk-discard': {
				done: [ { id: 1, discard_id: 9 } ],
				failed: [ { id: 2, code: 'bbai_forbidden_post' } ],
			},
		} );
		const { container } = await mount();
		await screen.findByRole( 'table' );
		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'Select Suggestion 1' ) );
			fireEvent.click( screen.getByLabelText( 'Select Suggestion 2' ) );
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Discard selected' } )
			);
		} );
		const dialog = await screen.findByRole( 'dialog' );
		expect(
			within( dialog ).getByText( 'Discard 2 suggestions?' )
		).toBeTruthy();
		expect(
			within( dialog ).getByText( /can't be undone here/ )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByLabelText( 'Discard permanently' )
			);
		} );
		const confirm = within( dialog ).getByRole( 'button', {
			name: 'Discard suggestions',
		} );
		expect( confirm.disabled ).toBe( true );
		expect( confirm.getAttribute( 'aria-describedby' ) ).toBe(
			'bbai-bulk-why'
		);
		const field = within( dialog ).getByLabelText(
			'Type DISCARD to confirm'
		);
		await act( async () => {
			fireEvent.change( field, { target: { value: 'discard' } } );
		} );
		expect( confirm.disabled ).toBe( true );
		await act( async () => {
			fireEvent.change( field, { target: { value: 'DISCARD' } } );
		} );
		expect( confirm.disabled ).toBe( false );
		expect( await a11y( container ) ).toHaveNoViolations();
		await act( async () => {
			fireEvent.click( confirm );
		} );
		const req = calls.find(
			( c ) => c.route === '/suggestions/bulk-discard'
		);
		expect( req.data ).toEqual( {
			ids: [ 1, 2 ],
			mode: 'permanent',
			confirm: true,
			confirmation: 'DISCARD',
		} );
		expect( speak ).toHaveBeenCalledWith( '1 suggestion discarded.' );
		await screen.findByText(
			"You can't edit the post this suggestion is for."
		);
		expect( screen.getByLabelText( 'Select Suggestion 2' ).checked ).toBe(
			true
		);
		expect( screen.getByLabelText( 'Select Suggestion 1' ).checked ).toBe(
			false
		);
		expect( calls.some( ( c ) => /accept|apply/.test( c.route ) ) ).toBe(
			false
		);
	} );

	it( 'idea mode sends neither confirm nor confirmation', async () => {
		setUrl( '?page=bbai-review&view=list' );
		const calls = routes( {
			'POST /suggestions/bulk-discard': {
				done: [ { id: 3 } ],
				failed: [],
			},
		} );
		await mount();
		await screen.findByRole( 'table' );
		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'Select Suggestion 3' ) );
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Discard selected' } )
			);
		} );
		const dialog = await screen.findByRole( 'dialog' );
		await act( async () => {
			fireEvent.change(
				within( dialog ).getByLabelText( 'Why? (optional)' ),
				{
					target: { value: 'off_brand' },
				}
			);
		} );
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', {
					name: 'Discard suggestions',
				} )
			);
		} );
		const req = calls.find(
			( c ) => c.route === '/suggestions/bulk-discard'
		);
		expect( req.data ).toEqual( {
			ids: [ 3 ],
			mode: 'idea',
			reason_code: 'off_brand',
		} );
	} );

	it( 'loading state shows skeleton rows', async () => {
		mockRoutes( {
			'GET /suggestions': () => new Promise( () => {} ),
			'GET /status': { active_run: null },
		} );
		const { container } = await mount();
		expect( screen.getByText( 'Loading suggestions…' ) ).toBeTruthy();
		expect( container.querySelector( '[aria-busy="true"]' ) ).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'empty queue offers one Run BuddyBot now for managers', async () => {
		routes( {}, [] );
		const { container } = await mount();
		await screen.findByText( 'No suggestions yet' );
		expect(
			screen.getAllByRole( 'button', { name: 'Run BuddyBot now' } )
		).toHaveLength( 1 );
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'empty state is one full-width card, with the Run action and no progress text when idle (WP-QA-d12)', async () => {
		routes( {}, [] );
		const { container } = await mount();
		await screen.findByText( 'No suggestions yet' );
		expect(
			container.querySelector( '.bbai-review.is-empty' )
		).toBeTruthy();
		expect( container.querySelector( '.bbai-review__list' ) ).toBeNull();
		expect( container.querySelector( '.bbai-review__sidebar' ) ).toBeNull();
		expect(
			screen.getByText( 'Run BuddyBot to get your first suggestions.' )
		).toBeTruthy();
		expect( screen.queryByText( /is running/ ) ).toBeNull();
	}, 30000 );

	it( 'empty state while a run is active shows only the progress line (WP-QA-d12)', async () => {
		routes(
			{
				'GET /status': {
					active_run: {
						id: 1,
						status: 'running',
						jobs_done: 0,
						jobs_total: 2,
					},
				},
			},
			[]
		);
		await mount();
		await screen.findByText( 'No suggestions yet' );
		expect(
			await screen.findByText(
				/Run #1 is running/,
				{},
				{ timeout: 10000 }
			)
		).toBeTruthy();
		expect(
			screen.queryByText( 'Run BuddyBot to get your first suggestions.' )
		).toBeNull();
		expect(
			screen.queryByRole( 'button', { name: 'Run BuddyBot now' } )
		).toBeNull();
	}, 30000 );

	it( 'grid fills the shell and the empty card is a soft card (WP-QA-d12)', () => {
		const fs = require( 'fs' );
		const path = require( 'path' );
		const scss = fs.readFileSync(
			path.join( __dirname, '..', 'review.scss' ),
			'utf8'
		);
		expect( scss ).not.toMatch( /minmax\(0, 820px\)/ );
		expect( scss ).toMatch( /280px minmax\(0, 1fr\) 320px/ );
		const shell = fs.readFileSync(
			path.join( __dirname, '../../../shell/shell.scss' ),
			'utf8'
		);
		expect( shell.slice( shell.indexOf( '.bbai-empty {' ) ) ).toMatch(
			/border-radius: 8px/
		);
	} );

	it( 'empty queue for a reviewer has no run button; run active shows progress', async () => {
		routes(
			{
				'GET /status': {
					active_run: {
						id: 7,
						status: 'running',
						jobs_done: 1,
						jobs_total: 4,
					},
				},
			},
			[]
		);
		await mount( { caps: { review: true } } );
		await screen.findByText( 'No suggestions yet' );
		expect(
			screen.queryByRole( 'button', { name: 'Run BuddyBot now' } )
		).toBeNull();
		expect( screen.getByText( /Run #7 is running/ ) ).toBeTruthy();
	} );

	it( 'all caught up shows the next run time', async () => {
		mockRoutes( {
			'GET /suggestions': ( o ) =>
				/per_page=1(&|$)/.test( o.path )
					? resp( [ row( 9, { status: 'applied' } ) ], {
							'X-WP-Total': '4',
						} )
					: resp( [], { 'X-WP-Total': '0' } ),
			'GET /status': {
				active_run: {
					id: 0,
					status: '',
					next_scheduled_gmt: '2026-12-20 03:00:00',
				},
			},
		} );
		const { container } = await mount();
		await screen.findByText( "You're all caught up" );
		expect(
			screen.getByText( /looks for new suggestions again on/ )
		).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'error state offers Retry and the screen stays usable', async () => {
		let fail = true;
		mockRoutes( {
			'GET /suggestions': () =>
				fail
					? { reject: { code: 'bbai_internal', message: 'Boom' } }
					: resp( ROWS, { 'X-WP-Total': '3' } ),
			'GET /status': { active_run: null },
		} );
		const { container } = await mount();
		await screen.findByText( 'Boom' );
		expect( await a11y( container ) ).toHaveNoViolations();
		fail = false;
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		} );
		await screen.findByRole( 'listbox' );
	} );

	it( '782px: the list is an overlay that traps focus; Esc returns focus', async () => {
		window.matchMedia = () => ( {
			matches: true,
			addEventListener: () => {},
			removeEventListener: () => {},
		} );
		routes();
		const { container } = await mount();
		const btn = screen.getByRole( 'button', { name: 'Suggestion list' } );
		expect( screen.queryByRole( 'listbox' ) ).toBeNull();
		await focusAndSettle( btn );
		await act( async () => {
			fireEvent.click( btn );
		} );
		const dialog = await screen.findByRole( 'dialog' );
		expect( dialog.contains( document.activeElement ) ).toBe( true );
		expect( within( dialog ).getByRole( 'listbox' ) ).toBeTruthy();
		expect(
			screen.getByRole( 'button', { name: 'More actions' } )
		).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
		await act( async () => {
			fireEvent.keyDown( document, { key: 'Escape' } );
		} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( document.activeElement ).toBe( btn );
		await settleTooltips();
	} );

	it( 'toolbar uses roving tabindex', async () => {
		routes();
		await mount();
		await screen.findByRole( 'listbox' );
		const bar = screen.getByRole( 'toolbar' );
		const buttons = within( bar ).getAllByRole( 'button' );
		const stops = buttons.filter(
			( b ) => b.getAttribute( 'tabindex' ) === '0'
		);
		expect( stops ).toHaveLength( 1 );
		await focusAndSettle( stops[ 0 ] );
		await act( async () => {
			fireEvent.keyDown( stops[ 0 ], { key: 'ArrowRight' } );
		} );
		expect( document.activeElement ).not.toBe( stops[ 0 ] );
		expect( document.activeElement.getAttribute( 'tabindex' ) ).toBe( '0' );
		await settleTooltips();
	} );
} );

describe( 'long titles (DQ-29)', () => {
	const long = 'Rewrite the opening of the pruning guide so it answers '
		.repeat( 4 )
		.slice( 0, 190 );

	it( 'cuts a 190-character title at a word boundary with an ellipsis', () => {
		const d = displayTitle( long );
		expect( d.cut ).toBe( true );
		expect( d.text.endsWith( '\u2026' ) ).toBe( true );
		const words = long.split( ' ' );
		const last = d.text.slice( 0, -1 ).split( ' ' ).pop();
		expect( words ).toContain( last );
		expect( displayTitle( 'Short title' ) ).toEqual( {
			text: 'Short title',
			cut: false,
		} );
	} );

	it( 'queue row shows the cut text and the stored title as a tooltip', async () => {
		setUrl( '?page=bbai-review' );
		window.scrollTo = jest.fn();
		window.matchMedia = undefined;
		routes( {}, [ row( 1, { title: long } ), row( 2 ) ] );
		await mount();
		const box = await screen.findByRole( 'listbox' );
		const t = box.querySelector( '.bbai-queue__title' );
		expect( t.textContent ).toBe( displayTitle( long ).text );
		expect( t.getAttribute( 'title' ) ).toBe( long );
		expect(
			box
				.querySelectorAll( '.bbai-queue__title' )[ 1 ]
				.hasAttribute( 'title' )
		).toBe( false );
	} );
} );

describe( 'queue pills (DQ-32)', () => {
	it( 'maps priority to an impact level; none without a priority', () => {
		expect( impactInfo( 90 ).level ).toBe( 'high' );
		expect( impactInfo( 50 ).level ).toBe( 'medium' );
		expect( impactInfo( 20 ).level ).toBe( 'low' );
		expect( impactInfo( 0 ) ).toBeNull();
		expect( impactInfo( undefined ) ).toBeNull();
	} );

	it( 'rows show a muted query and impressions line only when both exist', async () => {
		setUrl( '?page=bbai-review' );
		window.scrollTo = jest.fn();
		window.matchMedia = undefined;
		routes( {}, [
			row( 1, { primary_query: 'best soil mix', impressions: 4820 } ),
			row( 2, { primary_query: 'only a query', impressions: null } ),
			row( 3, { primary_query: null, impressions: 12 } ),
			row( 4, { primary_query: 'one view', impressions: 1 } ),
			row( 5 ),
		] );
		const { container } = await mount();
		const box = await screen.findByRole( 'listbox' );
		const rows = within( box ).getAllByRole( 'option' );
		const lines = rows.map( ( r ) =>
			r.querySelector( '.bbai-queue__query' )
		);
		expect( lines[ 0 ].textContent ).toBe(
			'\u201cbest soil mix\u201d \u00b7 4,820 impressions'
		);
		expect( lines[ 1 ] ).toBeNull();
		expect( lines[ 2 ] ).toBeNull();
		expect( lines[ 3 ].textContent ).toBe(
			'\u201cone view\u201d \u00b7 1 impression'
		);
		expect( lines[ 4 ] ).toBeNull();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'rows show type, impact and status pills with words; axe clean', async () => {
		setUrl( '?page=bbai-review' );
		window.scrollTo = jest.fn();
		window.matchMedia = undefined;
		routes( {}, [
			row( 1, { priority: 90 } ),
			row( 2, { status: 'needs_input', priority: 0 } ),
		] );
		const { container } = await mount();
		const box = await screen.findByRole( 'listbox' );
		const [ a, b ] = within( box ).getAllByRole( 'option' );
		expect(
			within( a ).getByText( 'Edit existing' ).closest( '.bbai-pill' )
		).toBeTruthy();
		expect(
			within( a )
				.getByText( 'High impact' )
				.closest( '.bbai-impact--high' )
		).toBeTruthy();
		expect( b.querySelector( '.bbai-impact' ) ).toBeNull();
		expect(
			within( b ).getByText( 'Needs your input' ).closest( '.bbai-pill' )
		).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );
} );
