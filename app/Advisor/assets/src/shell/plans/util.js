/**
 * Plan text helpers (WP-20c, F-01). Numbers and labels come from GET /entitlements; nothing here
 * knows a plan name or a price (LIC-004).
 */
/**
 * A GMT datetime as a local date without the time.
 *
 * @param {string} gmt GMT datetime ('Y-m-d H:i:s').
 * @return {string} Text or ''.
 */
export function dateOnly( gmt ) {
	if ( ! gmt ) {
		return '';
	}
	const t = Date.parse( String( gmt ).replace( ' ', 'T' ) + 'Z' );
	if ( Number.isNaN( t ) ) {
		return '';
	}
	try {
		return new Intl.DateTimeFormat( undefined, {
			dateStyle: 'medium',
		} ).format( new Date( t ) );
	} catch {
		return new Date( t ).toISOString().slice( 0, 10 );
	}
}
