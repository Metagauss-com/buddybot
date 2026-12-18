/**
 * Safe rendering of model-generated markup (WP-19b). The markup is parsed by DOMParser into an
 * inert document (no script runs, nothing loads) and copied into React elements through an
 * allow-list of tags. Attributes are dropped except a same-site http(s) `a[href]`; images are
 * shown as their alt text and never loaded. Placeholders `[[NEEDS:key]]` become chips through
 * `options.placeholder( key, index )`.
 */
import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

export const ALLOWED = [
	'p',
	'h2',
	'h3',
	'h4',
	'h5',
	'h6',
	'ul',
	'ol',
	'li',
	'strong',
	'em',
	'b',
	'i',
	'a',
	'blockquote',
	'code',
	'pre',
	'br',
	'figure',
	'figcaption',
	'img',
	'table',
	'thead',
	'tbody',
	'tr',
	'th',
	'td',
];

// Dropped with everything inside them.
const DROP = [
	'script',
	'style',
	'template',
	'iframe',
	'object',
	'embed',
	'noscript',
	'svg',
	'math',
	'form',
	'textarea',
	'select',
	'button',
	'input',
	'head',
	'title',
	'link',
	'meta',
];

const PLACEHOLDER = /\[\[NEEDS:([a-z0-9_-]+)\]\]/gi;

/**
 * Parses markup into an inert body element (null without DOMParser).
 *
 * @param {string} markup Markup.
 * @return {Element|null} Body.
 */
export function parse( markup ) {
	if ( typeof window === 'undefined' || ! window.DOMParser ) {
		return null;
	}
	const doc = new window.DOMParser().parseFromString(
		String( markup || '' ),
		'text/html'
	);
	return doc.body;
}

/**
 * Host the site runs on, from the admin URL (relative URLs resolve against the page).
 *
 * @param {string} adminUrl Boot admin URL.
 * @return {string} Host.
 */
export function siteHost( adminUrl ) {
	try {
		return new URL( adminUrl || '/', window.location.href ).host;
	} catch {
		return window.location.host;
	}
}

/**
 * A same-site http(s) URL, else ''.
 *
 * @param {string} href     Raw href.
 * @param {string} adminUrl Boot admin URL.
 * @return {string} Safe absolute URL or ''.
 */
export function safeHref( href, adminUrl ) {
	const raw = String( href || '' ).trim();
	if ( ! raw ) {
		return '';
	}
	let url;
	try {
		url = new URL( raw, window.location.href );
	} catch {
		return '';
	}
	if ( url.protocol !== 'http:' && url.protocol !== 'https:' ) {
		return '';
	}
	return url.host === siteHost( adminUrl ) ? url.href : '';
}

/**
 * Image alt text as shown in place of the image.
 *
 * @param {string} alt Alt.
 * @return {string} Text.
 */
export function imageText( alt ) {
	const a = String( alt || '' ).trim();
	return a
		? sprintf(
				/* translators: %s: image description. */
				__(
					'Image: %s',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				a
			)
		: __( 'Image', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
}

/**
 * Text with placeholders turned into chips.
 *
 * @param {string}   text   Text.
 * @param {Object}   ctx    Context { placeholder, n }.
 * @param {string[]} keyFor Key prefix.
 * @return {Array} Children.
 */
function textParts( text, ctx, keyFor ) {
	if ( ! ctx.placeholder || text.indexOf( '[[NEEDS:' ) === -1 ) {
		return [ text ];
	}
	const out = [];
	let last = 0;
	text.replace( PLACEHOLDER, ( m, key, at ) => {
		if ( at > last ) {
			out.push( text.slice( last, at ) );
		}
		out.push(
			ctx.placeholder( key.toLowerCase(), `${ keyFor }-${ ctx.n++ }` )
		);
		last = at + m.length;
		return m;
	} );
	if ( last < text.length ) {
		out.push( text.slice( last ) );
	}
	return out;
}

/**
 * Copies one node into React children.
 *
 * @param {Node}   node Node.
 * @param {Object} ctx  Context.
 * @param {string} key  Key.
 * @return {Array} Children.
 */
function convert( node, ctx, key ) {
	if ( node.nodeType === 3 ) {
		return textParts( node.nodeValue, ctx, key );
	}
	if ( node.nodeType !== 1 ) {
		return [];
	}
	const tag = node.nodeName.toLowerCase();
	if ( DROP.includes( tag ) ) {
		return [];
	}
	const kids = [];
	Array.from( node.childNodes ).forEach( ( c, i ) =>
		kids.push( ...convert( c, ctx, `${ key }.${ i }` ) )
	);
	if ( ! ALLOWED.includes( tag ) ) {
		return kids;
	}
	if ( tag === 'img' ) {
		return [
			createElement(
				'span',
				{ key, className: 'bbai-safe__img' },
				imageText( node.getAttribute( 'alt' ) )
			),
		];
	}
	if ( tag === 'br' ) {
		return [ createElement( 'br', { key } ) ];
	}
	if ( tag === 'a' ) {
		const href = safeHref( node.getAttribute( 'href' ), ctx.adminUrl );
		if ( ! href || ctx.noLinks ) {
			return kids;
		}
		return [ createElement( 'a', { key, href }, ...kids ) ];
	}
	return [ createElement( tag, { key }, ...kids ) ];
}

/**
 * Markup to React elements.
 *
 * @param {string}   markup              Markup.
 * @param {Object}   options             Options.
 * @param {string}   options.adminUrl    Boot admin URL (site host for links).
 * @param {Function} options.placeholder ( key, reactKey ) => element.
 * @param {boolean}  options.noLinks     Render links as text.
 * @return {Array} React children.
 */
export function renderSafe( markup, options = {} ) {
	const body = parse( markup );
	if ( ! body ) {
		return [];
	}
	const ctx = { ...options, n: 0 };
	const out = [];
	Array.from( body.childNodes ).forEach( ( c, i ) =>
		out.push( ...convert( c, ctx, `s${ i }` ) )
	);
	return out;
}

/**
 * Plain text of markup (block separators become spaces; images become their alt line).
 *
 * @param {string} markup Markup.
 * @return {string} Text.
 */
export function markupText( markup ) {
	const body = parse( markup );
	if ( ! body ) {
		return '';
	}
	const parts = [];
	const walk = ( node ) => {
		if ( node.nodeType === 3 ) {
			parts.push( node.nodeValue );
			return;
		}
		if ( node.nodeType !== 1 ) {
			return;
		}
		const tag = node.nodeName.toLowerCase();
		if ( DROP.includes( tag ) ) {
			return;
		}
		if ( tag === 'img' ) {
			parts.push( ' ' + imageText( node.getAttribute( 'alt' ) ) + ' ' );
			return;
		}
		Array.from( node.childNodes ).forEach( walk );
		if (
			/^(p|h[1-6]|li|blockquote|pre|figure|figcaption|tr|br)$/.test( tag )
		) {
			parts.push( ' ' );
		}
	};
	Array.from( body.childNodes ).forEach( walk );
	return parts.join( '' ).replace( /\s+/g, ' ' ).trim();
}

/**
 * Same-site links in markup: [{ href, text }].
 *
 * @param {string} markup   Markup.
 * @param {string} adminUrl Boot admin URL.
 * @return {Array<{href:string,text:string}>} Links.
 */
export function safeLinks( markup, adminUrl ) {
	const body = parse( markup );
	if ( ! body ) {
		return [];
	}
	const out = [];
	body.querySelectorAll( 'a' ).forEach( ( a ) => {
		const href = safeHref( a.getAttribute( 'href' ), adminUrl );
		if ( href ) {
			out.push( {
				href,
				text: ( a.textContent || '' ).trim() || href,
			} );
		}
	} );
	return out;
}

/**
 * Number of top-level blocks in markup (for the unchanged-blocks gap row).
 *
 * @param {string} markup Markup.
 * @return {number} Count.
 */
export function blockCount( markup ) {
	const body = parse( markup );
	return body ? body.children.length : 0;
}
