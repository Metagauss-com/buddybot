/**
 * One change card (WP-19b, UIX-051; header controls WP-QA-d11, DQ-33): a group labelled
 * "Change n: <operation>" whose header holds an Accept / Reject toggle pair (`aria-pressed`)
 * and a state chip, then the diff and a "Why this change" line. A grey rail turns green or red
 * with the decision.
 */
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import BlockDiff from './BlockDiff';

/**
 * Operation label (record: op label map, WP-19b decisions). Unknown ops read "Other change".
 *
 * @param {string} op     Op name.
 * @param {string} before Current markup (headings are told apart by their tag).
 * @return {string} Label.
 */
export function opLabel( op, before = '' ) {
	switch ( op ) {
		case 'replace_block':
			return /^\s*<h[1-6][\s>]/i.test( before )
				? __(
						'Change heading',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				: __(
						'Rewrite paragraph',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					);
		case 'insert_after':
			return __(
				'Add new block',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'delete_block':
			return __(
				'Remove block',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'update_meta':
			return __(
				'Update post summary',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'update_meta_description':
			return __(
				'Update search description',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'update_seo_title':
			return __(
				'Update page title',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'update_focus_keyphrase':
			return __(
				'Update focus keyphrase',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'update_slug':
			return __(
				'Change web address',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'add_internal_link':
			return __(
				'Add internal link',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'update_image_alt':
			return __(
				'Add image description',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'update_taxonomy_suggestion':
			return __(
				'Suggest categories or tags',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
	return __(
		'Other change',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
}

export default function ChangeCard( {
	op,
	n,
	decision,
	onDecide,
	flagged,
	mode,
	adminUrl,
	readOnly,
} ) {
	const label = opLabel( op.op, op.before_markup );
	const headId = `bbai-change-${ op.index }`;
	const blocked = op.status !== 'ok';
	const disabled = readOnly || blocked || op.readOnly;
	const accepted = decision === 'accept';
	return (
		<div
			role="group"
			aria-labelledby={ headId }
			className={ `bbai-change${ accepted ? ' is-accepted' : '' }${
				decision === 'reject' && ! blocked ? ' is-rejected' : ''
			}${ blocked ? ' is-blocked' : '' }` }
		>
			<div className="bbai-change__head">
				<h3 id={ headId } className="bbai-change__title">
					{ sprintf(
						/* translators: 1: change number, 2: operation label. */
						__(
							'Change %1$d: %2$s',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						n,
						label
					) }
				</h3>
				<div className="bbai-change__controls">
					<span className="bbai-change__state">
						{ accepted
							? __(
									'Accepted',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								)
							: __(
									'Rejected',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
					</span>
					<Button
						variant="secondary"
						size="compact"
						aria-pressed={ accepted }
						aria-label={ __(
							'Accept this change',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						className="bbai-change__btn is-accept"
						disabled={ disabled }
						onClick={ () => onDecide( op.index, 'accept' ) }
					>
						{ __(
							'Accept',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
					<Button
						variant="secondary"
						size="compact"
						aria-pressed={ decision === 'reject' }
						aria-label={ __(
							'Reject this change',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						className="bbai-change__btn is-reject"
						disabled={ disabled }
						onClick={ () => onDecide( op.index, 'reject' ) }
					>
						{ __(
							'Reject',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				</div>
			</div>
			{ op.status === 'conflict' && (
				<p className="bbai-change__note is-warning">
					{ __(
						"This part of the post changed, so this change can't be applied.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ op.status === 'unsupported' && (
				<p className="bbai-change__note is-warning">
					{ __(
						"This change isn't supported on this post.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ flagged && ! blocked && (
				<p className="bbai-change__note is-flag">
					{ __(
						'Check this fact before you accept.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			<BlockDiff
				before={ op.before_markup }
				after={ op.op === 'delete_block' ? '' : op.after_markup }
				mode={ mode }
				adminUrl={ adminUrl }
				showBefore={ ! op.readOnly }
			/>
			{ op.rationale && (
				<p className="bbai-change__why">
					{ sprintf(
						/* translators: %s: reason for the change. */
						__(
							'Why this change: %s',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						op.rationale
					) }
				</p>
			) }
		</div>
	);
}
