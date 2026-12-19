import { render } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import PlansTable from '../PlansTable';

expect.extend( toHaveNoViolations );

const PLANS = [ 'free', 'pro' ].map( ( plan, i ) => ( {
	plan,
	label: i ? 'BuddyBot Pro' : 'BuddyBot Free',
	current: false,
	price_usd_year: null,
	sites: 1,
	suggestions_per_month: 10,
	new_posts_per_month: 3,
	scheduled_min_interval_hours: 24,
	providers_connected: 1,
	history_retention_days: 30,
	detectors: {},
} ) );

function sizes( scroll, client ) {
	jest.spyOn(
		window.HTMLElement.prototype,
		'scrollWidth',
		'get'
	).mockReturnValue( scroll );
	jest.spyOn(
		window.HTMLElement.prototype,
		'clientWidth',
		'get'
	).mockReturnValue( client );
}

describe( 'PlansTable scroll wrapper (WP-21c)', () => {
	afterEach( () => jest.restoreAllMocks() );

	it( 'keeps the table in its own focusable scroll region', async () => {
		const { container } = render( <PlansTable plans={ PLANS } /> );
		const wrap = container.querySelector( '.bbai-plans-table-wrap' );
		expect( wrap.getAttribute( 'role' ) ).toBe( 'region' );
		expect( wrap.getAttribute( 'tabindex' ) ).toBe( '0' );
		expect( wrap.getAttribute( 'aria-label' ) ).toBe(
			'What each plan includes'
		);
		expect( wrap.querySelector( 'table.bbai-plans-table' ) ).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	it( 'shows the scroll hint only when the table is wider than its box', () => {
		sizes( 760, 500 );
		const wide = render( <PlansTable plans={ PLANS } /> );
		expect( wide.container.textContent ).toContain(
			'Scroll sideways to see every column.'
		);
		wide.unmount();
		jest.restoreAllMocks();
		sizes( 500, 500 );
		const fits = render( <PlansTable plans={ PLANS } /> );
		expect( fits.container.textContent ).not.toContain( 'Scroll sideways' );
	} );
} );
