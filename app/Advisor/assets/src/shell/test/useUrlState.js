import { act, render, screen } from '@testing-library/react';
import useUrlState, { readArg } from '../useUrlState';

const TABS = [ 'overview', 'notifications' ];

function Probe() {
	const [ tab, setTab ] = useUrlState( 'tab', TABS, 'overview' );
	return (
		<button onClick={ () => setTab( 'nope' ) } data-tab={ tab }>
			{ tab }
		</button>
	);
}

describe( 'useUrlState', () => {
	it( 'falls back to the default for unknown or missing values', () => {
		expect( readArg( '?tab=evil', 'tab', TABS, 'overview' ) ).toBe(
			'overview'
		);
		expect( readArg( '', 'tab', TABS, 'overview' ) ).toBe( 'overview' );
		expect( readArg( '?tab=notifications', 'tab', TABS, 'overview' ) ).toBe(
			'notifications'
		);
	} );

	it( 'reads the URL and replaces unknown values with the default', () => {
		window.history.replaceState(
			null,
			'',
			'/?page=bbai&tab=notifications'
		);
		render( <Probe /> );
		const btn = screen.getByRole( 'button' );
		expect( btn.dataset.tab ).toBe( 'notifications' );
		act( () => btn.click() );
		expect( btn.dataset.tab ).toBe( 'overview' );
		expect( window.location.search ).toBe( '?page=bbai' );
	} );
} );
