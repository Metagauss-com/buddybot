import {
	act,
	fireEvent,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { mockRoutes, renderWith } from '../../setup/test/helpers';
import { Tabs } from '../../overview/Screen';
import { categoryInfo, safeAdminLink } from '../util';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

const BOOT = {
	caps: { review: true },
	adminUrl: 'https://example.test/wp-admin/',
	features: {},
};

function n( id, extra = {} ) {
	return {
		id,
		type: 'review_ready',
		group: 'fyi',
		title: `Notice ${ id }`,
		body: '',
		link: '',
		steps: [],
		why: '',
		read: false,
		done: false,
		created_gmt: '2026-12-18 10:00:00',
		...extra,
	};
}

function listResponse( items, unread ) {
	return {
		json: () => Promise.resolve( items ),
		headers: {
			get: ( h ) => ( h === 'X-BBAI-Unread' ? String( unread ) : null ),
		},
	};
}

let bell;
window.scrollTo = jest.fn();
beforeEach( () => {
	// Admin bar fixture built node by node (WP-19b grep rule: no innerHTML writes in src).
	const node = document.createElement( 'div' );
	node.id = 'wp-admin-bar-bbai-bell';
	const link = document.createElement( 'a' );
	link.className = 'ab-item';
	link.href = '#x';
	const label = document.createElement( 'span' );
	label.className = 'ab-label';
	label.textContent = 'BuddyBot: 2 new';
	link.appendChild( label );
	node.appendChild( link );
	document.body.replaceChildren( node );
	bell = document.querySelector( '#wp-admin-bar-bbai-bell > .ab-item' );
	window.history.replaceState( null, '', '/wp-admin/admin.php?page=bbai' );
} );

function setup( items, extra = {} ) {
	const unread = items.filter( ( i ) => ! i.read ).length;
	return mockRoutes( {
		'GET /notices/unread-count': { count: unread },
		'GET /notices': () => listResponse( items, unread ),
		'POST /notices/1/read': { ...items[ 0 ], read: true },
		'POST /notices/1/unread': { ...items[ 0 ], read: false },
		'POST /notices/read-all': { updated: unread },
		'DELETE /notices/2': { dismissed: true },
		...extra,
	} );
}

function counts() {
	return {
		bar: bell.querySelector( '.ab-label' ).textContent,
		label: bell.getAttribute( 'aria-label' ),
		tab: (
			screen
				.getByRole( 'link', { name: /^Notifications/ } )
				.querySelector( '.pending-count' ) || { textContent: '0' }
		).textContent,
	};
}

describe( 'bell and drawer', () => {
	it( 'opens as a dialog, traps focus, closes on Esc and returns focus', async () => {
		setup( [ n( 1 ), n( 2 ) ] );
		renderWith( () => null, BOOT );
		await waitFor( () =>
			expect( bell.getAttribute( 'role' ) ).toBe( 'button' )
		);
		expect( bell.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		fireEvent.click( bell );
		const dialog = await screen.findByRole( 'dialog' );
		expect( dialog.getAttribute( 'aria-modal' ) ).toBe( 'true' );
		expect( bell.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		await within( dialog ).findByText( 'Notice 1' );
		expect( dialog.contains( document.activeElement ) ).toBe( true );
		const focusables = dialog.querySelectorAll(
			'a[href], button:not([disabled])'
		);
		act( () => focusables[ focusables.length - 1 ].focus() );
		fireEvent.keyDown( document, { key: 'Tab' } );
		expect( document.activeElement ).toBe( focusables[ 0 ] );
		fireEvent.keyDown( document, { key: 'Tab', shiftKey: true } );
		expect( document.activeElement ).toBe(
			focusables[ focusables.length - 1 ]
		);
		expect( await axe( dialog ) ).toHaveNoViolations();
		fireEvent.keyDown( document, { key: 'Escape' } );
		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).toBeNull()
		);
		expect( document.activeElement ).toBe( bell );
		expect( bell.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'keeps the count badge from the admin bar in step and removes it at zero', async () => {
		// Built node by node, as AdminBar.php renders it (count badge plus screen-reader sentence).
		const label = bell.querySelector( '.ab-label' );
		label.textContent = 'BuddyBot';
		const badge = document.createElement( 'span' );
		badge.className = 'bbai-bell__count';
		badge.textContent = '2';
		const sr = document.createElement( 'span' );
		sr.className = 'screen-reader-text';
		sr.textContent = 'BuddyBot: 2 new';
		bell.append( badge, sr );
		setup( [ n( 1 ), n( 2 ) ] );
		renderWith( () => null, BOOT );
		await waitFor(
			() =>
				expect( bell.getAttribute( 'aria-label' ) ).toBe(
					'Notifications, 2 unread'
				),
			{ timeout: 10000 }
		);
		expect( label.textContent ).toBe( 'BuddyBot' );
		expect( badge.textContent ).toBe( '2' );
		fireEvent.click( bell );
		const dialog = await screen.findByRole(
			'dialog',
			{},
			{ timeout: 10000 }
		);
		await within( dialog ).findByText( 'Notice 1', {}, { timeout: 10000 } );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Mark all as read' } )
		);
		await waitFor(
			() =>
				expect( bell.querySelector( '.bbai-bell__count' ) ).toBeNull(),
			{ timeout: 10000 }
		);
		expect( bell.querySelector( '.screen-reader-text' ) ).toBeNull();
		expect( label.textContent ).toBe( 'BuddyBot' );
	}, 30000 );

	it( 'each notice shows an icon from its category with a screen-reader word (DQ-22)', async () => {
		setup( [
			n( 1, { category: 'error' } ),
			n( 2, { category: 'warning' } ),
			n( 3, { category: 'success' } ),
			n( 4, { category: 'info' } ),
			n( 5 ),
		] );
		renderWith( () => null, BOOT );
		await waitFor( () =>
			expect( bell.getAttribute( 'role' ) ).toBe( 'button' )
		);
		fireEvent.click( bell );
		const dialog = await screen.findByRole( 'dialog' );
		await within( dialog ).findByText( 'Notice 5' );
		const kinds = [ ...dialog.querySelectorAll( '.bbai-notice' ) ].map(
			( li ) => {
				const cat = li.querySelector( '.bbai-notice__cat' );
				return [
					[ ...cat.classList ].pop(),
					cat.querySelector( '.screen-reader-text' ).textContent,
					!! cat.querySelector( '.dashicon' ),
				];
			}
		);
		expect( kinds ).toEqual( [
			[ 'bbai-notice__cat--error', 'Error', true ],
			[ 'bbai-notice__cat--warning', 'Warning', true ],
			[ 'bbai-notice__cat--success', 'Success', true ],
			[ 'bbai-notice__cat--info', 'Information', true ],
			[ 'bbai-notice__cat--info', 'Information', true ],
		] );
		expect( categoryInfo( 'weird' ).key ).toBe( 'info' );
		let res;
		await act( async () => {
			res = await axe( dialog );
		} );
		expect( res ).toHaveNoViolations();
	} );

	it( 'mark all as read updates the count and offers Undo', async () => {
		const calls = setup( [ n( 1 ), n( 2 ) ] );
		const { registry } = renderWith( () => null, BOOT );
		fireEvent.click( bell );
		const dialog = await screen.findByRole( 'dialog' );
		await within( dialog ).findByText( 'Notice 1' );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Mark all as read' } )
		);
		await waitFor( () =>
			expect( bell.querySelector( '.ab-label' ).textContent ).toBe(
				'BuddyBot'
			)
		);
		const undo = await screen.findByRole( 'button', { name: 'Undo' } );
		await act( async () => fireEvent.click( undo ) );
		await waitFor( () =>
			expect(
				calls.filter( ( c ) => /\/unread$/.test( c.route ) ).length
			).toBe( 2 )
		);
		expect( registry ).toBeTruthy();
	} );
} );

describe( 'notifications tab', () => {
	it( 'manual task without steps shows the ask-an-editor line', async () => {
		setup( [
			n( 1, { type: 'manual_task', group: 'needs_you', steps: [] } ),
			n( 2, {
				type: 'manual_task',
				group: 'needs_you',
				steps: [ 'Open the post', 'Add an image' ],
				why: 'Images need you',
				link: 'https://evil.test/wp-admin/x',
			} ),
		] );
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai&tab=notifications&filter=manual'
		);
		const { container } = renderWith( Tabs, BOOT );
		await screen.findByText(
			'Ask an editor of this post to do this step.'
		);
		expect(
			screen.getByText( 'Add an image' ).closest( 'ol' )
		).toBeTruthy();
		expect( screen.queryByText( 'Show me where' ) ).toBeNull();
		expect(
			container.querySelector( 'a[href^="https://evil"]' )
		).toBeNull();
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'counts stay equal after read, unread, dismiss and complete', async () => {
		const items = [
			n( 1 ),
			n( 2 ),
			n( 3, {
				type: 'manual_task',
				group: 'needs_you',
				steps: [ 'Do it' ],
			} ),
		];
		setup( items, {
			'POST /notices/3/complete': {
				...items[ 2 ],
				done: true,
				read: true,
			},
		} );
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai&tab=notifications'
		);
		renderWith( Tabs, BOOT );
		await screen.findByText( 'Notice 1' );
		const same = ( k ) => {
			const c = counts();
			expect( c.bar ).toBe( k ? `BuddyBot: ${ k } new` : 'BuddyBot' );
			expect( c.label ).toBe( `Notifications, ${ k } unread` );
			expect( c.tab ).toBe( String( k ) );
		};
		await waitFor( () => same( 3 ) );
		const row = ( id ) =>
			document.querySelector( `.bbai-notice[data-id="${ id }"]` );
		fireEvent.click(
			within( row( 1 ) ).getByRole( 'button', { name: 'Mark as read' } )
		);
		await waitFor( () => same( 2 ) );
		fireEvent.click(
			within( row( 1 ) ).getByRole( 'button', { name: 'Mark as unread' } )
		);
		await waitFor( () => same( 3 ) );
		fireEvent.click(
			within( row( 2 ) ).getByRole( 'button', { name: 'Dismiss' } )
		);
		await waitFor( () => same( 2 ) );
		fireEvent.click(
			within( row( 3 ) ).getByRole( 'button', { name: 'Mark as done' } )
		);
		await waitFor( () => same( 1 ) );
		expect( screen.getByText( 'Done (1)' ) ).toBeTruthy();
	} );

	it( 'empty and error states are accessible', async () => {
		setup( [] );
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai&tab=notifications'
		);
		const r = renderWith( Tabs, BOOT );
		await screen.findByText( 'You are up to date.' );
		expect( await axe( r.container ) ).toHaveNoViolations();
		r.unmount();
		mockRoutes( {
			'GET /notices': { reject: { code: 'x', message: 'Boom' } },
		} );
		const e = renderWith( Tabs, BOOT );
		await screen.findAllByText( 'Could not load your notifications.' );
		expect( await axe( e.container ) ).toHaveNoViolations();
	} );
} );

describe( 'safeAdminLink', () => {
	it( 'keeps only same-site admin URLs', () => {
		const a = 'https://example.test/wp-admin/';
		expect(
			safeAdminLink( 'https://example.test/wp-admin/post.php?post=1', a )
		).toContain( 'post.php' );
		expect( safeAdminLink( 'post.php?post=1', a ) ).toBe(
			'https://example.test/wp-admin/post.php?post=1'
		);
		expect( safeAdminLink( 'https://evil.test/wp-admin/', a ) ).toBe( '' );
		expect( safeAdminLink( 'https://example.test/about/', a ) ).toBe( '' );
		expect( safeAdminLink( 'javascript:alert(1)', a ) ).toBe( '' );
	} );
} );
