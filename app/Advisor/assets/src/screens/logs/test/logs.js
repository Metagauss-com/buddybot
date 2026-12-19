import {
	act,
	fireEvent,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { store as noticesStore } from '@wordpress/notices';
import Logs from '../Logs';
import { mockRoutes, renderWith } from '../../setup/test/helpers';
import SECTIONS from '../../settings/sections';
import { FIX_SECTIONS, secondsLeft, segmentStates } from '../util';
import { attachmentName } from '../../../api/client';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

const BOOT = {
	caps: { manage: true, review: true, secrets: true },
	adminUrl: '/wp-admin/',
};

const ROWS = [
	{
		id: 11,
		time: '2026-12-18 10:00:00',
		level: 'error',
		channel: 'provider',
		code: 'AI-PRV-001',
		message: 'Provider refused the key',
		context: {},
		run_id: 4,
	},
	{
		id: 10,
		time: '2026-12-18 09:00:00',
		level: 'info',
		channel: 'runner',
		code: 'AI-RUN-001',
		message: 'Run started',
		context: {},
		run_id: 4,
	},
];

function resp( body, headers = {} ) {
	return {
		json: () => Promise.resolve( body ),
		blob: () => Promise.resolve( body ),
		headers: { get: ( k ) => ( k in headers ? headers[ k ] : null ) },
	};
}

function routes( extra = {} ) {
	return mockRoutes( {
		'GET /logs': ( o ) =>
			/to=/.test( o.path )
				? resp( [ ROWS[ 1 ] ], { 'X-WP-Total': '7' } )
				: resp( ROWS, { 'X-WP-Total': '2' } ),
		'GET /logs/11': {
			...ROWS[ 0 ],
			admin_message: 'Your AI provider did not accept the saved key.',
			fix_action: 'Open Settings, Connections, paste a fresh key.',
		},
		'GET /logs/10': { ...ROWS[ 1 ], admin_message: '', fix_action: '' },
		'GET /runs': resp(
			[
				{
					id: 4,
					status: 'failed',
					stage: 'plan',
					jobs_total: 5,
					jobs_done: 2,
					jobs_failed: 1,
					spent_micros: 120000,
					created_gmt: '2026-12-18 09:00:00',
				},
			],
			{ 'X-WP-Total': '1' }
		),
		'GET /dashboard': { status: { last_run: null } },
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

const flush = () =>
	act( async () => {
		await new Promise( ( r ) => setTimeout( r, 0 ) );
	} );

function setUrl( search ) {
	window.history.replaceState( null, '', '/wp-admin/admin.php' + search );
}

async function mount( boot = BOOT ) {
	const r = renderWith( () => <Logs />, boot );
	await act( async () => {} );
	await act( async () => {} );
	return r;
}

describe( 'logs screen', () => {
	beforeEach( () => {
		setUrl( '?page=bbai-logs' );
		window.URL.createObjectURL = jest.fn( () => 'blob:x' );
		window.URL.revokeObjectURL = jest.fn();
		// jsdom has no scrollTo (snackbar list); as the 18c overview test.
		window.scrollTo = jest.fn();
	} );
	afterEach( () => jest.useRealTimers() );

	it( 'shows levels as icon + word and is accessible', async () => {
		routes();
		const { container } = await mount();
		const table = await screen.findByRole( 'table' );
		const err = within( table ).getByText( 'Error' );
		expect(
			err.closest( '.bbai-level' ).querySelector( '.dashicon, svg' )
		).toBeTruthy();
		expect( within( table ).getByText( 'Info' ) ).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'empty state when nothing is logged', async () => {
		routes( { 'GET /logs': resp( [], { 'X-WP-Total': '0' } ) } );
		const { container } = await mount();
		await screen.findByText( 'No log entries yet.' );
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'Enter opens the drawer; Esc closes it and focus returns to the row', async () => {
		routes();
		const { container } = await mount();
		const row = (
			await screen.findByText( 'Provider refused the key' )
		).closest( 'tr' );
		row.focus();
		await act( async () => fireEvent.keyDown( row, { key: 'Enter' } ) );
		await act( async () => {} );
		const dialog = await screen.findByRole( 'dialog' );
		await within( dialog ).findByText( /did not accept the saved key/ );
		await flush();
		expect( within( dialog ).getByText( 'What you can do' ) ).toBeTruthy();
		expect( window.location.search ).toContain( 'entry=11' );
		expect( await a11y( container ) ).toHaveNoViolations();
		await act( async () =>
			fireEvent.click( within( dialog ).getByText( 'Next' ) )
		);
		await within( dialog ).findByText(
			/no plain explanation for this entry/
		);
		await flush();
		await act( async () =>
			fireEvent.keyDown( document, { key: 'Escape' } )
		);
		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).toBeNull()
		);
		await flush();
		expect( document.activeElement ).toBe( row );
		expect( window.location.search ).not.toContain( 'entry=' );
	} );

	it( 'Arrow keys move between rows', async () => {
		routes();
		await mount();
		const rows = ( await screen.findByRole( 'table' ) ).querySelectorAll(
			'tbody tr'
		);
		rows[ 0 ].focus();
		fireEvent.keyDown( rows[ 0 ], { key: 'ArrowDown' } );
		expect( document.activeElement ).toBe( rows[ 1 ] );
	} );

	it( 'entry=<id> deep link opens the drawer', async () => {
		setUrl( '?page=bbai-logs&entry=11' );
		routes();
		await mount();
		const dialog = await screen.findByRole( 'dialog' );
		expect(
			await within( dialog ).findByText( /did not accept the saved key/ )
		).toBeTruthy();
		await flush();
	} );

	it( 'debug countdown comes from the server value; expiry toasts', async () => {
		jest.useFakeTimers( { now: Date.parse( '2026-12-18T10:00:00Z' ) } );
		routes( {
			'POST /logs/debug': {
				until: 1,
				until_gmt: '2026-12-18 10:15:00',
			},
		} );
		const { registry } = await mount();
		fireEvent.click( screen.getByLabelText( 'Debug logging' ) );
		await act( async () => {} );
		expect( screen.getByText( 'Switches off in 15 min' ) ).toBeTruthy();
		expect(
			screen
				.getByText( 'Switches off in 15 min' )
				.getAttribute( 'aria-live' )
		).toBe( 'off' );
		await act( async () => {
			jest.advanceTimersByTime( 15 * 60 * 1000 + 1000 );
		} );
		const notes = registry.select( noticesStore ).getNotices();
		expect(
			notes.some( ( n ) =>
				/switched off automatically/.test( n.content )
			)
		).toBe( true );
		expect( screen.queryByText( /Switches off in/ ) ).toBeNull();
	} );

	it( 'prune asks first and calls only DELETE /logs', async () => {
		const calls = routes( {
			'GET /logs/older': { days: 7, count: 7 },
			'DELETE /logs': { deleted: 7 },
		} );
		const { container } = await mount();
		fireEvent.click( screen.getByText( 'Delete old entries' ) );
		fireEvent.click( screen.getByText( 'Delete older entries now' ) );
		const dialog = await screen.findByRole( 'dialog' );
		expect(
			within( dialog ).getByText(
				/permanently deletes 7 entries older than 7 days/
			)
		).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
		const before = calls.filter( ( c ) => c.method === 'DELETE' ).length;
		expect( before ).toBe( 0 );
		fireEvent.click( within( dialog ).getByText( 'Delete entries' ) );
		await act( async () => {} );
		const writes = calls.filter( ( c ) => c.method !== 'GET' );
		expect( writes.map( ( c ) => c.method + ' ' + c.route ) ).toEqual( [
			'DELETE /logs',
		] );
		expect( writes[ 0 ].data ).toEqual( {
			older_than_days: 7,
			confirm: true,
		} );
		// H-49: the count came from /logs/older with the same number of days, not from the viewer list.
		const asks = calls.filter( ( c ) => c.route === '/logs/older' );
		expect( asks.length ).toBe( 1 );
		expect( asks[ 0 ].path ).toMatch( /days=7/ );
		expect(
			calls.some( ( c ) => c.route === '/logs' && /to=/.test( c.path ) )
		).toBe( false );
	} );

	it( 'prune says nothing to delete when the count is zero', async () => {
		routes( { 'GET /logs/older': { days: 7, count: 0 } } );
		await mount();
		fireEvent.click( screen.getByText( 'Delete old entries' ) );
		fireEvent.click( screen.getByText( 'Delete older entries now' ) );
		await act( async () => {} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'bundle sits in the page head; the strip is one row (DQ-24)', async () => {
		routes();
		const { container } = await mount();
		const head = container.querySelector( '.bbai-logs__head' );
		expect(
			within( head ).getByText( 'Download diagnostic bundle' )
		).toBeTruthy();
		const strip = container.querySelector( '.bbai-strip' );
		expect(
			within( strip ).queryByText( 'Download diagnostic bundle' )
		).toBeNull();
		expect(
			within( strip ).getByText( 'Secrets are hidden' )
		).toBeTruthy();
	} );

	it( 'bundle button needs bbai_secrets; the body never enters the store', async () => {
		routes();
		await mount( { ...BOOT, caps: { manage: true, secrets: false } } );
		expect( screen.queryByText( 'Download diagnostic bundle' ) ).toBeNull();
	} );

	it( 'bundle downloads as a blob with the header filename', async () => {
		const secret = 'BUNDLE-BODY-MARKER';
		routes( {
			'GET /diagnostics/bundle': resp( secret, {
				'Content-Disposition':
					'attachment; filename="bbai-diagnostics-2026.json"',
			} ),
		} );
		const { registry, container } = await mount();
		fireEvent.click( screen.getByLabelText( 'What is in the bundle' ) );
		await screen.findByText( /never includes API keys/ );
		expect( await a11y( container ) ).toHaveNoViolations();
		const click = jest
			.spyOn( window.HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( function () {
				expect( this.download ).toBe( 'bbai-diagnostics-2026.json' );
			} );
		fireEvent.click( screen.getByText( 'Download diagnostic bundle' ) );
		await act( async () => {} );
		await act( async () => {} );
		expect( click ).toHaveBeenCalled();
		expect( window.URL.createObjectURL ).toHaveBeenCalledWith( secret );
		const state = JSON.stringify( registry.stores.bbai.store.getState() );
		expect( state ).not.toContain( secret );
		click.mockRestore();
	} );

	it( 'run history shows the stage strip and retry respects 409 text', async () => {
		setUrl( '?page=bbai-logs&tab=runs' );
		routes( {
			'GET /ledger': { group_by: 'run', rows: [] },
			'GET /runs/4': {
				id: 4,
				status: 'failed',
				stage: 'plan',
				jobs_total: 5,
				jobs_done: 2,
				jobs_failed: 1,
				stage_counts: { failed: 1, done: 2 },
			},
			'POST /runs/4/retry-failed': {
				reject: {
					code: 'invalid_transition',
					message: 'This run cannot be retried now.',
				},
			},
		} );
		const { container, registry } = await mount();
		await screen.findByText( 'Failed' );
		expect( screen.getByText( 'Summarise' ) ).toBeTruthy();
		expect( screen.getAllByText( /stopped here/ ).length ).toBe( 1 );
		fireEvent.click( screen.getByText( 'Run #4' ) );
		await screen.findByText( /2 of 5 jobs done, 1 failed/ );
		expect( await a11y( container ) ).toHaveNoViolations();
		fireEvent.click( screen.getAllByText( 'Retry run' ).pop() );
		await act( async () => {} );
		const notes = registry.select( noticesStore ).getNotices();
		expect(
			notes.some(
				( n ) => n.content === 'This run cannot be retried now.'
			)
		).toBe( true );
	} );

	it( 'ledger groups and shows the month meter in "about" money', async () => {
		setUrl( '?page=bbai-logs&tab=ledger' );
		const calls = routes( {
			'GET /ledger': ( o ) => ( {
				group_by: /group_by=model/.test( o.path ) ? 'model' : 'day',
				rows: [
					{
						group_key: '2026-12-18',
						unit: 'usd_micros',
						calls: 3,
						tokens_in: 1200,
						tokens_out: 300,
						cost_micros: 50000,
					},
				],
			} ),
			'GET /budget': {
				spent_month: 2000000,
				caps: { month_cap_micros: 10000000 },
			},
		} );
		const { container } = await mount();
		await screen.findByText( '2026-12-18' );
		expect(
			screen.getByText( /This month: about \$2\.00 of \$10\.00/ )
		).toBeTruthy();
		expect( screen.getByText( 'Download ledger CSV' ) ).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
		fireEvent.change( screen.getByLabelText( 'Group by' ), {
			target: { value: 'model' },
		} );
		await act( async () => {} );
		expect( calls.some( ( c ) => /group_by=model/.test( c.path ) ) ).toBe(
			true
		);
	} );

	it( 'health: fix links, repair confirm, could-not-check retry', async () => {
		setUrl( '?page=bbai-logs&tab=health' );
		const calls = routes( {
			'GET /diagnostics/health': [
				{
					id: 'tables',
					status: 'fail',
					message_key: 'AI-SYS-001',
					fix_key: 'AI-SYS-001',
					message: 'A table is missing.',
					fix: 'Rebuild it.',
				},
				{
					id: 'cron',
					status: 'warn',
					message_key: 'AI-JOB-001',
					fix_key: 'AI-JOB-001',
					message: 'Runs start late.',
					fix: 'Set a server cron.',
				},
				{
					id: 'google',
					status: 'ok',
					message_key: 'ok',
					fix_key: '',
					message: 'Connected.',
					fix: '',
				},
				{
					id: 'email',
					status: 'fail',
					message_key: 'AI-SYS-099',
					fix_key: 'AI-SYS-099',
					message: '',
					fix: '',
				},
			],
			'POST /diagnostics/repair': { done: true },
		} );
		const { container } = await mount();
		await screen.findByText( 'A table is missing.' );
		expect( screen.getByText( 'Failed' ) ).toBeTruthy();
		expect( screen.getByText( "Couldn't check" ) ).toBeTruthy();
		const fix = screen.getAllByText( 'Fix this' );
		expect( fix.map( ( a ) => a.getAttribute( 'href' ) ) ).toContain(
			'/wp-admin/admin.php?page=bbai-settings&section=trig'
		);
		expect( await a11y( container ) ).toHaveNoViolations();
		fireEvent.click( screen.getByText( 'Repair tables' ) );
		const dialog = await screen.findByRole( 'dialog' );
		expect( calls.some( ( c ) => c.method === 'POST' ) ).toBe( false );
		fireEvent.click( within( dialog ).getByText( 'Repair tables' ) );
		await act( async () => {} );
		const post = calls.find( ( c ) => c.method === 'POST' );
		expect( post.data ).toEqual( {
			action: 'recreate_tables',
			confirm: true,
		} );
		expect( calls.some( ( c ) => /force=1/.test( c.path ) ) ).toBe( true );
		const forced = calls.filter( ( c ) => /force=1/.test( c.path ) ).length;
		fireEvent.click( screen.getByText( 'Try again' ) );
		await act( async () => {} );
		expect( calls.filter( ( c ) => /force=1/.test( c.path ) ).length ).toBe(
			forced + 1
		);
	} );

	it( "health: whole request failing shows a Couldn't check row", async () => {
		setUrl( '?page=bbai-logs&tab=health' );
		routes( {
			'GET /diagnostics/health': {
				reject: { code: 'x', message: 'Server error.' },
			},
		} );
		const { container } = await mount();
		await screen.findByText( "Couldn't check" );
		expect( screen.getByText( 'Try again' ) ).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );
} );

describe( 'logs helpers', () => {
	it( 'health fix links map to existing settings section ids', () => {
		const ids = SECTIONS.map( ( s ) => s.id );
		Object.values( FIX_SECTIONS ).forEach( ( id ) =>
			expect( ids ).toContain( id )
		);
	} );

	it( 'secondsLeft reads GMT server time', () => {
		const now = Date.parse( '2026-12-18T10:00:00Z' );
		expect( secondsLeft( '2026-12-18 11:00:00', now ) ).toBe( 3600 );
		expect( secondsLeft( '2026-12-18 09:00:00', now ) ).toBe( 0 );
		expect( secondsLeft( '', now ) ).toBe( 0 );
	} );

	it( 'segment states', () => {
		expect(
			segmentStates( { status: 'completed', stage: 'finalize' } )
		).toEqual( [ 'done', 'done', 'done', 'done', 'done' ] );
		expect(
			segmentStates( { status: 'running', stage: 'execute' } )
		).toEqual( [ 'done', 'done', 'done', 'current', 'todo' ] );
	} );

	it( 'attachment filename is sanitised', () => {
		expect(
			attachmentName( 'attachment; filename="../a b.json"', 'f' )
		).toBe( 'ab.json' );
		expect( attachmentName( null, 'f.json' ) ).toBe( 'f.json' );
	} );
} );

describe( 'log time (DQ-23)', () => {
	const { shortTime } = require( '../util' );
	it( 'is one short line: Today, Yesterday, then month and day', () => {
		const now = new Date( 2026, 11, 19, 12, 0, 0 ).getTime();
		const gmt = ( d ) => d.toISOString().slice( 0, 19 ).replace( 'T', ' ' );
		expect(
			shortTime( gmt( new Date( 2026, 11, 19, 9, 14, 20 ) ), now )
		).toMatch( /^Today 09:14:20$/ );
		expect(
			shortTime( gmt( new Date( 2026, 11, 18, 18, 22, 40 ) ), now )
		).toMatch( /^Yesterday 18:22:40$/ );
		const older = shortTime(
			gmt( new Date( 2026, 11, 10, 9, 14, 20 ) ),
			now
		);
		expect( older ).toMatch( /Dec/ );
		expect( older ).not.toMatch( /2026/ );
		expect(
			shortTime( gmt( new Date( 2025, 11, 10, 9, 14, 20 ) ), now )
		).toMatch( /2025/ );
	} );
} );

describe( 'level chips and repeats (DQ-25, DQ-26, DQ-27)', () => {
	beforeEach( () => {
		setUrl( '?page=bbai-logs' );
		window.scrollTo = jest.fn();
	} );

	it( 'chips toggle levels with counts; the entries count follows', async () => {
		routes();
		const { container } = await mount();
		await screen.findByText(
			'Provider refused the key',
			{},
			{ timeout: 10000 }
		);
		const group = screen.getByRole( 'group', { name: 'Level' } );
		const error = within( group ).getByRole( 'button', {
			name: /Error/,
		} );
		expect( error.getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		expect( error.textContent ).toMatch( /Error\s*1/ );
		expect( screen.getByText( '2 entries' ) ).toBeTruthy();
		fireEvent.click( error );
		expect( error.getAttribute( 'aria-pressed' ) ).toBe( 'false' );
		expect( screen.queryByText( 'Provider refused the key' ) ).toBeNull();
		expect( screen.getByText( '1 of 2 on this page' ) ).toBeTruthy();
		expect( container.querySelector( '.bbai-level--info' ) ).toBeTruthy();
		expect( await a11y( container ) ).toHaveNoViolations();
	}, 30000 );

	it( 'chip totals come from X-BBAI-Log-Counts and stay put while a level is off (DQ-25)', async () => {
		routes( {
			'GET /logs': resp( ROWS, {
				'X-WP-Total': '1342',
				'X-BBAI-Log-Counts': JSON.stringify( {
					error: 3,
					warning: 1200,
					info: 139,
					debug: 0,
				} ),
			} ),
		} );
		await mount();
		await screen.findByText(
			'Provider refused the key',
			{},
			{ timeout: 10000 }
		);
		const group = screen.getByRole( 'group', { name: 'Level' } );
		const chip = ( n ) =>
			within( group ).getByRole( 'button', { name: new RegExp( n ) } );
		expect( chip( 'Error' ).textContent ).toMatch( /Error\s*3$/ );
		expect( chip( 'Warning' ).textContent ).toMatch( /Warning\s*1,200$/ );
		expect( chip( 'Info' ).textContent ).toMatch( /Info\s*139$/ );
		fireEvent.click( chip( 'Warning' ) );
		expect( chip( 'Warning' ).textContent ).toMatch( /Warning\s*1,200$/ );
		expect( chip( 'Info' ).textContent ).toMatch( /Info\s*139$/ );
	}, 30000 );

	it( 'a malformed counts header falls back to the loaded page', () => {
		const { parseLevelCounts } = require( '../../../store' );
		expect( parseLevelCounts( 'nope' ) ).toBeNull();
		expect( parseLevelCounts( '[1,2]' ) ).toBeNull();
		expect( parseLevelCounts( null ) ).toBeNull();
		expect( parseLevelCounts( '{"error":"4","info":-2}' ) ).toEqual( {
			error: 4,
			warning: 0,
			info: 0,
			debug: 0,
		} );
	} );

	it( 'folds consecutive identical rows into one with a count', async () => {
		const same = ( id ) => ( {
			id,
			time: '2026-12-18 10:00:00',
			level: 'warning',
			channel: 'security',
			message: 'Security event: consent_blocked',
			context: {},
			run_id: 0,
		} );
		routes( {
			'GET /logs': resp( [ same( 3 ), same( 2 ), same( 1 ), ROWS[ 0 ] ], {
				'X-WP-Total': '4',
			} ),
		} );
		await mount();
		const rows = await screen.findAllByText(
			'Security event: consent_blocked',
			{},
			{ timeout: 10000 }
		);
		expect( rows ).toHaveLength( 1 );
		expect( screen.getByText( 'Repeated 3 times in a row' ) ).toBeTruthy();
		expect( screen.getByText( '4 entries' ) ).toBeTruthy();
	}, 30000 );

	it( 'groupRepeats keeps different runs and messages apart', () => {
		const { groupRepeats, levelCounts } = require( '../util' );
		const r = ( id, message, run = 0, level = 'info' ) => ( {
			id,
			level,
			channel: 'x',
			message,
			run_id: run,
		} );
		const g = groupRepeats( [
			r( 5, 'a' ),
			r( 4, 'a' ),
			r( 3, 'a', 2 ),
			r( 2, 'b' ),
			r( 1, 'a' ),
		] );
		expect( g.map( ( x ) => [ x.row.id, x.n ] ) ).toEqual( [
			[ 5, 2 ],
			[ 3, 1 ],
			[ 2, 1 ],
			[ 1, 1 ],
		] );
		expect(
			levelCounts( [
				r( 1, 'a', 0, 'critical' ),
				r( 2, 'b', 0, 'error' ),
			] )
		).toEqual( { error: 2 } );
	} );
} );
