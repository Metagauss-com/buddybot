import { fireEvent, render, screen } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import SidebarNav from '../SidebarNav';
import SaveBar from '../SaveBar';
import REAL from '../sections';

expect.extend( toHaveNoViolations );

const SECTIONS = [
	{ id: 'conn', title: 'Connections', group: 'data', icon: 'link' },
	{ id: 'budget', title: 'Token budget', group: 'data', icon: 'coin' },
	{ id: 'trig', title: 'Triggers', group: 'automation', icon: 'clock' },
	{ id: 'x', title: 'No group' },
];

function nav( sections = SECTIONS ) {
	return render(
		<>
			<SidebarNav
				sections={ sections }
				current="conn"
				onSelect={ () => {} }
				statuses={ { conn: '2 connected' } }
				query=""
			/>
			<div role="tabpanel" id="bbai-settings-panel" aria-label="Panel" />
		</>
	);
}

describe( 'settings section list (WP-QA-d4)', () => {
	it( 'DQ-02: one label per group run, hidden from AT; tabs only in the tablist', async () => {
		const r = nav();
		const labels = [
			...r.container.querySelectorAll( '.bbai-settings__group' ),
		];
		expect( labels.map( ( l ) => l.textContent ) ).toEqual( [
			'Data and AI',
			'Automation',
		] );
		labels.forEach( ( l ) => {
			expect( l.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
			expect( l.hasAttribute( 'tabindex' ) ).toBe( false );
		} );
		const tabs = screen.getAllByRole( 'tab' );
		expect( tabs ).toHaveLength( 4 );
		expect( tabs.map( ( t ) => t.tabIndex ) ).toEqual( [ 0, -1, -1, -1 ] );
		tabs[ 0 ].focus();
		fireEvent.keyDown( tabs[ 0 ], { key: 'ArrowDown' } );
		expect( document.activeElement ).toBe( tabs[ 1 ] );
		expect(
			tabs[ 0 ].querySelector( 'svg[aria-hidden="true"]' )
		).toBeTruthy();
		expect( tabs[ 3 ].querySelector( 'svg' ) ).toBeNull();
		expect(
			screen.getByRole( 'tab', { name: /^Connections/ } )
		).toBeTruthy();
		expect( await axe( r.container ) ).toHaveNoViolations();
	} );

	it( 'DQ-02: every real section has a known group and icon, groups in order', () => {
		const groups = REAL.map( ( s ) => s.group );
		expect( groups ).toEqual( [
			'data',
			'data',
			'automation',
			'automation',
			'content',
			'content',
			'account',
			'account',
			'account',
		] );
		const r = nav( REAL );
		expect(
			r.container.querySelectorAll( '.bbai-settings__group' )
		).toHaveLength( 4 );
		expect(
			r.container.querySelectorAll( '.bbai-settings__tab-icon' )
		).toHaveLength( REAL.length );
	} );

	it( 'DQ-09: Discard is a secondary button', () => {
		render(
			<SaveBar
				dirty
				saving={ false }
				onSave={ () => {} }
				onDiscard={ () => {} }
			/>
		);
		const discard = screen.getByRole( 'button', {
			name: 'Discard changes',
		} );
		expect( discard.className ).toContain( 'is-secondary' );
	} );
} );
