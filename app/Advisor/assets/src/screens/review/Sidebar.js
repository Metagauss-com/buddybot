/**
 * Suggestion sidebar (WP-19b, SRS 09 4.3). Only the "Suggestion" tab exists in v1: the AI
 * refine tab is not rendered (D-038) and `#bbai-refine` stays an empty region. Sections:
 * why, evidence, impact (only with an estimate), confidence/effort (only when present),
 * needs your input, search appearance (read-only values of SEO ops), author line for new
 * posts, internal links added by accepted changes.
 */
import { useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { canEdit, effectiveDecisions, viewOps } from '../../store/detail';
import { ImpactPill, StatusChip } from './Chips';
import Evidence from './Evidence';
import NeedsInput from './NeedsInput';
import { markupText, safeLinks } from './safeMarkup';

/**
 * Reasoning as an object (the column is stored as JSON text).
 *
 * @param {*} raw Reasoning.
 * @return {Object} Note.
 */
export function reasoningOf( raw ) {
	if ( raw && typeof raw === 'object' ) {
		return raw;
	}
	if ( typeof raw === 'string' && raw.trim() ) {
		try {
			const v = JSON.parse( raw );
			return v && typeof v === 'object' ? v : { why_this_post: raw };
		} catch {
			return { why_this_post: raw };
		}
	}
	return {};
}

const LEVELS = () => ( {
	high: __( 'High', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	medium: __( 'Medium', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	med: __( 'Medium', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	low: __( 'Low', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
} );

function Why( { note } ) {
	const rows = [
		[
			__(
				'Why this post',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			note.why_this_post || note.summary,
		],
		[
			__( 'Why now', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			note.why_now,
		],
		[
			__(
				'What changes',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			note.what_changes,
		],
		[
			__(
				'Expected effect',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			note.expected_benefit || note.expected_effect,
		],
	].filter( ( r ) => typeof r[ 1 ] === 'string' && r[ 1 ].trim() );
	let risks = note.risks;
	if ( typeof risks === 'string' ) {
		risks = risks.trim() ? [ risks ] : [];
	}
	risks = Array.isArray( risks ) ? risks.map( String ).filter( Boolean ) : [];
	if ( ! rows.length && ! risks.length ) {
		return null;
	}
	return (
		<section
			className="bbai-side__section bbai-side__why"
			aria-labelledby="bbai-side-why"
		>
			<h3 id="bbai-side-why">
				{ __(
					'Why this suggestion',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h3>
			<dl className="bbai-side__dl">
				{ rows.map( ( [ k, v ] ) => (
					<div key={ k }>
						<dt>{ k }</dt>
						<dd>{ v }</dd>
					</div>
				) ) }
			</dl>
			{ risks.length > 0 && (
				<>
					<h4>
						{ __(
							'Risks',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</h4>
					<ul className="bbai-side__list">
						{ risks.map( ( r, i ) => (
							<li key={ i }>{ r }</li>
						) ) }
					</ul>
				</>
			) }
		</section>
	);
}

export default function Sidebar( { id } ) {
	const { entry, adminUrl } = useSelect(
		( select ) => ( {
			entry: select( STORE_NAME ).getDetail( id ),
			adminUrl: select( STORE_NAME ).getBoot().adminUrl || '',
		} ),
		[ id ]
	);
	const item = entry.item;
	if ( ! id || ! item ) {
		return <div id="bbai-refine" className="bbai-side__refine" />;
	}
	const payload = item.payload || {};
	const note = reasoningOf( item.reasoning );
	const ops = viewOps( entry );
	const decisions = effectiveDecisions( entry );
	const levels = LEVELS();
	const estimate = item.impact_estimate || payload.impact_estimate;
	const editable = canEdit( entry );
	const seo = ops.filter( ( o ) =>
		[ 'update_seo_title', 'update_meta_description' ].includes( o.op )
	);
	const links = [];
	ops.forEach( ( o ) => {
		if ( decisions[ o.index ] === 'accept' ) {
			safeLinks( o.after_markup, adminUrl ).forEach( ( l ) => {
				if ( ! links.some( ( x ) => x.href === l.href ) ) {
					links.push( l );
				}
			} );
		}
	} );
	const confidence =
		levels[ String( payload.confidence || '' ).toLowerCase() ];
	const effort = levels[ String( payload.effort || '' ).toLowerCase() ];

	return (
		<div className="bbai-side">
			<h2 className="bbai-side__tab">
				{ __(
					'Suggestion',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h2>
			<p className="bbai-side__pills">
				<ImpactPill priority={ item.priority } />
				<StatusChip
					status={ item.status }
					recheck={ !! Number( item.needs_recheck ) }
					pill
				/>
			</p>
			<Why note={ note } />
			<Evidence evidence={ item.evidence } />
			{ estimate &&
				estimate.low !== undefined &&
				estimate.high !== undefined && (
					<section className="bbai-side__section">
						<p>
							<span className="bbai-tag">
								{ __(
									'Estimate',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</span>{ ' ' }
							{ sprintf(
								/* translators: 1: low estimate, 2: high estimate. */
								__(
									'Estimated gain: %1$s to %2$s extra clicks a month',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								String( estimate.low ),
								String( estimate.high )
							) }
						</p>
						<p className="bbai-side__help">
							{ __(
								'This is an estimate from your current numbers. It is not a promise.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</p>
					</section>
				) }
			{ ( confidence || effort ) && (
				<p className="bbai-side__levels">
					{ confidence &&
						sprintf(
							/* translators: %s: High, Medium or Low. */
							__(
								'Confidence: %s',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							confidence
						) }
					{ confidence && effort ? ' · ' : '' }
					{ effort &&
						sprintf(
							/* translators: %s: High, Medium or Low. */
							__(
								'Effort: %s',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							effort
						) }
				</p>
			) }
			<NeedsInput id={ id } item={ item } editable={ editable } />
			{ seo.length > 0 && (
				<section
					className="bbai-side__section"
					aria-labelledby="bbai-side-seo"
				>
					<h3 id="bbai-side-seo">
						{ __(
							'Search appearance',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</h3>
					<dl className="bbai-side__dl">
						{ seo.map( ( o ) => (
							<div key={ o.index }>
								<dt>
									{ o.op === 'update_seo_title'
										? __(
												'Page title',
												'buddybot-ai-custom-ai-assistant-and-chat-agent'
											)
										: __(
												'Search description',
												'buddybot-ai-custom-ai-assistant-and-chat-agent'
											) }
								</dt>
								<dd>{ markupText( o.after_markup ) }</dd>
							</div>
						) ) }
					</dl>
				</section>
			) }
			{ item.type === 'new_post' && (
				<p className="bbai-side__author">
					{ __(
						'Author: chosen by your BuddyBot authorship settings when the draft is created.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ links.length > 0 && (
				<section
					className="bbai-side__section"
					aria-labelledby="bbai-side-links"
				>
					<h3 id="bbai-side-links">
						{ __(
							'Internal links added',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</h3>
					<p className="bbai-side__help">
						{ __(
							'Every link points to a real page on your site.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
					<ul className="bbai-side__list">
						{ links.map( ( l ) => (
							<li key={ l.href }>
								<a href={ l.href }>{ l.text }</a>
							</li>
						) ) }
					</ul>
				</section>
			) }
			<div id="bbai-refine" className="bbai-side__refine" />
		</div>
	);
}
