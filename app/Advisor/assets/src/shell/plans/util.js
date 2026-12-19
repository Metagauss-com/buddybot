/**
 * Plan text helpers (WP-20c). Numbers and labels come from GET /entitlements; nothing here
 * knows a plan name or a price (LIC-004).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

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

/**
 * Usage numbers of one meter.
 *
 * @param {Object|undefined} u Usage entry ({ used, limit, window_end_gmt }).
 * @return {{used:number,limit:number,unlimited:boolean,pct:number,end:string}|null} Numbers or null.
 */
export function meterOf( u ) {
	if ( ! u || typeof u !== 'object' ) {
		return null;
	}
	const used = Math.max( 0, Number( u.used ) || 0 );
	const limit = Number( u.limit );
	const unlimited = ! Number.isFinite( limit ) || limit < 0;
	return {
		used,
		limit: unlimited ? -1 : limit,
		unlimited,
		pct:
			unlimited || limit === 0 ? 0 : Math.round( ( used / limit ) * 100 ),
		end: u.window_end_gmt || '',
	};
}

/**
 * @param {number} hours Minimum gap between scheduled runs.
 * @return {string} "Weekly", "Daily", "Every 3 days", "Every 12 hours".
 */
export function cadenceText( hours ) {
	const h = Number( hours ) || 0;
	if ( h <= 0 ) {
		return __(
			'Any time',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	if ( h >= 168 && h % 168 === 0 ) {
		return h === 168
			? __( 'Weekly', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
			: sprintf(
					/* translators: %d: number of weeks. */
					__(
						'Every %d weeks',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					h / 168
				);
	}
	if ( h % 24 === 0 ) {
		const d = h / 24;
		return d === 1
			? __( 'Daily', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
			: sprintf(
					/* translators: %d: number of days. */
					_n(
						'Every %d day',
						'Every %d days',
						d,
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					d
				);
	}
	return sprintf(
		/* translators: %d: number of hours. */
		_n(
			'Every %d hour',
			'Every %d hours',
			h,
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		h
	);
}
