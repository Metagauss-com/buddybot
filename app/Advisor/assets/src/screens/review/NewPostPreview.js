/**
 * New-post preview (WP-19b): banner, title and the draft or outline through the safe renderer.
 * `[[NEEDS:key]]` placeholders become chips linking to the matching input field.
 */
import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { renderSafe } from './safeMarkup';

export const inputId = ( key ) => `bbai-input-${ key }`;

/**
 * Placeholder chip.
 *
 * @param {string} key      Input key.
 * @param {string} reactKey React key.
 * @return {Element} Chip.
 */
export function placeholderChip( key, reactKey ) {
	return (
		<a
			key={ reactKey }
			href={ `#${ inputId( key ) }` }
			className="bbai-chip bbai-chip--placeholder"
			onClick={ ( e ) => {
				const el = document.getElementById( inputId( key ) );
				if ( el ) {
					e.preventDefault();
					el.focus();
				}
			} }
		>
			{ __(
				'Your input needed here.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		</a>
	);
}

/**
 * Outline sections as markup-free elements.
 *
 * @param {Object} props         Props.
 * @param {Array}  props.outline Sections (strings or { heading, points|notes }).
 * @param {Object} props.opts    Render options.
 * @return {Element|null} List.
 */
function Outline( { outline, opts } ) {
	if ( ! Array.isArray( outline ) || ! outline.length ) {
		return null;
	}
	return (
		<ol className="bbai-newpost__outline">
			{ outline.map( ( s, i ) => {
				const head =
					typeof s === 'string'
						? s
						: String( ( s && ( s.heading || s.title ) ) || '' );
				const points =
					s && Array.isArray( s.points || s.notes )
						? s.points || s.notes
						: [];
				return (
					<li key={ i }>
						{ renderSafe( head, opts ) }
						{ points.length > 0 && (
							<ul>
								{ points.map( ( p, j ) => (
									<li key={ j }>
										{ renderSafe( String( p ), opts ) }
									</li>
								) ) }
							</ul>
						) }
					</li>
				);
			} ) }
		</ol>
	);
}

export default function NewPostPreview( { item, adminUrl } ) {
	const payload = item.payload || {};
	const post = payload.post || {};
	const title = String(
		post.working_title || post.title || item.title || ''
	);
	const body = String( post.content_markup || post.blocks_html || '' );
	const opts = { adminUrl, placeholder: placeholderChip };
	return (
		<div className="bbai-newpost">
			<Notice status="info" isDismissible={ false }>
				{ __(
					'New draft. This is how it would look in the editor.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Notice>
			<h3 className="bbai-newpost__title">
				{ renderSafe( title, { ...opts, noLinks: true } ) }
			</h3>
			{ body ? (
				<div className="bbai-newpost__body">
					{ renderSafe( body, opts ) }
				</div>
			) : (
				<Outline
					outline={
						post.outline || payload.outline || payload.sections
					}
					opts={ opts }
				/>
			) }
		</div>
	);
}
