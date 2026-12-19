/**
 * Settings frame (SRS 09 4.4, UIX-060..064; WP-18d): filter box, vertical section list with
 * live status lines, detail panel, sticky save bar. One section is edited at a time: the draft
 * belongs to the current section, Save sends only its changed keys, and leaving a section (or
 * the page) with unsaved changes asks first (09b d.leave, beforeunload). Section in the URL
 * (`section=<id>`, unknown -> conn); the last one is kept in /ui-state settings.last_section.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import Tour from '../../shell/Tour';
import { budgetTour, connectTour, settingsTour } from './tour';
import { readArg } from '../../shell/useUrlState';
import ConfirmDialog from '../../shell/ConfirmDialog';
import Skeleton from '../../shell/Skeleton';
import { useToast } from '../../shell/Toasts';
import usePlanToast from '../../shell/plans/usePlanToast';
import SidebarNav from './SidebarNav';
import FilterBox from './FilterBox';
import SaveBar from './SaveBar';
import { DraftContext } from './fields';
import { baseValue, changedKeys, fieldId, saveChanges } from './util';

export const DEFAULT_SECTION = 'conn';

/**
 * Sections the user may see.
 *
 * @param {Array}  all  Section definitions.
 * @param {Object} boot Boot data.
 * @return {Array} Sections.
 */
export function visibleSections( all, boot ) {
	const caps = ( boot && boot.caps ) || {};
	return all.filter( ( s ) => {
		if ( s.admin && ! caps.secrets ) {
			return false; // UIX-062: manage_options as well (caps.secrets maps to it).
		}
		return !! caps.manage || s.id === 'notifications';
	} );
}

/**
 * Filter match on title and field labels.
 *
 * @param {Object} section Section.
 * @param {string} query   Filter.
 * @return {boolean} Match.
 */
export function matches( section, query ) {
	const q = String( query || '' )
		.trim()
		.toLowerCase();
	if ( ! q ) {
		return true;
	}
	return [ section.title, ...( section.labels || [] ) ].some( ( t ) =>
		String( t ).toLowerCase().includes( q )
	);
}

function setUrlSection( id ) {
	const url = new URL( window.location.href );
	if ( id === DEFAULT_SECTION ) {
		url.searchParams.delete( 'section' );
	} else {
		url.searchParams.set( 'section', id );
	}
	window.history.replaceState( null, '', url.toString() );
}

export default function Settings( { sections: all } ) {
	const data = useSelect( ( select ) => {
		const s = select( STORE_NAME );
		return {
			boot: s.getBoot(),
			settings: s.getSettings(),
			prefs: s.getPrefs(),
			budget: s.getBudget(),
			entitlements: s.getEntitlements(),
			uiState: s.getUiState(),
			connections: s.getConnections(),
			voice: s.getVoice(),
			discards: s.getDiscards(),
			onboarding: s.getOnboarding(),
		};
	}, [] );
	const store = useDispatch( STORE_NAME );
	const toast = useToast();
	usePlanToast( data.entitlements.data );
	const sections = useMemo(
		() => visibleSections( all, data.boot ),
		[ all, data.boot ]
	);
	const ids = sections.map( ( s ) => s.id );
	const fallback = ids.includes( DEFAULT_SECTION )
		? DEFAULT_SECTION
		: ids[ 0 ];
	const urlHadSection = useRef(
		new URLSearchParams( window.location.search ).has( 'section' )
	);
	const [ current, setCurrent ] = useState( () =>
		readArg( window.location.search, 'section', ids, fallback )
	);
	const [ query, setQuery ] = useState( '' );
	const [ draft, setDraft ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ pending, setPending ] = useState( null );
	const restored = useRef( false );

	const manage = !! ( data.boot.caps && data.boot.caps.manage );
	const tours = useMemo(
		() => [ settingsTour(), connectTour(), budgetTour() ],
		[]
	);

	useEffect( () => {
		if ( manage ) {
			store.fetchSettings();
			store.fetchEntitlements();
			store.fetchBudget();
			store.fetchConnections();
			store.fetchVoice();
			store.fetchDiscards();
			store.fetchOnboarding();
		}
		store.fetchPrefs();
		store.fetchUiState();
	}, [ manage, store ] );

	const ctx = useMemo(
		() => ( {
			boot: data.boot,
			settings: data.settings.data || {},
			prefs: data.prefs.data || {},
			budget: data.budget.data || {},
			entitlements: data.entitlements.data || {},
			uiState: data.uiState.data || {},
			connections: data.connections.data || {},
			voice: data.voice.data || {},
			discards: data.discards.data || [],
		} ),
		[ data ]
	);

	// Last section from /ui-state when the URL names none.
	useEffect( () => {
		if ( restored.current || ! data.uiState.data ) {
			return;
		}
		restored.current = true;
		const last =
			data.uiState.data.settings &&
			data.uiState.data.settings.last_section;
		if ( ! urlHadSection.current && ids.includes( last ) ) {
			setCurrent( last );
			setUrlSection( last );
		}
	}, [ data.uiState.data, ids ] );

	const dirtyKeys = changedKeys( ctx, draft );
	const dirty = dirtyKeys.length > 0;

	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const guard = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
			return '';
		};
		window.addEventListener( 'beforeunload', guard );
		return () => window.removeEventListener( 'beforeunload', guard );
	}, [ dirty ] );

	const go = useCallback(
		( id ) => {
			setCurrent( id );
			setDraft( {} );
			setErrors( {} );
			setUrlSection( id );
			if ( manage ) {
				store.saveUiState( { settings: { last_section: id } } );
			}
		},
		[ manage, store ]
	);

	const select = ( id ) => {
		if ( id === current ) {
			return;
		}
		if ( dirty ) {
			setPending( id );
			return;
		}
		go( id );
	};

	const save = useCallback( async () => {
		if ( ! dirty || saving ) {
			return;
		}
		setSaving( true );
		setErrors( {} );
		try {
			const out = await saveChanges( ctx, draft, dirtyKeys );
			if ( out.settings ) {
				store.setSlice( 'settings', out.settings );
			}
			if ( out.prefs ) {
				store.setSlice( 'prefs', out.prefs );
			}
			if ( out.voice ) {
				store.fetchVoice();
			}
			if ( out.ui ) {
				store.setSlice( 'uiState', out.ui );
			}
			setDraft( {} );
			store.fetchBudget();
		} catch ( error ) {
			store.noteError( error );
			const key =
				error.key && dirtyKeys.includes( error.key ) ? error.key : '';
			if ( key ) {
				setErrors( { [ key ]: error } );
				window.setTimeout( () => {
					const el =
						document.getElementById( fieldId( key ) ) ||
						document.querySelector(
							`[data-bbai-key="${ key }"] input, [data-bbai-key="${ key }"] textarea, [data-bbai-key="${ key }"] select`
						);
					if ( el ) {
						el.focus();
					}
				}, 0 );
			} else {
				toast( error.message );
			}
		}
		setSaving( false );
	}, [ ctx, draft, dirty, dirtyKeys, saving, store, toast ] );

	// Ctrl/Cmd+S saves the current section.
	useEffect( () => {
		const onKey = ( event ) => {
			if (
				( event.ctrlKey || event.metaKey ) &&
				String( event.key ).toLowerCase() === 's'
			) {
				event.preventDefault();
				save();
			}
		};
		window.addEventListener( 'keydown', onKey );
		return () => window.removeEventListener( 'keydown', onKey );
	}, [ save ] );

	const draftApi = useMemo(
		() => ( {
			value: ( k ) => ( k in draft ? draft[ k ] : baseValue( ctx, k ) ),
			set: ( k, v ) => setDraft( ( d ) => ( { ...d, [ k ]: v } ) ),
			errors,
			ctx,
			store,
		} ),
		[ draft, ctx, errors, store ]
	);

	const shown = sections.filter( ( s ) => matches( s, query ) );
	const statuses = {};
	sections.forEach( ( s ) => {
		try {
			statuses[ s.id ] = s.status ? s.status( ctx ) : '';
		} catch {
			statuses[ s.id ] = '';
		}
	} );
	const section = sections.find( ( s ) => s.id === current ) || sections[ 0 ];
	// The frame renders only after the first load of every resource it and the shell's resume
	// banner read (WP-QA-d1): nothing on screen moves when the data and the banner arrive.
	const loaded = (
		manage
			? [
					'settings',
					'entitlements',
					'budget',
					'connections',
					'voice',
					'discards',
					'prefs',
					'uiState',
					'onboarding',
				]
			: [ 'prefs', 'uiState' ]
	).every( ( k ) => data[ k ].data !== null || !! data[ k ].error );
	const Body = section && section.Component;

	if ( ! loaded ) {
		// No visible placeholder: the resume banner lands above it in the same
		// moment and would move it (layout shift, WP-QA-d1).
		return (
			<div
				className="bbai-settings bbai-settings--loading"
				aria-busy="true"
			>
				<span className="screen-reader-text">
					{ __(
						'Loading…',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</span>
			</div>
		);
	}

	return (
		<div className="bbai-settings">
			{ tours.map( ( def ) => (
				<Tour
					key={ def.id }
					def={ def }
					ready={
						( ! manage ||
							( !! data.settings.data &&
								! data.settings.error ) ) &&
						( def.id === 'settings' ||
							( section &&
								section.id ===
									( def.id === 'connect'
										? 'conn'
										: 'budget' ) ) )
					}
				/>
			) ) }
			<p className="bbai-settings__intro">
				{ __(
					'Manage connections, spending, schedule and rules. Nothing is published without your approval.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<FilterBox value={ query } onChange={ setQuery } />
			<div className="bbai-settings__grid">
				{ shown.length > 0 ? (
					<SidebarNav
						sections={ shown }
						current={ section ? section.id : '' }
						onSelect={ select }
						statuses={ statuses }
						query={ query }
					/>
				) : (
					<p className="bbai-settings__none" role="status">
						{ sprintf(
							/* translators: %s: filter text. */
							__(
								'No settings match "%s".',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							query
						) }
					</p>
				) }
				<div className="bbai-settings__main">
					{ section && (
						<div
							className="bbai-settings__panel"
							role="tabpanel"
							id="bbai-settings-panel"
							aria-labelledby={
								shown.some( ( s ) => s.id === section.id )
									? `bbai-tab-${ section.id }`
									: undefined
							}
							aria-label={
								shown.some( ( s ) => s.id === section.id )
									? undefined
									: section.title
							}
						>
							<h2>{ section.title }</h2>
							{ section.intro && (
								<p className="bbai-settings__section-intro">
									{ section.intro }
								</p>
							) }
							<DraftContext.Provider value={ draftApi }>
								{ Body && loaded && (
									<Body ctx={ ctx } query={ query } />
								) }
								{ ! loaded && <Skeleton lines={ 6 } /> }
							</DraftContext.Provider>
						</div>
					) }
					<SaveBar
						dirty={ dirty }
						saving={ saving }
						onSave={ save }
						onDiscard={ () => {
							setDraft( {} );
							setErrors( {} );
						} }
					/>
				</div>
			</div>
			{ pending && (
				<ConfirmDialog
					title={ __(
						'Leave without saving?',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					confirmLabel={ __(
						'Leave',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					onCancel={ () => setPending( null ) }
					onConfirm={ () => {
						const id = pending;
						setPending( null );
						go( id );
					} }
				>
					<p>
						{ __(
							'Your unsaved changes will be lost.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				</ConfirmDialog>
			) }
		</div>
	);
}
