import apiFetch from '@wordpress/api-fetch';
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import Setup from '../Screen';
import Overview from '../../overview/Screen';
import { mockRoutes, onboarding, renderWith } from './helpers';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

beforeEach( () => {
	apiFetch.mockReset();
	window.history.replaceState( null, '', '/wp-admin/admin.php?page=bbai' );
} );

describe( 'setup checklist frame', () => {
	it( 'loading skeleton is accessible', async () => {
		apiFetch.mockReturnValue( new Promise( () => {} ) );
		const { container } = renderWith( Setup );
		expect( container.querySelector( '[aria-busy="true"]' ) ).toBeTruthy();
		expect(
			container.querySelectorAll( '.bbai-task--skeleton' )
		).toHaveLength( 7 );
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'fresh state: only task 1 unlocked, locked headers announce the reason', async () => {
		mockRoutes( { 'GET /onboarding': onboarding() } );
		const { container } = renderWith( Setup );
		await screen.findByText( '0 of 7 steps done' );
		expect(
			screen.getByRole( 'img', { name: '0 of 7 steps done' } )
		).toBeTruthy();
		const headers = Array.from(
			container.querySelectorAll( '.bbai-task__header' )
		);
		expect( headers ).toHaveLength( 7 );
		// DQ-13: the first open step starts expanded; focus is not moved into it.
		expect( headers[ 0 ].getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect(
			headers.filter(
				( h ) => h.getAttribute( 'aria-expanded' ) === 'true'
			)
		).toHaveLength( 1 );
		expect(
			container
				.querySelector( '#bbai-task-p-1' )
				.contains( document.activeElement )
		).toBe( false );
		expect( window.location.hash ).toBe( '' );
		expect( headers[ 0 ].getAttribute( 'aria-describedby' ) ).toBeNull();
		for ( let i = 1; i < 7; i++ ) {
			const id = headers[ i ].getAttribute( 'aria-describedby' );
			expect( document.getElementById( id ).textContent ).toMatch(
				/finish step 1 first/i
			);
			expect( headers[ i ].textContent ).toMatch( /Locked/ );
		}
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'after consent, 2-5 unlock and 6-7 stay locked until Google and AI', async () => {
		mockRoutes( { 'GET /onboarding': onboarding( { consent: true } ) } );
		const { container } = renderWith( Setup );
		await screen.findByText( '1 of 7 steps done' );
		const headers = Array.from(
			container.querySelectorAll( '.bbai-task__header' )
		);
		expect( headers[ 1 ].getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		[ 1, 2, 3, 4 ].forEach( ( i ) =>
			expect( headers[ i ].getAttribute( 'aria-describedby' ) ).toBeNull()
		);
		[ 5, 6 ].forEach( ( i ) => {
			const id = headers[ i ].getAttribute( 'aria-describedby' );
			expect( document.getElementById( id ).textContent ).toMatch(
				/connect Google \(step 2\)/i
			);
		} );
	} );

	it( 'DQ-10: header card names the count and offers Next on the first open step', async () => {
		mockRoutes( { 'GET /onboarding': onboarding( { consent: true } ) } );
		const { container } = renderWith( Setup );
		expect(
			await screen.findByRole( 'heading', { name: '1 of 7 steps done' } )
		).toBeTruthy();
		expect(
			container.querySelector( '.bbai-ring__text' ).textContent
		).toBe( '1/7' );
		const next = screen.getByRole( 'button', {
			name: 'Next step: Connect Google',
		} );
		await act( async () => {
			fireEvent.click( next );
		} );
		expect(
			screen
				.getByRole( 'button', { name: /^2/ } )
				.getAttribute( 'aria-expanded' )
		).toBe( 'true' );
	} );

	it( 'DQ-11: rows carry a subtitle, a pill chip and muted locked rows', async () => {
		// A locked step in the hash keeps every task panel empty (no task fetches).
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai#task-7'
		);
		mockRoutes( { 'GET /onboarding': onboarding( { consent: true } ) } );
		const { container } = renderWith( Setup );
		await screen.findAllByText( '1 of 7 steps done' );
		const rows = container.querySelectorAll( '.bbai-task' );
		expect( rows[ 1 ].querySelector( '.bbai-task__sub' ).textContent ).toBe(
			'Choose how BuddyBot reads your data'
		);
		expect( rows[ 0 ].querySelector( '.is-done' ) ).toBeTruthy();
		expect(
			rows[ 1 ].querySelector( '.bbai-task__chip.is-todo' )
		).toBeTruthy();
		expect( rows[ 5 ].classList.contains( 'is-locked' ) ).toBe( true );
		expect(
			rows[ 5 ].querySelector( '.bbai-task__sub' ).textContent
		).toMatch( /^Locked\./ );
		expect( rows[ 1 ].classList.contains( 'is-locked' ) ).toBe( false );
		expect(
			container.querySelectorAll( '.bbai-task__reason' )
		).toHaveLength( 0 );
		expect(
			container.querySelectorAll( '.bbai-task__chevron' )
		).toHaveLength( 7 );
		// DQ-14: no side column; the next-steps help is one line under the list.
		expect( container.querySelector( 'aside' ) ).toBeNull();
		expect(
			container.querySelector( '.bbai-setup__after' ).textContent
		).toMatch( /^Nothing changes on your site until you approve it\./ );
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'DQ-12: a done step is never shown as Locked; chips agree with the count', async () => {
		// Google connected (e.g. through Site Kit) before consent: done and locked.
		mockRoutes( { 'GET /onboarding': onboarding( { google: true } ) } );
		const { container } = renderWith( Setup );
		await screen.findAllByText( '1 of 7 steps done' );
		const google = screen.getByRole( 'button', {
			name: /^2\s*Connect Google/,
		} );
		expect( google.textContent ).toMatch( /Done/ );
		expect( google.textContent ).not.toMatch( /Locked/ );
		expect( google.getAttribute( 'aria-describedby' ) ).toBeNull();
		const doneChips = Array.from(
			container.querySelectorAll( '.bbai-task__chip' )
		).filter( ( el ) => /Done/.test( el.textContent ) );
		expect( doneChips ).toHaveLength( 1 );
		const consent = screen.getByRole( 'button', {
			name: /^1\s*Welcome and data use/,
		} );
		expect( consent.textContent ).toMatch( /To do/ );
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'reload restores the open task from the hash; keyboard toggles headers', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai#task-4'
		);
		mockRoutes( { 'GET /onboarding': onboarding( { consent: true } ) } );
		renderWith( Setup );
		await screen.findByText( '1 of 7 steps done' );
		const header4 = screen.getByRole( 'button', {
			name: /^4\s*Voice and tone/,
		} );
		expect( header4.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		const header2 = screen.getByRole( 'button', {
			name: /^2\s*Connect Google/,
		} );
		header2.focus();
		fireEvent.keyDown( header2, { key: 'ArrowDown' } );
		expect( document.activeElement.textContent ).toMatch(
			/Connect an AI service/
		);
		fireEvent.click( header2 );
		expect( header2.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( header4.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( window.location.hash ).toBe( '#task-2' );
		fireEvent.click( header2 );
		expect( header2.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'load error shows Retry', async () => {
		mockRoutes( {
			'GET /onboarding': {
				reject: { code: 'bbai_internal', message: 'Could not load.' },
			},
		} );
		const { container } = renderWith( Setup );
		await screen.findAllByText( 'Could not load.' );
		expect( screen.getByRole( 'button', { name: 'Retry' } ) ).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'overview shows the checklist while setup is incomplete', async () => {
		mockRoutes( { 'GET /onboarding': onboarding() } );
		renderWith( Overview );
		expect( await screen.findByText( '0 of 7 steps done' ) ).toBeTruthy();
	} );

	it( 'overview shows the status view once setup is complete', async () => {
		mockRoutes( {
			'GET /onboarding': onboarding( {
				consent: true,
				google: true,
				ai: true,
				finish: true,
			} ),
			'GET /status': { active_run: null },
		} );
		renderWith( Overview );
		expect( await screen.findByText( /No Google data yet/ ) ).toBeTruthy();
	} );

	it( 'users without bbai_manage get a hint', async () => {
		const { container } = renderWith( Setup, { caps: { manage: false } } );
		expect( screen.getByText( /Ask an administrator/ ) ).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
	} );
} );

describe( 'resume banner', () => {
	it( 'shows on other pages while setup is incomplete and hides via /ui-state', async () => {
		const { default: Settings } = await import( '../../settings/Screen' );
		const calls = mockRoutes( {
			'GET /onboarding': onboarding( { consent: true } ),
			'GET /ui-state': { v: 1 },
			'PUT /ui-state': ( o ) => ( { v: 1, ...o.data } ),
		} );
		const { registry, unmount } = renderWith( Settings );
		unmount();
		const { render } = await import( '@testing-library/react' );
		const { RegistryProvider } = await import( '@wordpress/data' );
		const Shell = ( await import( '../../../shell/Shell' ) ).default;
		const { container } = render(
			<RegistryProvider value={ registry }>
				<Shell screen="settings">
					<Settings />
				</Shell>
			</RegistryProvider>
		);
		await screen.findByText( /6 steps left/ );
		expect( await axe( container ) ).toHaveNoViolations();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Hide for now' } )
			);
		} );
		await waitFor( () =>
			expect( screen.queryByText( /steps left/ ) ).toBeNull()
		);
		const put = calls.find( ( c ) => c.method === 'PUT' );
		expect( put.data.resume_banner_dismissed_until ).toBeGreaterThan(
			Date.now() / 1000
		);
	} );
} );
