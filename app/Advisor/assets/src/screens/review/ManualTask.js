/**
 * Manual task canvas (WP-19c, 07 SUG-040/173, 09 UIX-123): numbered steps as text, "Why this is
 * manual", the builder note with copy-ready text per section, and 'Go to the post' only for
 * same-site admin links. Marking it done is the primary button (DecisionBar), with no undo.
 */
import { speak } from '@wordpress/a11y';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { safeAdminLink } from '../notices/util';

const BUILDERS = {
	elementor: 'Elementor',
	divi: 'Divi',
	wpbakery: 'WPBakery',
	beaver: 'Beaver Builder',
	bricks: 'Bricks',
	oxygen: 'Oxygen',
};

/**
 * Copies text: navigator.clipboard, else select the text block and leave copying to the user.
 *
 * @param {string}  text Text.
 * @param {Element} node Block holding the text (fallback selection).
 */
export async function copyText( text, node ) {
	try {
		if ( ! window.navigator.clipboard ) {
			throw new Error( 'no clipboard' );
		}
		await window.navigator.clipboard.writeText( text );
		speak(
			__( 'Copied', 'buddybot-ai-custom-ai-assistant-and-chat-agent' )
		);
	} catch {
		const view = node && node.ownerDocument.defaultView;
		if ( view && view.getSelection ) {
			const range = node.ownerDocument.createRange();
			range.selectNodeContents( node );
			const sel = view.getSelection();
			sel.removeAllRanges();
			sel.addRange( range );
		}
		speak(
			__(
				'Text selected. Press Ctrl+C or Command+C to copy it.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			)
		);
	}
}

const str = ( v ) => ( typeof v === 'string' ? v : '' );

export default function ManualTask( { item, adminUrl } ) {
	const payload = item.payload || {};
	const steps = Array.isArray( item.steps ) ? item.steps : [];
	const builder = str( payload.builder );
	const builderName = BUILDERS[ builder ] || builder;
	const why = str( payload.why_not_automated );
	return (
		<div className="bbai-task">
			{ builderName && (
				<p className="bbai-task__builder">
					{ sprintf(
						/* translators: %1$s: page builder name. */
						__(
							"This page is built with %1$s. BuddyBot doesn't change builder layouts, so copy the text below into the builder.",
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						builderName
					) }
				</p>
			) }
			<ol className="bbai-review__steps">
				{ steps.map( ( raw, i ) => {
					const s =
						typeof raw === 'string'
							? { text: raw }
							: ( raw && typeof raw === 'object' && raw ) || {};
					const text = str( s.text ) || str( s.title );
					const heading = str( s.heading );
					const copy = str( s.copy_text );
					const link = safeAdminLink( str( s.link ), adminUrl );
					const empty = ! text && ! heading && ! copy;
					const copyId = `bbai-task-copy-${ i }`;
					return (
						<li key={ i } className="bbai-task__step">
							{ text && <p>{ text }</p> }
							{ heading && (
								<p className="bbai-task__where">
									{ sprintf(
										/* translators: %1$s: heading text in the post. */
										__(
											'Put this under the heading: %1$s',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										),
										heading
									) }
								</p>
							) }
							{ copy && (
								<>
									<pre
										id={ copyId }
										className="bbai-task__copy"
									>
										{ copy }
									</pre>
									<Button
										variant="secondary"
										aria-describedby={ copyId }
										onClick={ () =>
											copyText(
												copy,
												document.getElementById(
													copyId
												)
											)
										}
									>
										{ __(
											'Copy text',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
									</Button>
								</>
							) }
							{ empty && (
								<p>
									{ __(
										'Ask an editor of this post to do this step.',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</p>
							) }
							{ link && (
								<a href={ link }>
									{ __(
										'Go to the post',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</a>
							) }
						</li>
					);
				} ) }
			</ol>
			{ why && (
				<>
					<h3 className="bbai-task__why-title">
						{ __(
							'Why this is manual',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</h3>
					<p>{ why }</p>
				</>
			) }
		</div>
	);
}
