/**
 * "Your emails" outside the settings screen (WP-18d): users with bbai_review but not
 * bbai_manage cannot open Settings, so the Overview Notifications tab hosts their email
 * preferences with its own Save button (PUT /notifications/prefs, changed keys only).
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { DraftContext } from './fields';
import { YourEmails } from './sections/Notifications';
import { baseValue, changedKeys, saveChanges } from './util';

export default function MyEmails() {
	const prefs = useSelect(
		( select ) => select( STORE_NAME ).getPrefs(),
		[]
	);
	const store = useDispatch( STORE_NAME );
	const [ draft, setDraft ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ state, setState ] = useState( '' );

	useEffect( () => {
		store.fetchPrefs();
	}, [ store ] );

	const ctx = useMemo( () => ( { prefs: prefs.data || {} } ), [ prefs ] );
	const api = useMemo(
		() => ( {
			value: ( k ) => ( k in draft ? draft[ k ] : baseValue( ctx, k ) ),
			set: ( k, v ) => {
				setState( '' );
				setDraft( ( d ) => ( { ...d, [ k ]: v } ) );
			},
			errors,
			ctx,
			store,
		} ),
		[ draft, ctx, errors, store ]
	);

	if ( ! prefs.data ) {
		return null;
	}
	const keys = changedKeys( ctx, draft );

	const save = async () => {
		setState( 'saving' );
		setErrors( {} );
		try {
			const out = await saveChanges( ctx, draft, keys );
			if ( out.prefs ) {
				store.setSlice( 'prefs', out.prefs );
			}
			setDraft( {} );
			setState( 'saved' );
		} catch ( e ) {
			store.noteError( e );
			setErrors( e.key ? { [ e.key ]: e } : {} );
			setState( '' );
		}
	};

	return (
		<section className="bbai-card bbai-my-emails">
			<DraftContext.Provider value={ api }>
				<YourEmails
					prefs={ {
						...ctx.prefs,
						digest: api.value( 'prefs.digest' ),
					} }
					manage={ false }
				/>
			</DraftContext.Provider>
			<Button
				variant="secondary"
				onClick={ save }
				disabled={ ! keys.length || state === 'saving' }
				isBusy={ state === 'saving' }
			>
				{ __(
					'Save email settings',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			<p role="status">
				{ state === 'saved' &&
					__(
						'All changes saved',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
			</p>
		</section>
	);
}
