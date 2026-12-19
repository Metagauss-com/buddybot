/**
 * Logs screen helpers (WP-18e): levels, stage groups, countdown, health fix links.
 */
import { __, sprintf } from '@wordpress/i18n';

export const TABS = [ 'logs', 'runs', 'ledger', 'health' ];

export const PER_PAGE = 50;

// Level chip order (WP-QA-d9 DQ-25); critical counts as error.
export const LEVEL_KEYS = [ 'error', 'warning', 'info', 'debug' ];

/**
 * Entries per level key on the loaded page (DQ-25).
 *
 * @param {Array} rows Log rows.
 * @return {Object} key -> count.
 */
export function levelCounts( rows ) {
	const out = {};
	( rows || [] ).forEach( ( r ) => {
		const k = levelInfo( r.level ).key;
		out[ k ] = ( out[ k ] || 0 ) + 1;
	} );
	return out;
}

/**
 * Folds runs of consecutive identical rows (level, stage, run, message) into one
 * group (DQ-27; display only, export and REST unchanged).
 *
 * @param {Array} rows Log rows, newest first.
 * @return {Array<{row:Object,n:number}>} Groups; row is the newest of the run.
 */
export function groupRepeats( rows ) {
	const out = [];
	( rows || [] ).forEach( ( r ) => {
		const last = out[ out.length - 1 ];
		if (
			last &&
			last.row.level === r.level &&
			last.row.channel === r.channel &&
			( last.row.run_id || 0 ) === ( r.run_id || 0 ) &&
			last.row.message === r.message
		) {
			last.n += 1;
		} else {
			out.push( { row: r, n: 1 } );
		}
	} );
	return out;
}

/**
 * Level word + dashicon (UIX-072: never colour alone).
 *
 * @param {string} level Level name.
 * @return {{label:string,icon:string,key:string}} Level.
 */
export function levelInfo( level ) {
	switch ( level ) {
		case 'critical':
		case 'error':
			return {
				key: 'error',
				icon: 'dismiss',
				label:
					level === 'critical'
						? __(
								'Critical',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							)
						: __(
								'Error',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
			};
		case 'warning':
			return {
				key: 'warning',
				icon: 'warning',
				label: __(
					'Warning',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			};
		case 'debug':
			return {
				key: 'debug',
				icon: 'admin-tools',
				label: __(
					'Debug',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			};
		default:
			return {
				key: 'info',
				icon: 'info-outline',
				label: __(
					'Info',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			};
	}
}

/**
 * Five-segment strip (SRS 09 4.5): JobRepository::STAGES grouped.
 *
 * @return {Array<{id:string,label:string,stages:string[]}>} Segments.
 */
export function stageSegments() {
	return [
		{
			id: 'collect',
			label: __(
				'Collect',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			stages: [ 'collect' ],
		},
		{
			id: 'digest',
			label: __(
				'Summarise',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			stages: [ 'digest', 'profile' ],
		},
		{
			id: 'plan',
			label: __(
				'Plan',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			stages: [ 'candidates', 'plan' ],
		},
		{
			id: 'generate',
			label: __(
				'Write',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			stages: [ 'execute' ],
		},
		{
			id: 'verify',
			label: __(
				'Check',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			stages: [ 'verify', 'finalize' ],
		},
	];
}

/**
 * State per segment for a run: done | current | failed | todo.
 *
 * @param {Object} run Run.
 * @return {string[]} States, one per segment.
 */
export function segmentStates( run ) {
	const segs = stageSegments();
	const status = String( ( run && run.status ) || '' );
	const stage = String( ( run && run.stage ) || '' );
	const finished = [ 'completed', 'completed_with_errors' ].includes(
		status
	);
	const at = segs.findIndex( ( s ) => s.stages.includes( stage ) );
	return segs.map( ( s, i ) => {
		if ( finished ) {
			return 'done';
		}
		if ( at < 0 ) {
			return 'todo';
		}
		if ( i < at ) {
			return 'done';
		}
		if ( i === at ) {
			return status === 'failed' ? 'failed' : 'current';
		}
		return 'todo';
	} );
}

export function segmentStateLabel( state ) {
	switch ( state ) {
		case 'done':
			return __(
				'done',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'current':
			return __(
				'in progress',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'failed':
			return __(
				'stopped here',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'not reached',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

/**
 * Run status word + badge status.
 *
 * @param {string} status Run status.
 * @return {{label:string,badge:string}} Status.
 */
export function runStatus( status ) {
	switch ( status ) {
		case 'completed':
			return {
				label: __(
					'Completed',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				badge: 'pass',
			};
		case 'completed_with_errors':
			return {
				label: __(
					'Some errors',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				badge: 'warn',
			};
		case 'failed':
			return {
				label: __(
					'Failed',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				badge: 'fail',
			};
		case 'cancelled':
			return {
				label: __(
					'Cancelled',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				badge: 'off',
			};
		case 'paused':
			return {
				label: __(
					'Paused',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				badge: 'warn',
			};
		default:
			return {
				label: __(
					'Running',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				badge: 'off',
			};
	}
}

/**
 * Seconds left until a GMT "Y-m-d H:i:s" moment (recomputed from the server value).
 *
 * @param {string} untilGmt Server until_gmt.
 * @param {number} now      Now in ms.
 * @return {number} Seconds (0 when past or invalid).
 */
export function secondsLeft( untilGmt, now = Date.now() ) {
	if ( ! untilGmt ) {
		return 0;
	}
	const t = Date.parse( String( untilGmt ).replace( ' ', 'T' ) + 'Z' );
	if ( ! Number.isFinite( t ) ) {
		return 0;
	}
	return Math.max( 0, Math.ceil( ( t - now ) / 1000 ) );
}

/**
 * "1 h 05 min" / "14 min" / "45 s".
 *
 * @param {number} s Seconds.
 * @return {string} Text.
 */
export function durationText( s ) {
	const h = Math.floor( s / 3600 );
	const m = Math.floor( ( s % 3600 ) / 60 );
	if ( h > 0 ) {
		return sprintf(
			/* translators: 1: hours, 2: minutes. */
			__(
				'%1$d h %2$d min',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			h,
			m
		);
	}
	if ( m > 0 ) {
		return sprintf(
			/* translators: %d: minutes. */
			__( '%d min', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			m + ( s % 60 ? 1 : 0 )
		);
	}
	return sprintf(
		/* translators: %d: seconds. */
		__( '%d s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		s
	);
}

/**
 * Short one-line time for the log table (WP-QA-d9 DQ-23): "Today 09:14:20",
 * "Yesterday 18:22:40", otherwise "Dec 10 09:14:20" (year added when not this year).
 *
 * @param {string} gmt GMT "Y-m-d H:i:s".
 * @param {number} now Now in ms.
 * @return {string} Text.
 */
export function shortTime( gmt, now = Date.now() ) {
	const t = Date.parse( String( gmt || '' ).replace( ' ', 'T' ) + 'Z' );
	if ( ! Number.isFinite( t ) ) {
		return String( gmt || '' );
	}
	const d = new Date( t );
	const clock = new Intl.DateTimeFormat( undefined, {
		hour: '2-digit',
		minute: '2-digit',
		second: '2-digit',
		hour12: false,
	} ).format( d );
	const day = ( x ) =>
		new Date( x.getFullYear(), x.getMonth(), x.getDate() ).getTime();
	const n = new Date( now );
	const diff = Math.round( ( day( n ) - day( d ) ) / 86400000 );
	if ( diff === 0 ) {
		return sprintf(
			/* translators: %s: time of day. */
			__( 'Today %s', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			clock
		);
	}
	if ( diff === 1 ) {
		return sprintf(
			/* translators: %s: time of day. */
			__(
				'Yesterday %s',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			clock
		);
	}
	const date = new Intl.DateTimeFormat( undefined, {
		month: 'short',
		day: 'numeric',
		year: d.getFullYear() === n.getFullYear() ? undefined : 'numeric',
	} ).format( d );
	return `${ date } ${ clock }`;
}

/**
 * Site-local display of a GMT time.
 *
 * @param {string} gmt GMT "Y-m-d H:i:s".
 * @return {string} Text.
 */
export function timeText( gmt ) {
	const t = Date.parse( String( gmt || '' ).replace( ' ', 'T' ) + 'Z' );
	if ( ! Number.isFinite( t ) ) {
		return String( gmt || '' );
	}
	try {
		return new Intl.DateTimeFormat( undefined, {
			dateStyle: 'medium',
			timeStyle: 'short',
		} ).format( new Date( t ) );
	} catch {
		return String( gmt );
	}
}

// Health check id -> Settings section id (sections/index.js) for "Fix this".
export const FIX_SECTIONS = {
	google: 'conn',
	site_kit: 'conn',
	cron: 'trig',
	email: 'notifications',
	revisions: 'rules',
};

// Health check id -> repair actions (POST /diagnostics/repair).
export const REPAIRS = {
	tables: [ 'recreate_tables' ],
	cron: [ 'reschedule_cron', 'reset_locks' ],
	google: [ 'reset_circuit' ],
	site_kit: [ 'reset_circuit' ],
};

export function repairText( action ) {
	switch ( action ) {
		case 'recreate_tables':
			return {
				button: __(
					'Rebuild tables',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				title: __(
					'Rebuild missing tables?',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				body: __(
					'BuddyBot creates any missing table. Existing data is kept.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			};
		case 'reschedule_cron':
			return {
				button: __(
					'Reschedule runs',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				title: __(
					'Reschedule scheduled runs?',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				body: __(
					'BuddyBot schedules its daily run again. Nothing else changes.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			};
		case 'reset_locks':
			return {
				button: __(
					'Clear stuck locks',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				title: __(
					'Clear stuck locks?',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				body: __(
					'Only locks that have already expired are removed. A run in progress is not stopped.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			};
		default:
			return {
				button: __(
					'Try the connection again',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				title: __(
					'Try the connection again?',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				body: __(
					'BuddyBot stops waiting after earlier failures and tries the next request normally.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			};
	}
}

export function checkName( id ) {
	const names = {
		google: __(
			'Google connection',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		site_kit: __(
			'Site Kit',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		cron: __(
			'Scheduled runs',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		tables: __(
			'Database tables',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		storage_log: __(
			'Storage',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		log_failures: __(
			'Recent errors',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		revisions: __(
			'Post revisions',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		email: __( 'Email', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	};
	return names[ id ] || id;
}

/**
 * Health row status -> badge status + word.
 *
 * @param {Object} row Health row.
 * @return {{badge:string,label:string,unknown:boolean}} Display.
 */
export function healthStatus( row ) {
	if ( row.message_key === 'AI-SYS-099' ) {
		return {
			badge: 'warn',
			label: __(
				"Couldn't check",
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			unknown: true,
		};
	}
	switch ( row.status ) {
		case 'ok':
			return {
				badge: 'pass',
				label: __(
					'Passed',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				unknown: false,
			};
		case 'warn':
			return {
				badge: 'warn',
				label: __(
					'Warning',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				unknown: false,
			};
		case 'fail':
			return {
				badge: 'fail',
				label: __(
					'Failed',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				unknown: false,
			};
		default:
			return {
				badge: 'off',
				label: __(
					'Not checked',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				unknown: false,
			};
	}
}

/**
 * Admin URL for admin.php with args.
 *
 * @param {string} adminUrl Boot adminUrl.
 * @param {Object} args     Args.
 * @return {string} URL.
 */
export function adminPage( adminUrl, args ) {
	return `${ adminUrl || '' }admin.php?${ new URLSearchParams(
		args
	).toString() }`;
}
