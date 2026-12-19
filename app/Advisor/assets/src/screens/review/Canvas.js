/**
 * Review canvas for one suggestion (WP-19b, SRS 09 4.3): heading (focused on selection), state
 * banners, change cards with per-change Accept / Reject, a gap row for unchanged blocks, the
 * new-post preview, and the decision area slot (19c renders Apply/Discard there). Decisions are
 * PATCHed as the whole list, debounced 500 ms, one request in flight.
 */
import { speak } from '@wordpress/a11y';
import { Button, Notice } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import {
	GENERATING,
	READ_ONLY,
	decidable,
	effectiveDecisions,
	isFlagged,
	isForbidden,
	isStale,
	viewOps,
} from '../../store/detail';
import { Skeleton, useToast } from '../../shell';
import ChangeCard from './ChangeCard';
import NewPostPreview from './NewPostPreview';
import ManualTask from './ManualTask';
import UndoApplied from './UndoApplied';
import { blockCount, renderSafe } from './safeMarkup';
import { displayTitle } from './util';

let keyboardUsed = false;
if ( typeof document !== 'undefined' ) {
	document.addEventListener( 'keydown', () => ( keyboardUsed = true ), true );
	document.addEventListener(
		'pointerdown',
		() => ( keyboardUsed = false ),
		true
	);
}

/**
 * True when the last input was a key press (reset by the next pointer press).
 *
 * @return {boolean} Keyboard in use.
 */
function keyboardWasUsed() {
	return keyboardUsed;
}

/**
 * Debounced whole-list PATCH of decisions; one request in flight, the latest list wins.
 *
 * @param {number} id Suggestion id.
 * @return {Function} schedule( map ).
 */
function useDecisionSave( id ) {
	const { saveDecisions } = useDispatch( STORE_NAME );
	const toast = useToast();
	const timer = useRef( null );
	const busy = useRef( false );
	const next = useRef( null );
	useEffect(
		() => () => {
			window.clearTimeout( timer.current );
			timer.current = null;
		},
		[ id ]
	);
	const send = async () => {
		if ( busy.current || ! next.current ) {
			return;
		}
		const map = next.current;
		next.current = null;
		busy.current = true;
		const res = await saveDecisions( id, map );
		busy.current = false;
		if ( ! res.ok ) {
			toast(
				__(
					"Your choice couldn't be saved. It's kept on this page for now.",
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				{ status: 'error' }
			);
		}
		if ( next.current ) {
			send();
		}
	};
	return ( map ) => {
		next.current = map;
		window.clearTimeout( timer.current );
		timer.current = window.setTimeout( send, 500 );
	};
}

export default function Canvas( {
	id,
	prevId,
	nextId,
	mode = 'side',
	onSwitchMode = null,
} ) {
	const { fetchDetail, keepDetail, setDecisions, setReview } =
		useDispatch( STORE_NAME );
	const { entry, adminUrl } = useSelect(
		( select ) => ( {
			entry: select( STORE_NAME ).getDetail( id ),
			adminUrl: select( STORE_NAME ).getBoot().adminUrl || '',
		} ),
		[ id ]
	);
	const heading = useRef( null );
	const [ showAll, setShowAll ] = useState( false );
	const schedule = useDecisionSave( id );

	useEffect( () => {
		setShowAll( false );
		if ( ! id ) {
			return;
		}
		keepDetail( [ prevId, id, nextId ] );
		fetchDetail( id );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- per selection.
	}, [ id ] );

	// Prefetch one neighbour once the current one is loaded.
	const loaded = !! entry.item;
	useEffect( () => {
		if ( loaded && nextId ) {
			fetchDetail( nextId );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once per load.
	}, [ loaded, nextId ] );

	// Focus the heading on selection change once it exists. The ring stays hidden when the
	// last input was not the keyboard (page load, a click in the queue); keyboard users keep
	// it (WP-QA-d11, DQ-30).
	useEffect( () => {
		const el = heading.current;
		if ( loaded && el ) {
			el.classList.toggle( 'is-quiet', ! keyboardWasUsed() );
			el.focus();
			const clear = () => el.classList.remove( 'is-quiet' );
			el.addEventListener( 'blur', clear, { once: true } );
			return () => el.removeEventListener( 'blur', clear );
		}
		return undefined;
	}, [ loaded, id ] );

	if ( ! id ) {
		return (
			<p className="bbai-review__placeholder">
				{ __(
					'Select a suggestion',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		);
	}
	if ( entry.error && ! entry.item ) {
		return (
			<Notice status="error" isDismissible={ false }>
				<p>
					{ __(
						"This suggestion couldn't be loaded.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				<Button variant="secondary" onClick={ () => fetchDetail( id ) }>
					{ __(
						'Retry',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</Notice>
		);
	}
	if ( ! entry.item ) {
		return (
			<div aria-busy="true">
				<p>
					{ __(
						'Loading the suggestion…',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				<Skeleton lines={ 6 } />
			</div>
		);
	}

	const item = entry.item;
	const status = String( item.status || '' );
	const generating = GENERATING.includes( status );
	const stale = status === 'stale' || isStale( entry.previewError );
	const forbidden = isForbidden( entry.previewError );
	const readOnly =
		READ_ONLY.includes( status ) ||
		generating ||
		stale ||
		forbidden ||
		status === 'failed';
	const ops = viewOps( entry );
	const decisions = effectiveDecisions( entry );
	const payload = item.payload || {};
	const partial =
		ops.some( ( o ) => o.status === 'unsupported' ) ||
		( Array.isArray( payload.dropped_ops ) &&
			payload.dropped_ops.length > 0 );
	const rateNote =
		entry.preview && typeof entry.preview.rate_note === 'string'
			? entry.preview.rate_note
			: '';

	const decide = ( index, decision ) => {
		const map = { ...decisions, [ index ]: decision };
		setDecisions( id, map );
		schedule( map );
		const n = ops.findIndex( ( o ) => o.index === index ) + 1;
		const msg =
			decision === 'accept'
				? /* translators: %d: change number. */
					__(
						'Change %d accepted',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				: /* translators: %d: change number. */
					__(
						'Change %d rejected',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					);
		speak( sprintf( msg, n ) );
	};
	const all = ( decision ) => {
		const map = { ...decisions };
		ops.filter( decidable ).forEach(
			( o ) => ( map[ o.index ] = decision )
		);
		setDecisions( id, map );
		schedule( map );
		speak(
			decision === 'accept'
				? __(
						'All changes accepted',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				: __(
						'All changes rejected',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
		);
	};

	const isEdit =
		! generating &&
		status !== 'failed' &&
		item.type !== 'new_post' &&
		item.type !== 'manual_task';
	const usable = ops.filter( decidable );
	const accepted = usable.filter(
		( o ) => decisions[ o.index ] === 'accept'
	).length;
	const rejected = usable.filter(
		( o ) => decisions[ o.index ] === 'reject'
	).length;

	let body;
	if ( generating ) {
		body = (
			<div aria-busy="true">
				<p>
					{ status === 'regenerate_requested'
						? sprintf(
								/* translators: %1$s: suggestion title. */
								__(
									'Regenerating "%1$s"',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								String( item.title || '' )
							)
						: __(
								'Being written',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
				</p>
				<Skeleton lines={ 5 } />
			</div>
		);
	} else if ( status === 'failed' ) {
		body = (
			<Notice status="error" isDismissible={ false }>
				{ __(
					"This suggestion couldn't be written because the AI answer was incomplete.",
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Notice>
		);
	} else if ( item.type === 'new_post' ) {
		body = <NewPostPreview item={ item } adminUrl={ adminUrl } />;
	} else if ( item.type === 'manual_task' ) {
		body = <ManualTask item={ item } adminUrl={ adminUrl } />;
	} else {
		const changed = ops.filter( ( o ) => o.op !== 'delete_block' ).length;
		const after = entry.preview ? entry.preview.after_content : '';
		const hidden = Math.max( 0, blockCount( after ) - changed );
		body = (
			<>
				{ ops.map( ( op, i ) => (
					<ChangeCard
						key={ op.op_id || i }
						op={ op }
						n={ i + 1 }
						decision={ decisions[ op.index ] }
						onDecide={ decide }
						flagged={ isFlagged( item, op.index ) }
						mode={ mode }
						adminUrl={ adminUrl }
						readOnly={ readOnly }
					/>
				) ) }
				{ hidden > 0 && (
					<div className="bbai-review__gap">
						<p>
							{ sprintf(
								/* translators: %1$d: number of blocks. */
								_n(
									'%1$d unchanged block hidden',
									'%1$d unchanged blocks hidden',
									hidden,
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								hidden
							) }
						</p>
						<Button
							variant="link"
							aria-expanded={ showAll }
							onClick={ () => setShowAll( ! showAll ) }
						>
							{ __(
								'Show unchanged content',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</Button>
						{ showAll && (
							<div className="bbai-review__full">
								{ renderSafe( after, { adminUrl } ) }
							</div>
						) }
					</div>
				) }
			</>
		);
	}

	return (
		<div className="bbai-canvas">
			<h2
				ref={ heading }
				tabIndex={ -1 }
				className="bbai-canvas__title"
				id="bbai-canvas-title"
				title={
					displayTitle( item.title ).cut ? item.title : undefined
				}
			>
				{ displayTitle( item.title ).text ||
					sprintf(
						/* translators: %d: suggestion id. */
						__(
							'Suggestion %d',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						id
					) }
			</h2>
			{ item.post_permalink && (
				<p className="bbai-canvas__permalink">
					{ item.post_permalink }
				</p>
			) }
			{ isEdit && (
				<div className="bbai-canvas__meta">
					<div className="bbai-canvas__top">
						<p className="bbai-canvas__hint">
							{ __(
								'Showing only the blocks BuddyBot wants to change',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</p>
						{ onSwitchMode && (
							<Button variant="link" onClick={ onSwitchMode }>
								{ mode === 'side'
									? __(
											'Switch to stacked',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										)
									: __(
											'Switch to side by side',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
							</Button>
						) }
					</div>
					<p className="bbai-canvas__counts">
						<span>
							{ sprintf(
								/* translators: %d: number of proposed changes. */
								_n(
									'%d proposed change',
									'%d proposed changes',
									ops.length,
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								ops.length
							) }
						</span>
						<span className="bbai-canvas__tally">
							{ sprintf(
								/* translators: 1: number accepted, 2: number rejected. */
								__(
									'%1$d accepted, %2$d rejected',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								accepted,
								rejected
							) }
						</span>
						{ ! readOnly && usable.length > 0 && (
							<span className="bbai-canvas__all">
								<Button
									variant="link"
									onClick={ () => all( 'accept' ) }
								>
									{ __(
										'Accept all changes',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</Button>
								<Button
									variant="link"
									onClick={ () => all( 'reject' ) }
								>
									{ __(
										'Reject all changes',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</Button>
							</span>
						) }
					</p>
				</div>
			) }
			{ stale && (
				<Notice status="warning" isDismissible={ false }>
					<p>
						{ __(
							"The post was edited after this suggestion was made, so BuddyBot didn't apply it.",
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
					<div className="bbai-review__stale-slot">
						{ ! forbidden && status !== 'expired' && (
							<Button
								variant="secondary"
								onClick={ () => setReview( { regen: id } ) }
							>
								{ __(
									'Regenerate',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</Button>
						) }
					</div>
				</Notice>
			) }
			{ forbidden && ! stale && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						"You can read this suggestion but can't edit the post.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Notice>
			) }
			{ READ_ONLY.includes( status ) && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'This suggestion is closed. You can read it but not change it.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Notice>
			) }
			{ partial && ! generating && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						"Some changes couldn't be checked, so they were left out. The rest are ready.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Notice>
			) }
			{ body }
			<div className="bbai-review__decision">
				{ rateNote && (
					<p className="bbai-review__rate-note">{ rateNote }</p>
				) }
				{ status === 'applied' && (
					<UndoApplied id={ id } item={ item } />
				) }
			</div>
		</div>
	);
}
