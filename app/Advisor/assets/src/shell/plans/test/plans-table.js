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
	impact_estimates: i ? 'full' : 'basic',
	extras: { multi_provider: !! i, white_label: false },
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

	it( 'lists features only: no counts, days, hours or limit words (F-01)', () => {
		const { container } = render( <PlansTable plans={ PLANS } /> );
		const text = container.textContent;
		expect( text ).toContain( 'Core checks' );
		expect( text ).toContain( 'Several AI services' );
		expect( text ).toContain( 'Basic' );
		expect( text ).toContain( 'Full' );
		expect( text ).not.toMatch(
			/a month|\bdays?\b|\bhours?\b|Weekly|No fixed limit|History kept|Scheduled runs/
		);
	} );
} );
