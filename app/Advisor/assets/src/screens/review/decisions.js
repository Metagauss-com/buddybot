/**
 * Decision requests for the Review workspace (WP-19c): apply, discard, undo-discard,
 * regenerate, undo an applied change and mark a manual task done. Plain async functions that
 * return `{ ok, data }` or `{ ok:false, error }`; callers keep undo tokens in component state
 * only (never the store or the URL). Apply never runs without `base_hash` and an explicit click.
 */
import { __ } from '@wordpress/i18n';
import { get, post } from '../../api/client';
import { effectiveDecisions, viewOps } from '../../store/detail';

// Reason chips of the permanent discard dialog (09b r.discard.reason.*) -> DiscardService::REASONS.
export const PERM_REASONS = () => [
	{
		code: 'not_relevant',
		label: __(
			'Not relevant to my site',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'already_covered',
		label: __(
			'Already covered',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'off_brand',
		label: __(
			'Does not fit my brand',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'factual_doubt',
		label: __(
			'Facts are wrong',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'other',
		label: __( 'Other', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	},
];

// Regenerate reason chips (07 SUG-090 subset of DiscardService::REASONS).
export const REGEN_REASONS = () => [
	{
		code: 'wrong_angle',
		label: __(
			'Wrong angle',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'too_generic',
		label: __(
			'Too generic',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'wrong_tone',
		label: __(
			'Wrong tone',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'already_covered',
		label: __(
			'Already covered',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'factual_doubt',
		label: __(
			'Facts look doubtful',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'too_long',
		label: __(
			'Too long',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'too_short',
		label: __(
			'Too short',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	},
	{
		code: 'other',
		label: __( 'Other', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	},
];

export const NOTE_MAX = 300;
export const REGEN_MAX_MS = 10 * 60 * 1000;

/**
 * Note as plain text: control characters removed, at most NOTE_MAX characters.
 *
 * @param {string} text Raw note.
 * @return {string} Clean note.
 */
export function cleanNote( text ) {
	return String( text || '' )
		.replace( /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '' )
		.slice( 0, NOTE_MAX );
}

/**
 * Accepted op ids (19b stores decisions by index; the body sends the op ids).
 *
 * @param {Object} entry Detail entry.
 * @return {string[]} Op ids.
 */
export function acceptedOps( entry ) {
	const map = effectiveDecisions( entry );
	return viewOps( entry )
		.filter( ( op ) => map[ op.index ] === 'accept' )
		.map( ( op ) => String( op.op_id ) );
}

/**
 * Error code without the `bbai_` prefix.
 *
 * @param {Object} e Normalised error.
 * @return {string} Code.
 */
export const code = ( e ) =>
	String( ( e && e.code ) || '' ).replace( /^bbai_/, '' );

/**
 * Server message when it is catalogue text (bbai_ codes), else the fallback.
 *
 * @param {Object} e        Normalised error.
 * @param {string} fallback Fallback text.
 * @return {string} Text.
 */
export function errorText( e, fallback ) {
	if (
		e &&
		/^bbai_/.test( String( e.code || '' ) ) &&
		typeof e.message === 'string' &&
		e.message
	) {
		return e.message;
	}
	return fallback;
}

/**
 * GMT 'Y-m-d H:i:s' to ms, clamped to [now, now + 10 s] (server clock is the authority).
 *
 * @param {string} gmt Time.
 * @param {number} now Now in ms.
 * @return {number} Deadline in ms.
 */
export function undoDeadline( gmt, now = Date.now() ) {
	const t = Date.parse( String( gmt || '' ).replace( ' ', 'T' ) + 'Z' );
	const max = now + 10000;
	if ( Number.isNaN( t ) ) {
		return max;
	}
	return Math.max( now, Math.min( t, max ) );
}

async function call( fn ) {
	try {
		return { ok: true, data: await fn() };
	} catch ( error ) {
		return { ok: false, error };
	}
}

/**
 * POST /apply. Refuses locally without a base hash (never sent).
 *
 * @param {number} id    Suggestion id.
 * @param {Object} entry Detail entry.
 * @return {Promise<Object>} Result.
 */
export function applySuggestion( id, entry ) {
	const item = entry && entry.item;
	const baseHash = item && item.base_hash;
	if ( ! baseHash ) {
		return Promise.resolve( {
			ok: false,
			error: { code: 'bbai_stale_suggestion', message: '', data: {} },
		} );
	}
	return call( () =>
		post( `/suggestions/${ Number( id ) }/apply`, {
			base_hash: baseHash,
			accept_ops: acceptedOps( entry ),
			input_values: ( item && item.input_values ) || {},
		} )
	);
}

export const discardIdea = ( id ) =>
	call( () =>
		post( `/suggestions/${ Number( id ) }/discard`, {
			mode: 'idea',
			reason_code: 'other',
		} )
	);

export const discardPermanent = ( id, reasonCode ) =>
	call( () =>
		post( `/suggestions/${ Number( id ) }/discard`, {
			mode: 'permanent',
			reason_code: reasonCode || 'other',
			confirm: true,
		} )
	);

export const undoDiscard = ( id, token ) =>
	call( () =>
		post( `/suggestions/${ Number( id ) }/undo-discard`, { token } )
	);

export const regenerate = ( id, reasons, note ) =>
	call( () =>
		post( `/suggestions/${ Number( id ) }/regenerate`, {
			reasons: reasons.slice( 0, 8 ),
			note: cleanNote( note ),
		} )
	);

export const undoApplied = ( id ) =>
	call( () =>
		post( `/suggestions/${ Number( id ) }/undo`, { confirm: true } )
	);

export const taskDone = ( id ) =>
	call( () =>
		post( `/suggestions/${ Number( id ) }/task-done`, { done: true } )
	);

export const fetchItem = ( id ) =>
	call( () => get( `/suggestions/${ Number( id ) }` ) );

/**
 * The newest suggestion whose parent is `id` (the regenerated version), or null.
 *
 * @param {number} id Parent id.
 * @return {Promise<Object|null>} Row.
 */
export async function findChild( id ) {
	const res = await call( () =>
		get( '/suggestions', { per_page: 20, orderby: 'id', order: 'desc' } )
	);
	if ( ! res.ok || ! Array.isArray( res.data ) ) {
		return null;
	}
	return (
		res.data.find( ( r ) => Number( r.parent_id ) === Number( id ) ) || null
	);
}
