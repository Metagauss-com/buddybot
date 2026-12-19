/**
 * Current / Proposed columns for one change (WP-19b). Text changes are a word diff: removed
 * words are struck through and inserted words underlined, each with a visually hidden
 * "removed"/"added" word, so meaning never depends on colour. Inserted or removed blocks are
 * rendered through the safe renderer.
 */
import { VisuallyHidden } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { markupText, renderSafe } from './safeMarkup';
import { diffWords } from './wordDiff';

const added = () =>
	__( 'added', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
const removed = () =>
	__( 'removed', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );

/**
 * Diff parts for one side.
 *
 * @param {Array}  parts Diff parts.
 * @param {string} side  'before' | 'after'.
 * @return {Array} Elements.
 */
function sideParts( parts, side ) {
	return parts
		.filter(
			( p ) =>
				p.kind === 'same' ||
				( side === 'before'
					? p.kind === 'removed'
					: p.kind === 'added' )
		)
		.map( ( p, i ) => {
			if ( p.kind === 'same' ) {
				return <span key={ i }>{ p.value }</span>;
			}
			if ( p.kind === 'removed' ) {
				return (
					<del key={ i } className="bbai-diff__del">
						<VisuallyHidden as="span">{ `[${ removed() }] ` }</VisuallyHidden>
						{ p.value }
					</del>
				);
			}
			return (
				<ins key={ i } className="bbai-diff__ins">
					<VisuallyHidden as="span">{ `[${ added() }] ` }</VisuallyHidden>
					{ p.value }
				</ins>
			);
		} );
}

export default function BlockDiff( {
	before = '',
	after = '',
	mode = 'side',
	adminUrl = '',
	showBefore = true,
} ) {
	const a = markupText( before );
	const b = markupText( after );
	let left;
	let right;
	if ( a && b ) {
		const parts = diffWords( a, b );
		left = <p>{ sideParts( parts, 'before' ) }</p>;
		right = <p>{ sideParts( parts, 'after' ) }</p>;
	} else {
		left = a ? (
			<div className="bbai-diff__whole is-removed">
				<VisuallyHidden as="span">{ `[${ removed() }] ` }</VisuallyHidden>
				{ renderSafe( before, { adminUrl, noLinks: true } ) }
			</div>
		) : (
			<p className="bbai-diff__empty">
				{ __(
					'Nothing here now.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
		right = b ? (
			<div className="bbai-diff__whole is-added">
				<VisuallyHidden as="span">{ `[${ added() }] ` }</VisuallyHidden>
				{ renderSafe( after, { adminUrl } ) }
			</div>
		) : (
			<p className="bbai-diff__empty">
				{ __(
					'This block will be removed.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	}
	return (
		<div className={ `bbai-diff is-${ mode }` }>
			{ showBefore && (
				<div className="bbai-diff__col">
					<h4 className="bbai-diff__head">
						{ __(
							'Current',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</h4>
					{ left }
				</div>
			) }
			<div className="bbai-diff__col">
				<h4 className="bbai-diff__head">
					{ __(
						'Proposed',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</h4>
				{ right }
			</div>
		</div>
	);
}
