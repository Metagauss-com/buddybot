/**
 * Post reference from REST rows (H-21, WP-19d): `post_title` (empty when the user cannot read
 * the post) linked to `edit_link` (null when the user cannot edit it). Text is escaped by React.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Text for a post reference.
 *
 * @param {string}      title Post title ('' when unreadable).
 * @param {string|null} link  Edit link (null when not editable).
 * @param {number}      id    Post id.
 * @return {string} Text.
 */
export function postText( title, link, id ) {
	const t = String( title || '' ).trim();
	if ( t ) {
		return t;
	}
	if ( link && Number( id ) > 0 ) {
		// Readable and editable but untitled.
		return sprintf(
			/* translators: %d: post ID. */
			__( 'Post #%d', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			Number( id )
		);
	}
	if ( ! ( Number( id ) > 0 ) ) {
		return '-';
	}
	return __(
		'A post you cannot view',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
}

export default function PostLink( { title, link, id } ) {
	const text = postText( title, link, id );
	if ( link && typeof link === 'string' ) {
		return <a href={ link }>{ text }</a>;
	}
	return <span>{ text }</span>;
}
