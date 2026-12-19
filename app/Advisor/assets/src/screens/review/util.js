/**
 * Review screen helpers (WP-19a): status/type words + icons, queue and list queries, URL args,
 * discard reasons and bulk failure text.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export const PER_PAGE = 50;
export const MAX_BULK = 50;
export const VIEWS = [ 'workspace', 'list', 'results', 'history' ];
// "Least effort" has no backing field in the list rows (gap, WP-19a).
export const SORTS = [ 'impact', 'new' ];

// Queue default (SUG-153, UIX-056). `superseded` and `failed` are never listed (SUG-080).
export const QUEUE_STATUSES = [
	'proposed',
	'needs_input',
	'stale',
	'expired',
	'regenerate_requested',
];

// Queue rows that cannot be accepted until refreshed (DQ-28): not in the menu badge count.
export const REFRESH_STATUSES = [ 'stale', 'expired', 'regenerate_requested' ];

// Titles are stored cut at 190 characters (Finalize_Stage, mb_substr); DQ-29.
export const TITLE_CUT = 190;

/**
 * Display title: a stored title that reached the 190-character cut ends mid-word, so it is
 * shortened to the last word boundary with an ellipsis. `cut` tells the caller to add the stored
 * text as a tooltip.
 *
 * @param {string} title Stored title.
 * @return {{text:string,cut:boolean}} Display text.
 */
export function displayTitle( title ) {
	const t = String( title || '' );
	if ( [ ...t ].length < TITLE_CUT ) {
		return { text: t, cut: false };
	}
	const space = t.lastIndexOf( ' ' );
	const base = ( space > 0 ? t.slice( 0, space ) : t ).replace(
		/[\s,;:.\-]+$/,
		''
	);
	return { text: base + '\u2026', cut: true };
}

/**
 * Impact level from the stored priority (Finalize_Stage::priority: plan order plus the
 * expected-impact bonus; the "Impact" sort orders by it). DQ-32.
 *
 * @param {*} priority Stored priority.
 * @return {?{level:string,bars:number,label:string}} Level or null without a priority.
 */
export function impactInfo( priority ) {
	const p = Number( priority );
	if ( ! Number.isFinite( p ) || p <= 0 ) {
		return null;
	}
	if ( p >= 70 ) {
		return {
			level: 'high',
			bars: 3,
			label: __(
				'High impact',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		};
	}
	if ( p >= 40 ) {
		return {
			level: 'medium',
			bars: 2,
			label: __(
				'Medium impact',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		};
	}
	return {
		level: 'low',
		bars: 1,
		label: __(
			'Low impact',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
	};
}

// List view filter: every status except `superseded`.
export const LIST_STATUSES = [
	'proposed',
	'needs_input',
	'regenerate_requested',
	'accepted',
	'applied',
	'discarded_idea',
	'discarded_permanent',
	'stale',
	'expired',
	'failed',
];

export const TYPES = [
	'edit_existing',
	'new_post',
	'merge_redirect',
	'manual_task',
	'media_alt',
];

// DiscardService::REASONS order.
export const REASONS = [
	'not_relevant',
	'off_brand',
	'already_covered',
	'wrong_audience',
	'low_quality',
	'wrong_angle',
	'too_generic',
	'wrong_tone',
	'factual_doubt',
	'too_long',
	'too_short',
	'other',
];

/**
 * Status word + dashicon (never colour alone).
 *
 * @param {string} status Suggestion status.
 * @return {{label:string,icon:string}} Chip.
 */
export function statusInfo( status ) {
	switch ( status ) {
		case 'proposed':
			return {
				label: __(
					'Ready to review',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'visibility',
			};
		case 'needs_input':
			return {
				label: __(
					'Needs your input',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'edit',
			};
		case 'regenerate_requested':
		case 'accepted':
			return {
				label: __(
					'Being written',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'update',
			};
		case 'applied':
			return {
				label: __(
					'Accepted',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'yes-alt',
			};
		case 'discarded_idea':
			return {
				label: __(
					'Discarded',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'dismiss',
			};
		case 'discarded_permanent':
			return {
				label: __(
					'Never again',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'hidden',
			};
		case 'stale':
			return {
				label: __(
					'Post changed',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'warning',
			};
		case 'expired':
			return {
				label: __(
					'Expired',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'clock',
			};
		case 'failed':
			return {
				label: __(
					'Could not be written',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'no',
			};
		case 'superseded':
			return {
				label: __(
					'Replaced',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'backup',
			};
	}
	return { label: String( status || '' ), icon: 'marker' };
}

/**
 * Type word + dashicon.
 *
 * @param {string} type Suggestion type.
 * @return {{label:string,icon:string}} Type.
 */
export function typeInfo( type ) {
	switch ( type ) {
		case 'edit_existing':
			return {
				label: __(
					'Edit existing',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'edit-page',
			};
		case 'new_post':
			return {
				label: __(
					'New post',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'welcome-add-page',
			};
		case 'merge_redirect':
			return {
				label: __(
					'Merge and redirect',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'randomize',
			};
		case 'manual_task':
			return {
				label: __(
					'Task for you',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'clipboard',
			};
		case 'media_alt':
			return {
				label: __(
					'Image text',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				icon: 'format-image',
			};
	}
	return { label: String( type || '' ), icon: 'marker' };
}

/**
 * Discard reason label (09b r.discard.reason.* where one exists).
 *
 * @param {string} code Reason code.
 * @return {string} Label.
 */
export function reasonLabel( code ) {
	const map = {
		not_relevant: __(
			'Not relevant to my site',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		off_brand: __(
			'Does not fit my brand',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		already_covered: __(
			'Already covered',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		wrong_audience: __(
			'Wrong audience',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		low_quality: __(
			'Low quality',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		wrong_angle: __(
			'Wrong angle',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		too_generic: __(
			'Too generic',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		wrong_tone: __(
			'Wrong tone',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		factual_doubt: __(
			'Facts are wrong',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		too_long: __(
			'Too long',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		too_short: __(
			'Too short',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		other: __( 'Other', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	};
	return map[ code ] || String( code );
}

/**
 * Text for a bulk-discard failure code.
 *
 * @param {string} code Code from failed[].
 * @return {string} Text.
 */
export function failText( code ) {
	switch ( code ) {
		case 'bbai_not_found':
			return __(
				'This suggestion no longer exists.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'bbai_forbidden_post':
			return __(
				'You cannot edit the post this suggestion is for.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'bbai_invalid_transition':
			return __(
				'This suggestion can no longer be discarded.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
	return __(
		'This suggestion could not be discarded.',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
}

/**
 * Query args for a sort key.
 *
 * @param {string} sort impact|new.
 * @return {{orderby:string,order:string}} Args.
 */
export function sortArgs( sort ) {
	return sort === 'new'
		? { orderby: 'created_gmt', order: 'desc' }
		: { orderby: 'priority', order: 'desc' };
}

/**
 * Reads the review URL args; unknown values fall back.
 *
 * @param {string} search location.search.
 * @return {{suggestion:number,status:string,type:string,s:string,sort:string}} Args.
 */
export function readArgs( search ) {
	const p = new URLSearchParams( search );
	const id = p.get( 'suggestion' ) || '';
	const status = p.get( 'status' ) || '';
	const type = p.get( 'type' ) || '';
	const sort = p.get( 'sort' ) || '';
	return {
		suggestion: /^\d{1,10}$/.test( id ) ? Number( id ) : 0,
		status: LIST_STATUSES.includes( status ) ? status : '',
		type: TYPES.includes( type ) ? type : '',
		s: ( p.get( 's' ) || '' ).slice( 0, 100 ),
		sort: SORTS.includes( sort ) ? sort : '',
	};
}

/**
 * Writes URL args with history.replaceState; empty values are removed.
 *
 * @param {Object} patch Map arg => value.
 */
export function setArgs( patch ) {
	const url = new URL( window.location.href );
	Object.entries( patch ).forEach( ( [ k, v ] ) => {
		if ( v === '' || v === 0 || v === null || v === undefined ) {
			url.searchParams.delete( k );
		} else {
			url.searchParams.set( k, String( v ) );
		}
	} );
	window.history.replaceState( null, '', url.toString() );
}

/**
 * GET /suggestions query for the queue.
 *
 * @param {string} sort Sort key.
 * @return {Object} Query.
 */
export function queueQuery( sort ) {
	return {
		status: QUEUE_STATUSES,
		...sortArgs( sort ),
		page: 1,
		per_page: PER_PAGE,
	};
}

/**
 * GET /suggestions query for the list view.
 *
 * @param {Object} f Filters { status, type, s, sort, page }.
 * @return {Object} Query.
 */
export function listQuery( f ) {
	const q = {
		status: f.status ? [ f.status ] : LIST_STATUSES,
		...sortArgs( f.sort ),
		page: f.page || 1,
		per_page: PER_PAGE,
	};
	if ( f.type ) {
		q.type = [ f.type ];
	}
	if ( f.s ) {
		q.search = f.s;
	}
	return q;
}

/**
 * Muted queue-row line: primary query and impressions, only when both exist (DQ-32).
 *
 * @param {Object} row Suggestion list row.
 * @return {string} Text, or '' (nothing is shown, no placeholder).
 */
export function queryLine( row ) {
	const query =
		row && 'string' === typeof row.primary_query
			? row.primary_query.trim()
			: '';
	const impressions =
		row && null !== row.impressions && undefined !== row.impressions
			? Number( row.impressions )
			: NaN;
	if ( ! query || ! Number.isFinite( impressions ) ) {
		return '';
	}
	return sprintf(
		/* translators: 1: search query, 2: number of impressions. */
		_n(
			'%1$s \u00b7 %2$s impression',
			'%1$s \u00b7 %2$s impressions',
			impressions,
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		`\u201c${ query }\u201d`,
		impressions.toLocaleString()
	);
}
