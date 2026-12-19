/**
 * Overview helpers (WP-18c).
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Formats a GMT datetime ('Y-m-d H:i:s') as a local date and time.
 *
 * @param {string} gmt GMT datetime.
 * @return {string} Text or ''.
 */
export function when( gmt ) {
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
			timeStyle: 'short',
		} ).format( new Date( t ) );
	} catch {
		return new Date( t ).toISOString();
	}
}

/**
 * Delta in words (never colour alone): "120 more than the 28 days before".
 *
 * @param {number}  now           This window.
 * @param {number}  before        Previous window.
 * @param {boolean} lowerIsBetter Lower is better (position).
 * @return {string} Text.
 */
export function deltaText( now, before, lowerIsBetter = false ) {
	const a = Number( now ) || 0;
	const b = Number( before ) || 0;
	const diff = a - b;
	if ( diff === 0 ) {
		return __(
			'Same as the 28 days before',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	const abs = Math.abs( diff ).toLocaleString();
	const better = lowerIsBetter ? diff < 0 : diff > 0;
	return better
		? sprintf(
				/* translators: %1$s: change amount. */
				__(
					'%1$s better than the 28 days before',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				abs
			)
		: sprintf(
				/* translators: %1$s: change amount. */
				__(
					'%1$s worse than the 28 days before',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				abs
			);
}

/**
 * Delta chip data (WP-QA-d7, DQ-16): percent change vs the window before, rounded to one
 * decimal. `pct` is null when there is no earlier value to compare with.
 *
 * @param {number}  now           This window.
 * @param {number}  before        Previous window.
 * @param {boolean} lowerIsBetter Lower is better (position).
 * @return {{pct:(number|null),tone:string,up:boolean}} Chip data; tone good|bad|same.
 */
export function deltaChip( now, before, lowerIsBetter = false ) {
	const a = Number( now ) || 0;
	const b = Number( before ) || 0;
	const diff = a - b;
	const pct =
		b > 0 ? Math.round( ( Math.abs( diff ) / b ) * 1000 ) / 10 : null;
	if ( diff === 0 ) {
		return { pct: 0, tone: 'same', up: false };
	}
	const better = lowerIsBetter ? diff < 0 : diff > 0;
	return { pct, tone: better ? 'good' : 'bad', up: diff > 0 };
}

/**
 * Admin URL helper.
 *
 * @param {string} adminUrl Boot adminUrl.
 * @param {Object} args     Query args for admin.php.
 * @return {string} URL.
 */
export function adminPage( adminUrl, args ) {
	const q = new URLSearchParams( args ).toString();
	return `${ adminUrl || '' }admin.php?${ q }`;
}
