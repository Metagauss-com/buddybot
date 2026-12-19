/**
 * Task 2: Connect Google (UIX-034). Radio cards in order Site Kit, Sign in with Google (only when
 * the connections payload lists the method), Service account (JSON never echoed), Upload CSV.
 * Property select after a passing test. Failures show the server's catalogue message.
 */
import { useEffect, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button, SelectControl, TextareaControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../../store';
import { post, request } from '../../../api/client';
import TaskError from '../TaskError';

const SIGNIN_METHOD = 'oauth';

function methods( google ) {
	const listed = ( google || [] ).map( ( g ) => g.method );
	const out = [
		{
			id: 'sitekit',
			name: __(
				'Site Kit by Google',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			desc: __(
				'Uses the connection you already have. Recommended.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
	];
	if ( listed.includes( SIGNIN_METHOD ) ) {
		out.push( {
			id: SIGNIN_METHOD,
			name: __(
				'Sign in with Google',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			desc: __(
				'One click and read-only. Works without Site Kit.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		} );
	}
	out.push(
		{
			id: 'service_account',
			name: __(
				'Service account',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			desc: __(
				'For agencies and locked-down Google accounts. A service account is a separate login you create in Google Cloud.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			id: 'csv',
			name: __(
				'Upload CSV exports',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			desc: __(
				'No live link. To refresh, upload the files again.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		}
	);
	return out;
}

function failMessage( result ) {
	const check = ( result && result.checks && result.checks[ 0 ] ) || {};
	return {
		message:
			check.message ||
			__(
				"Google didn't accept this connection. Check the steps above, then try again.",
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
	};
}

function Properties( { method, properties, onDone } ) {
	const gsc = properties.filter( ( p ) => p.family !== 'ga4' );
	const ga4 = properties.filter( ( p ) => p.family === 'ga4' );
	const [ g, setG ] = useState( gsc[ 0 ] ? String( gsc[ 0 ].id ) : '' );
	const [ a, setA ] = useState( ga4[ 0 ] ? String( ga4[ 0 ].id ) : '' );
	const [ error, setError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const save = async () => {
		setSaving( true );
		setError( null );
		try {
			const body = { method };
			if ( g ) {
				body.gsc_property = g;
			}
			if ( a ) {
				body.ga4_property_id = a;
			}
			await post( '/connections/google/property', body );
			await onDone();
		} catch ( e ) {
			setError( e );
		}
		setSaving( false );
	};
	const opt = ( p ) => ( {
		value: String( p.id ),
		label: String( p.label || p.id ),
	} );
	return (
		<div className="bbai-properties">
			{ gsc.length > 0 && (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __(
						'Search Console property',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ g }
					options={ gsc.map( opt ) }
					onChange={ setG }
				/>
			) }
			{ ga4.length > 0 && (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __(
						'Google Analytics 4 property',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					value={ a }
					options={ ga4.map( opt ) }
					onChange={ setA }
				/>
			) }
			<TaskError error={ error } onRetry={ save } />
			<div className="bbai-actions">
				<Button
					variant="primary"
					onClick={ save }
					disabled={ saving }
					isBusy={ saving }
				>
					{ __(
						'Save and continue',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
		</div>
	);
}

function SiteKit( { adminUrl, onTested } ) {
	const [ detect, setDetect ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const run = async () => {
		setError( null );
		try {
			const res = await post( '/connections/google/detect', {} );
			setDetect( ( res && res.site_kit ) || {} );
		} catch ( e ) {
			setError( e );
		}
	};
	useEffect( () => {
		run();
	}, [] );
	const use = async () => {
		setBusy( true );
		setError( null );
		try {
			const res = await post( '/connections/google/test', {
				method: 'sitekit',
			} );
			if ( res && res.ok ) {
				onTested( res.properties || [] );
			} else {
				setError( failMessage( res ) );
			}
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};
	if ( ! detect && ! error ) {
		return null;
	}
	const installed = detect && detect.installed;
	return (
		<div>
			<p>
				<strong>
					{ installed
						? __(
								'Detected',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							)
						: __(
								'Not installed',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
				</strong>
			</p>
			{ ! installed && detect && (
				<p>
					<a
						className="button"
						href={
							( adminUrl || '' ) +
							'plugin-install.php?s=site-kit&tab=search&type=term'
						}
					>
						{ __(
							'Install and set up Site Kit',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</a>{ ' ' }
					{ __(
						"If you can't install plugins, ask an administrator to install Site Kit by Google.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			<TaskError error={ error } onRetry={ installed ? use : run } />
			{ installed && (
				<Button
					variant="secondary"
					onClick={ use }
					disabled={ busy }
					isBusy={ busy }
				>
					{ __(
						'Use this connection',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			) }
		</div>
	);
}

function ServiceAccount( { onTested } ) {
	const [ json, setJson ] = useState( '' );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const verify = async () => {
		setBusy( true );
		setError( null );
		const body = { json };
		setJson( '' );
		try {
			await post( '/connections/google/service-account', body );
			const res = await post( '/connections/google/test', {
				method: 'service_account',
			} );
			if ( res && res.ok ) {
				onTested( res.properties || [] );
			} else {
				setError( failMessage( res ) );
			}
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};
	return (
		<div>
			<ol>
				<li>
					{ __(
						'Create a service account in Google Cloud and download its JSON key.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</li>
				<li>
					{ __(
						'Add its email address as a Viewer in Search Console and in Google Analytics 4.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</li>
				<li>
					{ __(
						'Paste the key below.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</li>
			</ol>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __(
					'Service account JSON key',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'Stored encrypted on your server. Never shown again.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				value={ json }
				onChange={ setJson }
				autoComplete="off"
				spellCheck={ false }
			/>
			<TaskError error={ error } />
			<div className="bbai-actions">
				<Button
					variant="secondary"
					onClick={ verify }
					disabled={ busy || ! json.trim() }
					isBusy={ busy }
				>
					{ __(
						'Verify key',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
		</div>
	);
}

function Csv( { onDone } ) {
	const [ file, setFile ] = useState( null );
	const [ preview, setPreview ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const upload = async () => {
		setBusy( true );
		setError( null );
		try {
			const body = new window.FormData();
			body.append( 'file', file );
			body.append( 'mode', 'preview' );
			setPreview(
				await request( '/connections/google/csv', {
					method: 'POST',
					body,
				} )
			);
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};
	const commit = async () => {
		setBusy( true );
		setError( null );
		try {
			await post( '/connections/google/csv', { mode: 'commit' } );
			await onDone();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};
	return (
		<div>
			<p>
				{ __(
					"With CSV files, suggestions don't update on their own.",
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<label htmlFor="bbai-csv-file">
				{ __(
					'Search Console CSV',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</label>{ ' ' }
			<input
				id="bbai-csv-file"
				type="file"
				accept=".csv,text/csv"
				aria-describedby="bbai-csv-help"
				onChange={ ( e ) =>
					setFile( e.target.files ? e.target.files[ 0 ] : null )
				}
			/>
			<p id="bbai-csv-help" className="description">
				{ __(
					'In Search Console, open Performance, then Export. Files can be up to 10 MB.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			{ preview && (
				<p>
					{ sprintf(
						/* translators: %d: number of rows found in the uploaded file. */
						__(
							'File read. Rows found: %d',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						Number( preview.rows ) || 0
					) }
				</p>
			) }
			<TaskError error={ error } />
			<div className="bbai-actions">
				{ ! preview ? (
					<Button
						variant="secondary"
						onClick={ upload }
						disabled={ busy || ! file }
						isBusy={ busy }
					>
						{ __(
							'Upload',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				) : (
					<Button
						variant="primary"
						onClick={ commit }
						disabled={ busy }
						isBusy={ busy }
					>
						{ __(
							'Save and continue',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				) }
			</div>
		</div>
	);
}

export default function TaskGoogle( { onSaved } ) {
	const connections = useSelect(
		( select ) => select( STORE_NAME ).getConnections(),
		[]
	);
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	const { fetchConnections } = useDispatch( STORE_NAME );
	const [ method, setMethod ] = useState( 'sitekit' );
	const [ properties, setProperties ] = useState( null );
	useEffect( () => {
		fetchConnections();
	}, [ fetchConnections ] );

	const done = async () => {
		await fetchConnections();
		await onSaved();
	};
	const list = methods( connections.data ? connections.data.google : [] );
	const pick = ( id ) => {
		setMethod( id );
		setProperties( null );
	};

	return (
		<div className="bbai-task-body">
			<p>
				{ __(
					'Choose how BuddyBot reads your Search Console and Google Analytics 4 data. It only needs read-only access.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<fieldset className="bbai-cards" data-bbai-tour="conn-method">
				<legend className="screen-reader-text">
					{ __(
						'Google connection method',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</legend>
				{ list.map( ( m ) => (
					<label
						key={ m.id }
						htmlFor={ `bbai-g-${ m.id }` }
						className={ `bbai-card${
							method === m.id ? ' is-selected' : ''
						}` }
					>
						<input
							id={ `bbai-g-${ m.id }` }
							type="radio"
							name="bbai-google-method"
							value={ m.id }
							checked={ method === m.id }
							onChange={ () => pick( m.id ) }
						/>{ ' ' }
						<strong>{ m.name }</strong>
						<span className="bbai-card__desc">{ m.desc }</span>
					</label>
				) ) }
			</fieldset>
			{ properties ? (
				<Properties
					method={ method }
					properties={ properties }
					onDone={ done }
				/>
			) : (
				<>
					{ method === 'sitekit' && (
						<SiteKit
							adminUrl={ boot.adminUrl }
							onTested={ setProperties }
						/>
					) }
					{ method === 'service_account' && (
						<ServiceAccount onTested={ setProperties } />
					) }
					{ method === 'csv' && <Csv onDone={ done } /> }
				</>
			) }
		</div>
	);
}
