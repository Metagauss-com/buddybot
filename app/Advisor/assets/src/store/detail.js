/**
 * Suggestion detail slice (WP-19b). `detail[id]` = { item, preview, isLoading, error,
 * previewError, decisions }. `item` is GET /suggestions/{id}; `preview` is
 * GET /suggestions/{id}/preview?format=ops (null when not fetched, forbidden or stale);
 * `decisions` is the local per-change map index => accept|reject (null = defaults).
 * Input values never enter logs; the slice keeps only what the server returned.
 */
import { createSelector } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { get, request } from '../api/client';

export const GENERATING = [ 'regenerate_requested', 'accepted' ];
export const READ_ONLY = [
	'applied',
	'discarded_idea',
	'discarded_permanent',
	'superseded',
	'expired',
];
const PASS = [ '', 'pass', 'passed', 'ok', 'accept' ];

export const EMPTY_DETAIL = {
	item: null,
	preview: null,
	isLoading: false,
	error: null,
	previewError: null,
	decisions: null,
};

export function detailReducer( detail = {}, action ) {
	switch ( action.type ) {
		case 'DETAIL_PATCH': {
			const was = detail[ action.id ] || EMPTY_DETAIL;
			return { ...detail, [ action.id ]: { ...was, ...action.patch } };
		}
		case 'DETAIL_KEEP': {
			const out = {};
			action.ids.forEach( ( id ) => {
				if ( detail[ id ] ) {
					out[ id ] = detail[ id ];
				}
			} );
			return out;
		}
	}
	return detail;
}

/**
 * Whether an error is a 409 stale answer.
 *
 * @param {Object} e Normalised error.
 * @return {boolean} Stale.
 */
export const isStale = ( e ) =>
	!! e &&
	( e.code === 'bbai_stale_suggestion' ||
		( e.data && e.data.status === 409 ) );

/**
 * Whether an error is a 403 answer.
 *
 * @param {Object} e Normalised error.
 * @return {boolean} Forbidden.
 */
export const isForbidden = ( e ) =>
	!! e &&
	( /forbidden/.test( e.code ) || ( e.data && e.data.status === 403 ) );

/**
 * Stored ops of an item (payload.ops).
 *
 * @param {Object} item Item.
 * @return {Array} Ops.
 */
export function payloadOps( item ) {
	const ops = item && item.payload && item.payload.ops;
	return Array.isArray( ops )
		? ops.filter( ( o ) => o && typeof o === 'object' )
		: [];
}

/**
 * Ops to show: the preview ops, else the stored ops in preview shape (no before markup).
 *
 * @param {Object} entry Detail entry.
 * @return {Array} Ops with index.
 */
export function viewOps( entry ) {
	if ( entry.preview && Array.isArray( entry.preview.ops ) ) {
		return entry.preview.ops.map( ( o, index ) => ( { ...o, index } ) );
	}
	return payloadOps( entry.item ).map( ( o, index ) => ( {
		index,
		op_id: o.op_id || `op${ index + 1 }`,
		op: String( o.op || '' ),
		status: 'ok',
		before_markup: '',
		after_markup: String( o.new_html || o.new_value || '' ),
		rationale: String( o.op_reason || '' ),
		readOnly: true,
	} ) );
}

/**
 * Whether the verifier or the sensitive-topic rules flag op `i` (default rejected).
 *
 * @param {Object} item Item.
 * @param {number} i    Op index.
 * @return {boolean} Flagged.
 */
export function isFlagged( item, i ) {
	const payload = ( item && item.payload ) || {};
	const op = payloadOps( item )[ i ] || {};
	if ( op.default_decision === 'reject' ) {
		return true;
	}
	const byIndex = ( list ) =>
		Array.isArray( list ) &&
		list.some( ( c ) => c && Number( c.op_index ) === i );
	if ( byIndex( payload.claims_to_verify ) ) {
		return true;
	}
	const verify = ( item && item.verify ) || {};
	if ( byIndex( verify.flags ) ) {
		return true;
	}
	return ! PASS.includes( String( verify.verdict || '' ).toLowerCase() );
}

/**
 * Whether an op can be decided (not conflict or unsupported).
 *
 * @param {Object} op View op.
 * @return {boolean} Decidable.
 */
export const decidable = ( op ) => op.status === 'ok' && ! op.readOnly;

/**
 * Effective decisions: local map, else stored `op_decisions`, else defaults.
 *
 * @param {Object} entry Detail entry.
 * @return {Object} index => accept|reject.
 */
export function effectiveDecisions( entry ) {
	const ops = viewOps( entry );
	const out = {};
	ops.forEach( ( op ) => {
		out[ op.index ] =
			decidable( op ) && ! isFlagged( entry.item, op.index )
				? 'accept'
				: 'reject';
	} );
	const stored = entry.item && entry.item.op_decisions;
	if ( Array.isArray( stored ) ) {
		stored.forEach( ( d ) => {
			if ( d && d.index in out ) {
				out[ d.index ] = d.decision === 'accept' ? 'accept' : 'reject';
			}
		} );
	}
	if ( entry.decisions ) {
		Object.keys( entry.decisions ).forEach( ( k ) => {
			if ( k in out ) {
				out[ k ] = entry.decisions[ k ];
			}
		} );
	}
	ops.forEach( ( op ) => {
		if ( ! decidable( op ) ) {
			out[ op.index ] = 'reject';
		}
	} );
	return out;
}

/**
 * Needs-input entries with their field key.
 *
 * @param {Object} item Item.
 * @return {Array} Entries.
 */
export function inputEntries( item ) {
	const list =
		item && Array.isArray( item.needs_input ) ? item.needs_input : [];
	return list
		.filter( ( n ) => n && typeof n === 'object' )
		.map( ( n ) => ( { ...n, field: String( n.id || n.key || '' ) } ) )
		.filter( ( n ) => n.field !== '' );
}

/**
 * Required entries without a saved value.
 *
 * @param {Object} item Item.
 * @return {string[]} Field keys.
 */
export function missingInputs( item ) {
	const vals = ( item && item.input_values ) || {};
	return inputEntries( item )
		.filter( ( n ) => n.required )
		.filter( ( n ) => String( vals[ n.field ] ?? '' ).trim() === '' )
		.map( ( n ) => n.field );
}

/**
 * Whether the user can edit the target (D-132: the server's `can_edit` on the item or the
 * preview; older answers without it fall back to input_values / preview presence).
 *
 * @param {Object} entry Detail entry.
 * @return {boolean} Can edit.
 */
export function canEdit( entry ) {
	const item = entry && entry.item;
	if ( item && typeof item.can_edit === 'boolean' ) {
		return item.can_edit;
	}
	if (
		entry &&
		entry.preview &&
		typeof entry.preview.can_edit === 'boolean'
	) {
		return entry.preview.can_edit;
	}
	if (
		item &&
		item.input_values !== null &&
		item.input_values !== undefined
	) {
		return true;
	}
	return !! ( entry && entry.preview ) && ! isForbidden( entry.previewError );
}

export const BLOCKED = {
	inputs: () =>
		__(
			'Fill in the required answers on the right first.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	none: () =>
		__(
			'Accept at least one change first.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	stale: () =>
		__(
			'This post changed after the suggestion was made. Regenerate it to continue.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	run: () =>
		__(
			'A run is changing this suggestion. Wait for it to finish.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	conflict: () =>
		__(
			'Part of this post changed, so some changes cannot be applied.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	locked: () =>
		__(
			'Someone else is editing this post right now.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	no_edit: () =>
		__(
			'Only someone who can edit this post can accept it.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	closed: () =>
		__(
			'This suggestion is closed.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	loading: () =>
		__(
			'Loading the suggestion…',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
};

/**
 * Accept state for 19c: { enabled, reasons[{code,text}] }.
 *
 * @param {Object} entry Detail entry.
 * @return {{enabled:boolean,reasons:Array}} State.
 */
export function acceptState( entry ) {
	const codes = [];
	const item = entry && entry.item;
	if ( ! item ) {
		codes.push( 'loading' );
	} else {
		const status = String( item.status || '' );
		const blockers =
			( entry.preview && entry.preview.accept_blockers ) || [];
		if ( READ_ONLY.includes( status ) || status === 'failed' ) {
			codes.push( 'closed' );
		} else if ( GENERATING.includes( status ) ) {
			codes.push( 'run' );
		} else if ( status === 'stale' || isStale( entry.previewError ) ) {
			codes.push( 'stale' );
		} else {
			if (
				isForbidden( entry.previewError ) ||
				item.can_edit === false
			) {
				codes.push( 'no_edit' );
			}
			if (
				blockers.includes( 'required_inputs' ) ||
				missingInputs( item ).length
			) {
				codes.push( 'inputs' );
			}
			if ( item.type !== 'manual_task' && item.type !== 'new_post' ) {
				const map = effectiveDecisions( entry );
				const any = Object.values( map ).includes( 'accept' );
				if ( blockers.includes( 'no_ops' ) || ! any ) {
					codes.push( 'none' );
				}
			}
			if ( blockers.includes( 'conflict' ) ) {
				codes.push( 'conflict' );
			}
			if ( blockers.includes( 'post_locked' ) ) {
				codes.push( 'locked' );
			}
		}
	}
	const reasons = [ ...new Set( codes ) ].map( ( code ) => ( {
		code,
		text: BLOCKED[ code ](),
	} ) );
	return { enabled: reasons.length === 0, reasons };
}

export const detailActions = {
	fetchDetail:
		( id ) =>
		async ( { dispatch } ) => {
			const n = Number( id );
			dispatch( {
				type: 'DETAIL_PATCH',
				id: n,
				patch: { isLoading: true, error: null, previewError: null },
			} );
			let item;
			try {
				item = await get( `/suggestions/${ n }` );
			} catch ( error ) {
				dispatch( {
					type: 'DETAIL_PATCH',
					id: n,
					patch: { isLoading: false, error },
				} );
				dispatch.noteError( error );
				return null;
			}
			let preview = null;
			let previewError = null;
			if (
				item &&
				item.type !== 'manual_task' &&
				! GENERATING.includes( item.status )
			) {
				try {
					preview = await get( `/suggestions/${ n }/preview`, {
						format: 'ops',
					} );
				} catch ( error ) {
					previewError = error;
					dispatch.noteError( error );
				}
			}
			dispatch( {
				type: 'DETAIL_PATCH',
				id: n,
				patch: {
					item,
					preview,
					previewError,
					isLoading: false,
					error: null,
				},
			} );
			return item;
		},
	keepDetail: ( ids ) => ( {
		type: 'DETAIL_KEEP',
		ids: ids.map( Number ).filter( Boolean ),
	} ),
	setDecisions: ( id, decisions ) => ( {
		type: 'DETAIL_PATCH',
		id: Number( id ),
		patch: { decisions },
	} ),
	setDetailItem: ( id, item ) => ( {
		type: 'DETAIL_PATCH',
		id: Number( id ),
		patch: { item },
	} ),
	/**
	 * PATCH the whole decision list. Local state is kept on failure.
	 *
	 * @param {number} id  Suggestion id.
	 * @param {Object} map index => decision.
	 */
	saveDecisions:
		( id, map ) =>
		async ( { dispatch } ) => {
			const list = Object.keys( map ).map( ( k ) => ( {
				index: Number( k ),
				decision: map[ k ],
			} ) );
			try {
				await request( `/suggestions/${ Number( id ) }`, {
					method: 'PATCH',
					data: { op_decisions: list },
				} );
				return { ok: true };
			} catch ( error ) {
				dispatch.noteError( error );
				return { ok: false, error };
			}
		},
	/**
	 * PATCH input values; the answer replaces the item (status recomputed server-side).
	 *
	 * @param {number} id     Suggestion id.
	 * @param {Object} values key => value.
	 */
	saveInputs:
		( id, values ) =>
		async ( { dispatch } ) => {
			try {
				const item = await request( `/suggestions/${ Number( id ) }`, {
					method: 'PATCH',
					data: { input_values: values },
				} );
				if ( item && item.id ) {
					dispatch( {
						type: 'DETAIL_PATCH',
						id: Number( id ),
						patch: { item },
					} );
				}
				return { ok: true, item };
			} catch ( error ) {
				dispatch.noteError( error );
				return { ok: false, error };
			}
		},
};

export const detailSelectors = {
	getDetail: ( state, id ) => state.detail[ Number( id ) ] || EMPTY_DETAIL,
	getDecisions: createSelector(
		( state, id ) =>
			effectiveDecisions( state.detail[ Number( id ) ] || EMPTY_DETAIL ),
		( state, id ) => [ state.detail[ Number( id ) ] ]
	),
	getAcceptState: createSelector(
		( state, id ) =>
			acceptState( state.detail[ Number( id ) ] || EMPTY_DETAIL ),
		( state, id ) => [ state.detail[ Number( id ) ] ]
	),
	getRefine: ( state ) => state.refine,
};
