import { render, screen } from '@testing-library/react';
import ErrorBoundary from '../ErrorBoundary';

function Boom() {
	throw new Error( 'kaput' );
}

describe( 'ErrorBoundary', () => {
	it( 'shows the generic error and logs the message once', () => {
		const onLog = jest.fn();
		const { rerender } = render(
			<ErrorBoundary onLog={ onLog }>
				<Boom />
			</ErrorBoundary>
		);
		rerender(
			<ErrorBoundary onLog={ onLog }>
				<Boom />
			</ErrorBoundary>
		);
		expect(
			screen.getAllByText( /Something went wrong/ ).length
		).toBeGreaterThan( 0 );
		expect( onLog ).toHaveBeenCalledTimes( 1 );
		expect( onLog ).toHaveBeenCalledWith( 'kaput' );
		expect( console ).toHaveErrored();
	} );
} );
