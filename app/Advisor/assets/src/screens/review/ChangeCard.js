/**
 * One change card (WP-19b, UIX-051): a group labelled "Change n: <operation>", the diff, a
 * "Why this change" line and an Accept / Reject radio pair with a visible state word.
 */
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
	const name = `bbai-decision-${ op.index }`;
	const blocked = op.status !== 'ok';
	const disabled = readOnly || blocked || op.readOnly;
	const accepted = decision === 'accept';
	return (
		<div
			role="group"
			aria-labelledby={ headId }
			className={ `bbai-change${ accepted ? ' is-accepted' : '' }${
				blocked ? ' is-blocked' : ''
			}` }
		>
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
			{ op.status === 'conflict' && (
				<p className="bbai-change__note is-warning">
					{ __(
						'This part of the post changed. This change cannot be applied.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ op.status === 'unsupported' && (
				<p className="bbai-change__note is-warning">
					{ __(
						'This change is not supported on this post.',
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
			<div
				role="radiogroup"
				aria-labelledby={ headId }
				className="bbai-change__toggle"
			>
				{ [ 'accept', 'reject' ].map( ( d ) => (
					// eslint-disable-next-line jsx-a11y/label-has-associated-control -- the input is nested.
					<label
						key={ d }
						className={ `bbai-seg${
							decision === d ? ' is-checked' : ''
						}` }
					>
						<input
							type="radio"
							name={ name }
							value={ d }
							checked={ decision === d }
							disabled={ disabled }
							onChange={ () => onDecide( op.index, d ) }
						/>
						{ d === 'accept'
							? __(
									'Accept this change',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								)
							: __(
									'Reject this change',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
					</label>
				) ) }
				<strong className="bbai-change__state">
					{ accepted
						? __(
								'Accepted',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							)
						: __(
								'Rejected',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
				</strong>
			</div>
		</div>
	);
}
