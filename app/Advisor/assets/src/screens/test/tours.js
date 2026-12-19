/**
 * Screen tours (WP-19e): overview, setup and logs (H-36) start on their screens after data
 * loaded; definitions match SRS 09 section 8 ids.
 */
import apiFetch from '@wordpress/api-fetch';
import { act, fireEvent, screen } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { mockRoutes, onboarding, renderWith } from '../setup/test/helpers';
import { resetTourLoad } from '../../shell/useTour';
import OverviewScreen from '../overview/Screen';
import SetupScreen from '../setup/Screen';
import Logs from '../logs/Logs';
import { overviewTour } from '../overview/tour';
import { setupTour } from '../setup/tour';
import { logsTour } from '../logs/tour';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );
window.scrollTo = jest.fn();

const BOOT = {
	caps: { manage: true, review: true, secrets: true },
	adminUrl: '/wp-admin/',
	features: {},
};

const DONE = onboarding( {
	consent: true,
	google: true,
	ai: true,
	finish: true,
} );

function resp( body, headers = {} ) {
	return {
		json: () => Promise.resolve( body ),
		headers: { get: ( k ) => ( k in headers ? headers[ k ] : null ) },
	};
}

function routes( tours = {}, extra = {} ) {
	return mockRoutes( {
		'GET /ui-state': { tours },
		'PUT /ui-state': ( o ) => ( { tours: { ...tours, ...o.data.tours } } ),
		'GET /onboarding': DONE,
		'GET /status': {
			active_run: { id: 0, status: '' },
			pending_review: 0,
			usage: {},
			setup: { setup_complete: true, done: 7, total: 7 },
		},
		'GET /insights': {
			kpis: { clicks_w0: 120, clicks_w1: 100, impressions_w0: 5000 },
			lists: {
				close_to_page_one: [],
				losing_traffic: [],
				competing_pages: [],
			},
			generated_gmt: '2026-12-18 10:00:00',
		},
		'GET /dashboard': { status: { last_run: null } },
		'GET /notices': resp( [] ),
		'GET /logs': resp(
			[
				{
					id: 1,
					time: '2026-12-18 10:00:00',
					level: 'info',
					channel: 'runner',
					code: 'AI-RUN-001',
					message: 'Run started',
					context: {},
					run_id: 0,
				},
			],
			{ 'X-WP-Total': '1' }
		),
		...extra,
	} );
}

const flush = () =>
	act( async () => {
		await new Promise( ( r ) => setTimeout( r, 0 ) );
	} );

async function settle() {
	for ( let i = 0; i < 4; i++ ) {
		await flush();
	}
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

beforeEach( () => {
	resetTourLoad();
	window.innerWidth = 1024;
} );
afterEach( () => apiFetch.mockReset() );

describe( 'screen tours', () => {
	it( 'definitions match SRS 09 section 8 ids', () => {
		expect( overviewTour().steps.map( ( s ) => s.target ) ).toEqual( [
			'status-row',
			'kpis',
			'opps',
			'needs-you',
			'bell',
		] );
		expect( setupTour().steps.map( ( s ) => s.target ) ).toEqual( [
			'setup-checklist',
		] );
		expect( logsTour().steps.map( ( s ) => s.target ) ).toEqual( [
			'log-table',
			'run-history-tab',
			'bundle-btn',
		] );
		expect( logsTour().steps[ 1 ].text ).toBe(
			'Run history shows each run in five stages.'
		);
	} );

	it( 'overview tour starts after the dashboard loaded; bell absent is skipped', async () => {
		setUrl( '?page=bbai' );
		routes();
		renderWith( OverviewScreen, BOOT );
		await settle();
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Your status',
		} );
		expect( dialog.textContent ).toContain( 'Step 1 of 4' );
		expect( dialog.textContent ).toContain( 'when BuddyBot last ran' );
		await flush();
		expect( await a11y( dialog ) ).toHaveNoViolations();
	} );

	it( 'overview tour does not start when the dashboard failed', async () => {
		setUrl( '?page=bbai' );
		routes( {}, { 'GET /dashboard': { reject: { message: 'x' } } } );
		renderWith( OverviewScreen, BOOT );
		await settle();
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'setup tour starts on the checklist and Done writes done', async () => {
		setUrl( '?page=bbai&view=setup&tour=setup' );
		const calls = routes( { setup: 'done' } );
		renderWith( SetupScreen, BOOT );
		await settle();
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Setup steps',
		} );
		expect( dialog.textContent ).toContain( 'Step 1 of 1' );
		expect( window.location.search ).toBe( '?page=bbai&view=setup' );
		await act( async () =>
			fireEvent.click( screen.getByRole( 'button', { name: 'Done' } ) )
		);
		expect(
			calls.filter( ( c ) => c.method === 'PUT' ).map( ( c ) => c.data )
		).toEqual( [ { tours: { setup: 'done' } } ] );
	} );

	it( 'logs tour has three steps with bbai_secrets', async () => {
		setUrl( '?page=bbai-logs' );
		routes();
		renderWith( () => <Logs />, BOOT );
		await settle();
		const dialog = await screen.findByRole( 'dialog', { name: 'Log' } );
		expect( dialog.textContent ).toContain( 'Step 1 of 3' );
		await flush();
		expect( await a11y( dialog ) ).toHaveNoViolations();
	} );

	it( 'logs tour skips the bundle step without bbai_secrets', async () => {
		setUrl( '?page=bbai-logs' );
		routes();
		renderWith( () => <Logs />, {
			...BOOT,
			caps: { manage: true, review: true },
		} );
		await settle();
		const dialog = await screen.findByRole( 'dialog', { name: 'Log' } );
		expect( dialog.textContent ).toContain( 'Step 1 of 2' );
		expect(
			screen.queryByRole( 'button', {
				name: 'Show tip: Diagnostic bundle',
			} )
		).toBeNull();
	} );
} );
