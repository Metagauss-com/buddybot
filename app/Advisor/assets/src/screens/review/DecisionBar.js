/**
 * Decision bar (WP-19c, UIX-050..054): the Discard menu and the ONE primary button of the
 * workspace ("Apply selected changes", "Accept and create draft" or "Mark as done"). Disabled
 * states print their reason next to the button (aria-describedby) and keep focus order. Every
 * consequential action has a confirm (apply, permanent discard, regenerate, task done) or an
 * undo window (discard idea, discard permanently). Undo tokens live only in this component's
 * state. Shortcuts: `a` opens the apply confirm when enabled, `d` opens the Discard menu.
 */
import { speak } from '@wordpress/a11y';
import { Button } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { GENERATING, READ_ONLY, canEdit } from '../../store/detail';
import { createPoller } from '../../store/polling';
import { useToast } from '../../shell';
import { safeAdminLink } from '../notices/util';
import ApplyDialog from './ApplyDialog';
import DiscardMenu, { PermanentDialog } from './DiscardMenu';
import RegeneratePopover from './RegeneratePopover';
import { useShortcut } from './useShortcuts';
import {
	REGEN_MAX_MS,
	acceptedOps,
	applySuggestion,
	code,
	discardIdea,
	discardPermanent,
	errorText,
	fetchItem,
	findChild,
	regenerate,
	taskDone,
	undoDeadline,
	undoDiscard,
} from './decisions';

/**
 * Text for an apply error (UIX-054, 09b r.err.*).
 *
 * @param {Object} e Normalised error.
 * @return {string} Text.
 */
export function applyErrorText( e ) {
	const c = code( e );
	if ( c === 'post_locked' ) {
		return __(
			'Someone is editing this post. Try again when they are done.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	if ( c === 'stale_suggestion' ) {
		return __(
			'This post was edited after the suggestion was made, so the change was not applied.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return errorText(
		e,
		__(
			'The change could not be applied. Nothing on your site was changed.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		)
	);
}

/**
 * Text for a regenerate error (SUG-092).
 *
 * @param {Object} e Normalised error.
 * @return {string} Text.
 */
export function regenErrorText( e ) {
	const c = code( e );
	if (
		c === 'regen_limit' ||
		c === 'rate_limited' ||
		( e && e.data && e.data.status === 429 )
	) {
		return __(
			'Try a different idea instead: discard this one.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return errorText(
		e,
		__(
			'The suggestion could not be regenerated. Try again later.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		)
	);
}

export default function DecisionBar( { id, nextId, onAdvance, onChanged } ) {
	const { fetchDetail, setDetailItem, setReview } = useDispatch( STORE_NAME );
	const { entry, accept, guard, adminUrl, regenAsk } = useSelect(
		( select ) => {
			const s = select( STORE_NAME );
			const e = s.getDetail( id );
			const run = s.getStatus().data
				? s.getStatus().data.active_run
				: null;
			return {
				entry: e,
				accept: s.getAcceptState( id ),
				guard:
					!! e.item &&
					s.isRunActive() &&
					!! run &&
					Number( run.id ) > 0 &&
					Number( run.id ) === Number( e.item.run_id ),
				adminUrl: s.getBoot().adminUrl || '',
				regenAsk: s.getReview().regen || 0,
			};
		},
		[ id ]
	);
	const toast = useToast();
	const [ dialog, setDialog ] = useState( '' );
	const [ menu, setMenu ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const inFlight = useRef( false );
	const [ undo, setUndo ] = useState( null );
	const [ now, setNow ] = useState( () => Date.now() );
	const [ regen, setRegen ] = useState( null );
	const primaryRef = useRef( null );

	const item = entry.item;
	const type = item ? item.type : '';
	const status = item ? String( item.status || '' ) : '';
	const editable = canEdit( entry );

	// Accept state with the run guard (r.accept.blocked_run).
	let reasons = accept.reasons;
	if ( guard && ! reasons.some( ( r ) => r.code === 'run' ) ) {
		reasons = [
			{
				code: 'run',
				text: __(
					'A run is changing this suggestion. Wait for it to finish.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
			},
			...reasons,
		];
	}
	const enabled = !! item && reasons.length === 0;
	const discardOk =
		!! item &&
		editable &&
		! guard &&
		! READ_ONLY.includes( status ) &&
		! GENERATING.includes( status ) &&
		status !== 'failed';
	const reasonId = `bbai-accept-reason-${ id }`;
	const discardReasonId = `bbai-discard-reason-${ id }`;

	// The stale notice's Regenerate button asks through the review slice.
	useEffect( () => {
		if ( regenAsk && Number( regenAsk ) === Number( id ) ) {
			setReview( { regen: 0 } );
			if ( discardOk ) {
				setDialog( 'regen' );
			}
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- on request.
	}, [ regenAsk ] );

	// Undo countdown (1 s ticks while a window is open).
	useEffect( () => {
		if ( ! undo ) {
			return undefined;
		}
		const t = window.setInterval( () => setNow( Date.now() ), 1000 );
		return () => window.clearInterval( t );
	}, [ undo ] );

	// Regenerate polling: GET the item until it leaves regenerate_requested (max 10 min).
	useEffect( () => {
		if ( ! regen ) {
			return undefined;
		}
		let alive = true;
		const poller = createPoller( {
			isActive: () => alive,
			poll: async () => {
				const res = await fetchItem( regen.id );
				const done =
					res.ok && res.data.status !== 'regenerate_requested';
				if ( res.ok ) {
					setDetailItem( regen.id, res.data );
				}
				if ( Date.now() - regen.at > REGEN_MAX_MS ) {
					alive = false;
					poller.stop();
					setRegen( null );
					return;
				}
				if ( ! done ) {
					return;
				}
				alive = false;
				poller.stop();
				setRegen( null );
				const child = await findChild( regen.id );
				onChanged();
				if ( child ) {
					onAdvance( child.id );
					toast(
						__(
							'A new version is ready for review.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						{
							status: 'success',
						}
					);
				}
			},
		} );
		poller.start();
		return () => {
			alive = false;
			poller.stop();
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- per request.
	}, [ regen ] );

	const label = () => {
		if ( type === 'manual_task' ) {
			return __(
				'Mark as done',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		}
		if ( type === 'new_post' ) {
			return __(
				'Accept and create draft',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		}
		return __(
			'Apply selected changes',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	};

	const openApply = () => {
		if ( enabled && ! inFlight.current ) {
			setDialog( 'apply' );
		}
	};

	useShortcut(
		'a',
		__(
			'Apply selected changes (opens the confirm)',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		openApply,
		!! id
	);
	useShortcut(
		'd',
		__(
			'Open the Discard menu',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		() => {
			if ( discardOk ) {
				setMenu( true );
			}
		},
		!! id
	);

	const closeDialog = () => {
		setDialog( '' );
		if ( primaryRef.current ) {
			primaryRef.current.focus();
		}
	};

	const afterDone = ( message ) => {
		onChanged();
		speak( message );
		if ( nextId ) {
			onAdvance( nextId );
		}
	};

	const runApply = async () => {
		if ( inFlight.current ) {
			return;
		}
		inFlight.current = true;
		setBusy( true );
		const res =
			type === 'manual_task'
				? await taskDone( id )
				: await applySuggestion( id, entry );
		inFlight.current = false;
		setBusy( false );
		setDialog( '' );
		if ( ! res.ok ) {
			const c = code( res.error );
			toast( applyErrorText( res.error ), { status: 'error' } );
			if (
				[
					'stale_suggestion',
					'missing_input',
					'no_op_accepted',
					'post_locked',
				].includes( c )
			) {
				fetchDetail( id );
			}
			return;
		}
		const data = res.data || {};
		if ( type === 'manual_task' ) {
			setDetailItem( id, data );
			toast(
				__(
					'Task marked as done.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				{ status: 'success' }
			);
			afterDone(
				__(
					'Task marked as done.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				)
			);
			return;
		}
		if ( data.new_post ) {
			const draft = safeAdminLink( data.new_post.edit_url, adminUrl );
			toast(
				__(
					'Draft created. Open it to finish and publish.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				{
					status: 'success',
					actions: draft
						? [
								{
									label: __(
										'Open the draft',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									url: draft,
								},
							]
						: [],
				}
			);
		} else {
			const revs = safeAdminLink( data.revisions_link, adminUrl );
			const hint = data.undo_hint ? ` ${ data.undo_hint }` : '';
			toast(
				__(
					'Applied to your site. A revision was saved so you can go back.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) + hint,
				{
					status: 'success',
					actions: revs
						? [
								{
									label: __(
										'See revisions',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									url: revs,
								},
							]
						: [],
				}
			);
		}
		if ( typeof data.cache_note === 'string' && data.cache_note ) {
			toast(
				__(
					'If your site uses a page cache or CDN, visitors may see the old version for a while.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				{ status: 'info' }
			);
		}
		( Array.isArray( data.warnings ) ? data.warnings : [] ).forEach(
			( w ) => toast( String( w ), { status: 'warning' } )
		);
		fetchDetail( id );
		afterDone(
			__(
				'Applied to your site',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			)
		);
	};

	const startUndoWindow = ( res, mode ) => {
		const d = res.data || {};
		if ( d.suggestion && d.suggestion.id ) {
			setDetailItem( id, d.suggestion );
		}
		if ( d.undo_token ) {
			setUndo( {
				id,
				token: String( d.undo_token ),
				deadline: undoDeadline( d.undo_until ),
				mode,
				expired: false,
			} );
			setNow( Date.now() );
		}
	};

	const runIdea = async () => {
		if ( inFlight.current ) {
			return;
		}
		inFlight.current = true;
		const res = await discardIdea( id );
		inFlight.current = false;
		if ( ! res.ok ) {
			toast(
				errorText(
					res.error,
					__(
						'It could not be discarded.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				),
				{
					status: 'error',
				}
			);
			return;
		}
		startUndoWindow( res, 'idea' );
		toast(
			__(
				'Idea discarded. It may be suggested again if the data changes.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			{ status: 'success' }
		);
		afterDone(
			__(
				'Idea discarded.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			)
		);
	};

	const runPermanent = async ( reason ) => {
		if ( inFlight.current ) {
			return;
		}
		inFlight.current = true;
		setBusy( true );
		const res = await discardPermanent( id, reason );
		inFlight.current = false;
		setBusy( false );
		setDialog( '' );
		if ( ! res.ok ) {
			toast(
				errorText(
					res.error,
					__(
						'It could not be discarded.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				),
				{
					status: 'error',
				}
			);
			return;
		}
		startUndoWindow( res, 'permanent' );
		toast(
			__(
				'Discarded permanently. It will not be suggested again.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			{ status: 'success' }
		);
		afterDone(
			__(
				'Discarded permanently.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			)
		);
	};

	const runRegen = async ( reasonsList, note ) => {
		if ( inFlight.current ) {
			return;
		}
		inFlight.current = true;
		setBusy( true );
		const res = await regenerate( id, reasonsList, note );
		inFlight.current = false;
		setBusy( false );
		setDialog( '' );
		if ( ! res.ok ) {
			toast( regenErrorText( res.error ), { status: 'error' } );
			return;
		}
		setDetailItem( id, {
			...item,
			status: 'regenerate_requested',
		} );
		onChanged();
		speak(
			sprintf(
				/* translators: %1$s: suggestion title. */
				__(
					'Regenerating "%1$s"',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				String( item.title || '' )
			)
		);
		setRegen( { id, at: Date.now() } );
	};

	const runUndoDiscard = async () => {
		const u = undo;
		if ( ! u || inFlight.current ) {
			return;
		}
		if ( Date.now() > u.deadline ) {
			setUndo( { ...u, expired: true } );
			return;
		}
		inFlight.current = true;
		const res = await undoDiscard( u.id, u.token );
		inFlight.current = false;
		if ( ! res.ok ) {
			setUndo( { ...u, token: '', expired: true } );
			if ( code( res.error ) !== 'undo_expired' ) {
				toast(
					errorText(
						res.error,
						__(
							'Too late to undo here.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						)
					),
					{
						status: 'error',
					}
				);
			}
			return;
		}
		setUndo( null );
		if ( res.data && res.data.id ) {
			setDetailItem( u.id, res.data );
		}
		onChanged();
		onAdvance( u.id );
		toast(
			__(
				'Discard undone.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			{ status: 'success' }
		);
	};

	if ( ! id ) {
		return null;
	}

	const left = undo
		? Math.max( 0, Math.ceil( ( undo.deadline - now ) / 1000 ) )
		: 0;
	const tooLate = !! undo && ( undo.expired || left === 0 );
	const discardBlocked = ! discardOk && !! item;

	return (
		<div className="bbai-decision" data-bbai-tour="decision">
			{ undo && (
				<div className="bbai-decision__undo" role="status">
					{ tooLate ? (
						<span>
							{ __(
								'Too late to undo here.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }{ ' ' }
							{ undo.mode === 'permanent'
								? __(
										'You can restore it in Settings, Content rules.',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									)
								: __(
										'Discarded ideas can come back if your data changes. Find them in All suggestions, status Discarded idea.',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
						</span>
					) : (
						<>
							<span>
								{ sprintf(
									/* translators: %d: seconds left. */
									__(
										'Undo is possible for %d more seconds.',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									left
								) }
							</span>
							<Button variant="link" onClick={ runUndoDiscard }>
								{ __(
									'Undo',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</Button>
						</>
					) }
					<Button
						variant="link"
						onClick={ () => setUndo( null ) }
						label={ __(
							'Dismiss',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
						icon="no-alt"
						size="small"
					/>
				</div>
			) }
			{ regen && (
				<span className="bbai-decision__regen" role="status">
					{ __(
						'Being written',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</span>
			) }
			<Button
				variant="secondary"
				icon="update"
				disabled={ discardBlocked }
				accessibleWhenDisabled
				aria-describedby={
					discardBlocked ? discardReasonId : undefined
				}
				label={ __(
					'Regenerate this suggestion',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				showTooltip={ false }
				className="bbai-decision__regenerate"
				onClick={ () => setDialog( 'regen' ) }
			>
				{ __(
					'Regenerate',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			<DiscardMenu
				open={ menu }
				onToggle={ setMenu }
				disabled={ discardBlocked }
				describedBy={ discardBlocked ? discardReasonId : undefined }
				onRegenerate={ () => setDialog( 'regen' ) }
				onIdea={ runIdea }
				onPermanent={ () => setDialog( 'perm' ) }
			/>
			{ discardBlocked && (
				<span id={ discardReasonId } className="screen-reader-text">
					{ guard
						? __(
								'A run is changing this suggestion. Wait for it to finish.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							)
						: __(
								'This suggestion cannot be discarded now.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
				</span>
			) }
			<Button
				ref={ primaryRef }
				variant="primary"
				className="bbai-decision__primary"
				disabled={ ! enabled || busy }
				accessibleWhenDisabled
				isBusy={ busy && dialog === 'apply' }
				aria-describedby={ enabled ? undefined : reasonId }
				onClick={ openApply }
			>
				{ label() }
			</Button>
			{ ! enabled && reasons.length > 0 && (
				<span id={ reasonId } className="bbai-decision__reason">
					{ reasons.map( ( r ) => r.text ).join( ' ' ) }
				</span>
			) }
			{ dialog === 'apply' && item && (
				<ApplyDialog
					item={ item }
					count={ acceptedOps( entry ).length }
					rateNote={
						entry.preview &&
						typeof entry.preview.rate_note === 'string'
							? entry.preview.rate_note
							: ''
					}
					isBusy={ busy }
					onConfirm={ runApply }
					onCancel={ closeDialog }
				/>
			) }
			{ dialog === 'perm' && item && (
				<PermanentDialog
					title={ String( item.title || '' ) }
					isBusy={ busy }
					onConfirm={ runPermanent }
					onCancel={ closeDialog }
				/>
			) }
			{ dialog === 'regen' && item && (
				<RegeneratePopover
					isBusy={ busy }
					onConfirm={ runRegen }
					onCancel={ closeDialog }
				/>
			) }
		</div>
	);
}
