import { createPoller, FAST_MS, SLOW_MS } from '../polling';

function fakeDoc() {
	const listeners = {};
	return {
		visibilityState: 'visible',
		addEventListener: ( t, f ) => ( listeners[ t ] = f ),
		removeEventListener: ( t ) => delete listeners[ t ],
		fire( state ) {
			this.visibilityState = state;
			if ( listeners.visibilitychange ) {
				listeners.visibilitychange();
			}
		},
	};
}

describe( 'createPoller', () => {
	beforeEach( () => jest.useFakeTimers() );
	afterEach( () => jest.useRealTimers() );

	it( 'polls every 5 s while active, then 15 s after 2 minutes', async () => {
		let t = 0;
		const poll = jest.fn( () => Promise.resolve() );
		const p = createPoller( {
			poll,
			isActive: () => true,
			doc: fakeDoc(),
			now: () => t,
		} );
		p.start();
		await jest.advanceTimersByTimeAsync( FAST_MS );
		expect( poll ).toHaveBeenCalledTimes( 1 );
		t = 121000;
		await jest.advanceTimersByTimeAsync( FAST_MS );
		expect( poll ).toHaveBeenCalledTimes( 2 );
		await jest.advanceTimersByTimeAsync( FAST_MS );
		expect( poll ).toHaveBeenCalledTimes( 2 );
		await jest.advanceTimersByTimeAsync( SLOW_MS - FAST_MS );
		expect( poll ).toHaveBeenCalledTimes( 3 );
		p.stop();
	} );

	it( 'stops when the tab is hidden and when no run is active', async () => {
		const doc = fakeDoc();
		let active = true;
		const poll = jest.fn( () => Promise.resolve() );
		const p = createPoller( { poll, isActive: () => active, doc } );
		p.start();
		doc.fire( 'hidden' );
		expect( p.isScheduled() ).toBe( false );
		await jest.advanceTimersByTimeAsync( SLOW_MS * 2 );
		expect( poll ).not.toHaveBeenCalled();
		doc.fire( 'visible' );
		expect( p.isScheduled() ).toBe( true );
		active = false;
		await jest.advanceTimersByTimeAsync( FAST_MS );
		expect( poll ).toHaveBeenCalledTimes( 1 );
		expect( p.isScheduled() ).toBe( false );
		p.stop();
	} );
} );
