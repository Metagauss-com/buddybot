/**
 * Notice helpers (WP-18c): type group labels (09b o.n.type.*), safe links, relative times.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

const TYPE_GROUP = {
	review_ready: 'review',
	review_pending: 'review',
	stale_suggestions: 'review',
	outcomes_ready: 'review',
	manual_task: 'manual',
	budget_warning: 'budget',
	budget_paused: 'budget',
	connection_problem: 'connection',
	ai_key_invalid: 'connection',
};

/**
 * Group label for a notice type (17 types -> 5 labels).
 *
 * @param {string} type Notice type.
 * @return {string} Label.
 */
export function typeLabel( type ) {
	switch ( TYPE_GROUP[ type ] || 'system' ) {
		case 'review':
			return __(
				'Suggestions ready',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'manual':
			return __(
				'Needs you',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'budget':
			return __(
				'Budget',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'connection':
			return __(
				'Connection',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
	return __( 'System', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
}

/**
 * Icon (dashicon) and word for a notice `category` (error, warning, info, success); anything
 * else is treated as info. The word is screen-reader text, so the icon is never alone (DQ-22).
 *
 * @param {string} category REST `category`.
 * @return {{key:string,icon:string,label:string}} Category.
 */
export function categoryInfo( category ) {
	switch ( category ) {
		case 'error':
			return {
				key: 'error',
				icon: 'dismiss',
				label: __(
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
		case 'success':
			return {
				key: 'success',
				icon: 'yes-alt',
				label: __(
					'Success',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			};
		default:
			return {
				key: 'info',
				icon: 'info-outline',
				label: __(
					'Information',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			};
	}
}

/**
 * Returns the link only when it is an http(s) URL inside this site's wp-admin; else ''.
 * The server already checks `wp_validate_redirect`; this is the client half (UIX-041).
 *
 * @param {string} link     Link from notice data.
 * @param {string} adminUrl Boot adminUrl (…/wp-admin/).
 * @return {string} Safe URL or ''.
 */
export function safeAdminLink( link, adminUrl ) {
	if ( typeof link !== 'string' || link === '' || ! adminUrl ) {
		return '';
	}
	try {
		const base = new URL( adminUrl );
		const url = new URL( link, base );
		if (
			( url.protocol === 'http:' || url.protocol === 'https:' ) &&
			url.origin === base.origin &&
			url.pathname.startsWith( base.pathname )
		) {
			return url.toString();
		}
	} catch {
		return '';
	}
	return '';
}

/**
 * "2 hours ago" style text from a GMT datetime ('Y-m-d H:i:s').
 *
 * @param {string} gmt GMT datetime.
 * @param {number} now Now in ms.
 * @return {string} Text.
 */
export function timeAgo( gmt, now = Date.now() ) {
	if ( ! gmt ) {
		return '';
	}
	const then = Date.parse( String( gmt ).replace( ' ', 'T' ) + 'Z' );
	if ( Number.isNaN( then ) ) {
		return '';
	}
	const mins = Math.max( 0, Math.floor( ( now - then ) / 60000 ) );
	if ( mins < 1 ) {
		return __(
			'Just now',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	if ( mins < 60 ) {
		return sprintf(
			/* translators: %d: minutes. */
			_n(
				'%d minute ago',
				'%d minutes ago',
				mins,
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			mins
		);
	}
	const hours = Math.floor( mins / 60 );
	if ( hours < 24 ) {
		return sprintf(
			/* translators: %d: hours. */
			_n(
				'%d hour ago',
				'%d hours ago',
				hours,
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			hours
		);
	}
	const days = Math.floor( hours / 24 );
	return sprintf(
		/* translators: %d: days. */
		_n(
			'%d day ago',
			'%d days ago',
			days,
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		days
	);
}

/**
 * Bell / admin bar label text.
 *
 * @param {number} count Unread.
 * @return {string} Label.
 */
export function bellLabel( count ) {
	return sprintf(
		/* translators: %1$d: unread notifications. */
		__(
			'Notifications, %1$d unread',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		count
	);
}

/**
 * Admin bar node text (09b g.adminbar.title with the product name).
 *
 * @param {number} count Unread.
 * @return {string} Text.
 */
export function adminBarText( count ) {
	return count > 0
		? sprintf(
				/* translators: %1$d: number of unread BuddyBot notifications. */
				__(
					'BuddyBot: %1$d new',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				count
			)
		: __( 'BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
}
