/**
 * Setup helpers: task order, titles, money formatting, budget suggestion (WP-18b).
 */
import { __ } from '@wordpress/i18n';

/** UI order (SRS 09 4.1) = server ids (D-119). */
export const TASK_IDS = [
	'consent',
	'google',
	'ai',
	'voice',
	'budget',
	'estimate',
	'finish',
];

export const CONSENT_VERSION = 1;

export function taskTitle( id ) {
	switch ( id ) {
		case 'consent':
			return __(
				'Welcome and data use',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'google':
			return __(
				'Connect Google',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'ai':
			return __(
				'Connect an AI service',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'voice':
			return __(
				'Voice and tone',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'budget':
			return __(
				'Set a budget',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'estimate':
			return __(
				'First-run estimate',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Finish',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

/**
 * One-line subtitle under a step title (DQ-11).
 *
 * @param {string} id Task id.
 * @return {string} Summary.
 */
export function taskSummary( id ) {
	switch ( id ) {
		case 'consent':
			return __(
				'Review what data is used and shared',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'google':
			return __(
				'Site Kit, sign in, service account or CSV',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'ai':
			return __(
				'Service, key and model',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'voice':
			return __(
				'How suggestions should sound',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'budget':
			return __(
				'Spending cap and what happens when it is reached',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'estimate':
			return __(
				'What the first run is likely to cost',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Check your choices and open BuddyBot',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

/**
 * Short lock reason for the step subtitle (DQ-11); the long text stays in lockReason().
 *
 * @param {string} reason Lock reason code.
 * @return {string} Text.
 */
export function lockShort( reason ) {
	if ( reason === 'locked_connect' ) {
		return __(
			'Locked: connect Google (step 2) and an AI service (step 3) first',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return __(
		'Locked: finish step 1 first',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
}

export function lockReason( reason ) {
	if ( reason === 'locked_connect' ) {
		return __(
			'Connect Google (step 2) and an AI service (step 3) first.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return __(
		'Finish step 1 first. It explains what data is used and unlocks the other steps.',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
}

/**
 * Formats micro-dollars as currency (UIX-063 "about" values are added by the caller).
 *
 * @param {number} micros Micro-dollars.
 * @return {string} Money.
 */
export function money( micros ) {
	const value = ( Number( micros ) || 0 ) / 1000000;
	try {
		return new Intl.NumberFormat( undefined, {
			style: 'currency',
			currency: 'USD',
		} ).format( value );
	} catch {
		return '$' + value.toFixed( 2 );
	}
}

/**
 * Suggested monthly cap: 1.4 x expected, rounded up to whole dollars, floor $5.
 *
 * @param {number} expectedMicros Expected micro-dollars.
 * @return {number} Micro-dollars.
 */
export function suggestCap( expectedMicros ) {
	const dollars = Math.ceil(
		( ( Number( expectedMicros ) || 0 ) * 1.4 ) / 1000000
	);
	return Math.max( 5, dollars ) * 1000000;
}

/**
 * Task number (1-based) for an id.
 *
 * @param {string} id Task id.
 * @return {number} Number.
 */
export function taskNumber( id ) {
	return TASK_IDS.indexOf( id ) + 1;
}

/**
 * Reads the open task id from a hash such as #task-3.
 *
 * @param {string} hash location.hash.
 * @return {string} Task id or ''.
 */
export function taskFromHash( hash ) {
	const m = /^#task-([1-7])$/.exec( String( hash || '' ) );
	return m ? TASK_IDS[ Number( m[ 1 ] ) - 1 ] : '';
}
