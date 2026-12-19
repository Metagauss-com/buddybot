/**
 * Status chip, type label and impact pill: icon + word, never colour alone (WP-19a, DQ-32).
 */
import { Icon } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { impactInfo, statusInfo, typeInfo } from './util';

export function StatusChip( { status, recheck = false, pill = false } ) {
	const s = statusInfo( status );
	return (
		<span
			className={ `bbai-chip bbai-chip--${ status }${
				pill ? ' bbai-pill' : ''
			}` }
		>
			<Icon icon={ s.icon } size={ pill ? 14 : 16 } />
			<span>{ s.label }</span>
			{ recheck && (
				<span className="bbai-chip__recheck">
					{ __(
						'Check again',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</span>
			) }
		</span>
	);
}

export function TypeLabel( { type, pill = false } ) {
	const t = typeInfo( type );
	return (
		<span className={ `bbai-type${ pill ? ' bbai-pill' : '' }` }>
			<Icon icon={ t.icon } size={ pill ? 14 : 16 } />
			<span>{ t.label }</span>
		</span>
	);
}

/**
 * Impact pill from the stored priority (the field the "Impact" sort uses). Three bars, the
 * filled ones show the level; the word carries the meaning.
 *
 * @param {Object} props          Props.
 * @param {number} props.priority Stored priority 1-100.
 * @return {?Element} Pill or null without a priority.
 */
export function ImpactPill( { priority } ) {
	const i = impactInfo( priority );
	if ( ! i ) {
		return null;
	}
	return (
		<span className={ `bbai-pill bbai-impact bbai-impact--${ i.level }` }>
			<svg
				width="12"
				height="12"
				viewBox="0 0 12 12"
				aria-hidden="true"
				focusable="false"
			>
				{ [ 0, 1, 2 ].map( ( n ) => (
					<rect
						key={ n }
						x={ 1 + n * 4 }
						y={ 8 - n * 3 }
						width="2.5"
						height={ 3 + n * 3 }
						className={ n < i.bars ? 'is-on' : '' }
					/>
				) ) }
			</svg>
			<span>{ i.label }</span>
		</span>
	);
}
