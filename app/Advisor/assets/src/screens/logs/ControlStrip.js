/**
 * Logs control strip (SRS 09 4.5, WP-18e): diagnostic bundle (bbai_secrets only), debug
 * logging with auto-off and a countdown from the server's until_gmt (UIX-070), the
 * "Secrets are hidden" indicator and the retention prune (UIX-073: logs only).
 */
import {
	Button,
	Icon,
	Popover,
	SelectControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import {
	del,
	download,
	getWithHeaders,
	post,
	saveBlob,
} from '../../api/client';
import { ConfirmDialog, useToast } from '../../shell';
import { durationText, secondsLeft } from './util';

/**
 * Debug toggle + auto-off select + countdown.
 *
 * @param {Object}   props
 * @param {Function} props.onChange Called after the window changes.
 * @return {Element} Control.
 */
export function DebugControl( { onChange = () => {} } ) {
	const toast = useToast();
	const [ duration, setDuration ] = useState( '1h' );
	const [ untilGmt, setUntilGmt ] = useState( '' );
	const [ left, setLeft ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	const was = useRef( false );

	useEffect( () => {
		if ( ! untilGmt ) {
			setLeft( 0 );
			return undefined;
		}
		const tick = () => {
			const s = secondsLeft( untilGmt );
			setLeft( s );
			if ( s <= 0 && was.current ) {
				was.current = false;
				setUntilGmt( '' );
				const msg = __(
					'Debug logging switched off automatically.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				);
				speak( msg, 'polite' );
				toast( msg );
				onChange();
			}
		};
		tick();
		const id = window.setInterval( tick, 1000 );
		return () => window.clearInterval( id );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ untilGmt ] );

	const send = async ( value ) => {
		setBusy( true );
		try {
			const out = await post( '/logs/debug', { duration: value } );
			const until = ( out && out.until_gmt ) || '';
			was.current = !! until;
			setUntilGmt( until );
			onChange();
		} catch ( error ) {
			toast( error.message, { status: 'error' } );
		}
		setBusy( false );
	};

	const on = left > 0;
	return (
		<div className="bbai-strip__debug bbai-inline-controls">
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __(
					'Debug logging',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={
					<span className="screen-reader-text">
						{ __(
							'Records extra detail to help find a problem. It switches itself off.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</span>
				}
				checked={ on }
				disabled={ busy }
				onChange={ ( v ) => send( v ? duration : 'off' ) }
			/>
			<span className="bbai-strip__muted" aria-hidden="true">
				{ __(
					'Switch off after',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</span>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				hideLabelFromVision
				label={ __(
					'Switch off after',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				value={ duration }
				disabled={ busy }
				options={ [
					{
						value: '15m',
						label: __(
							'15 minutes',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
					{
						value: '1h',
						label: __(
							'1 hour',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
					{
						value: '24h',
						label: __(
							'24 hours',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
				] }
				onChange={ ( v ) => {
					setDuration( v );
					if ( on ) {
						send( v );
					}
				} }
			/>
			<span className="bbai-strip__countdown" aria-live="off">
				{ on
					? sprintf(
							/* translators: %s: time left, such as "14 min". */
							__(
								'Switches off in %s',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							durationText( left )
						)
					: '' }
			</span>
		</div>
	);
}

/**
 * Bundle download with "what is included" popover. Body goes to a Blob only.
 *
 * @return {Element} Control.
 */
export function BundleControl() {
	const toast = useToast();
	const [ busy, setBusy ] = useState( false );
	const [ info, setInfo ] = useState( false );
	const fetchBundle = async () => {
		setBusy( true );
		try {
			const { blob, filename } = await download(
				'/diagnostics/bundle',
				{},
				'buddybot-diagnostics.json'
			);
			saveBlob( blob, filename );
			toast(
				__(
					'Diagnostic bundle downloaded. Secrets were removed.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				{ status: 'success' }
			);
		} catch ( error ) {
			toast( error.message, { status: 'error' } );
		}
		setBusy( false );
	};
	return (
		<div className="bbai-strip__bundle" data-bbai-tour="bundle-btn">
			<Button
				variant="primary"
				isBusy={ busy }
				disabled={ busy }
				onClick={ fetchBundle }
			>
				{ __(
					'Download diagnostic bundle',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			<Button
				variant="tertiary"
				icon="info-outline"
				label={ __(
					'What is in the bundle',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				aria-expanded={ info }
				onClick={ () => setInfo( ! info ) }
			/>
			<p className="bbai-strip__bundle-note">
				{ __(
					'It never includes API keys, tokens, post text or visitor data.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			{ info && (
				<Popover
					placement="bottom-start"
					onClose={ () => setInfo( false ) }
					className="bbai-strip__popover"
				>
					<div className="bbai-strip__popover-body">
						<h3>
							{ __(
								'What is in the bundle',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</h3>
						<p>
							{ __(
								'Recent log entries, plugin and WordPress versions, the status of each connection, settings with secrets removed, and table sizes.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</p>
					</div>
				</Popover>
			) }
		</div>
	);
}

/**
 * Cut-off "Y-m-d H:i:s" (UTC) for an older-than-days prune.
 *
 * @param {number} days Days.
 * @param {number} now  Now in ms.
 * @return {string} GMT text.
 */
export function cutoffGmt( days, now = Date.now() ) {
	return new Date( now - days * 86400000 )
		.toISOString()
		.slice( 0, 19 )
		.replace( 'T', ' ' );
}

/**
 * Retention select + "Delete older entries now" with confirm. Only DELETE /logs is called
 * (UIX-073: run history and the ledger are kept).
 *
 * @param {Object}   props
 * @param {Function} props.onDeleted After a prune.
 * @return {Element} Control.
 */
export function RetentionControl( { onDeleted = () => {} } ) {
	const toast = useToast();
	const [ days, setDays ] = useState( '30' );
	const [ count, setCount ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ panel, setPanel ] = useState( false );

	const ask = async () => {
		setBusy( true );
		try {
			const { header } = await getWithHeaders( '/logs', {
				to: cutoffGmt( Number( days ) ),
				per_page: 1,
			} );
			const n = Number( header( 'X-WP-Total' ) ) || 0;
			if ( n === 0 ) {
				toast(
					__(
						'Nothing to delete.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				);
			} else {
				setCount( n );
			}
		} catch ( error ) {
			toast( error.message, { status: 'error' } );
		}
		setBusy( false );
	};

	const prune = async () => {
		setBusy( true );
		try {
			const out = await del( '/logs', {
				older_than_days: Number( days ),
				confirm: true,
			} );
			const n = Number( out && out.deleted ) || 0;
			toast(
				sprintf(
					/* translators: %d: number of deleted log entries. */
					__(
						'Deleted %d old entries.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					n
				),
				{ status: 'success' }
			);
			onDeleted();
		} catch ( error ) {
			toast( error.message, { status: 'error' } );
		}
		setBusy( false );
		setCount( null );
		setPanel( false );
	};

	return (
		<div className="bbai-strip__retention">
			<Button
				variant="secondary"
				aria-expanded={ panel }
				onClick={ () => setPanel( ! panel ) }
			>
				{ __(
					'Delete old entries',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			{ panel && (
				<Popover
					placement="bottom-end"
					onClose={ () => setPanel( false ) }
					className="bbai-strip__popover"
				>
					<div className="bbai-strip__popover-body bbai-strip__prune">
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Keep logs for',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
							value={ days }
							options={ [
								{
									value: '7',
									label: __(
										'7 days',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
								{
									value: '30',
									label: __(
										'30 days',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
								{
									value: '90',
									label: __(
										'90 days',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
								},
							] }
							onChange={ setDays }
						/>
						<Button
							variant="secondary"
							isDestructive
							isBusy={ busy && count === null }
							disabled={ busy }
							onClick={ ask }
						>
							{ __(
								'Delete older entries now',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</Button>
					</div>
				</Popover>
			) }
			{ count !== null && (
				<ConfirmDialog
					title={ __(
						'Delete old log entries?',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					confirmLabel={ __(
						'Delete entries',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					isDestructive
					isBusy={ busy }
					onConfirm={ prune }
					onCancel={ () => setCount( null ) }
				>
					<p>
						{ sprintf(
							/* translators: 1: number of entries, 2: number of days. */
							__(
								'This permanently deletes %1$d entries older than %2$d days. Run history and the token ledger are kept.',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							count,
							Number( days )
						) }
					</p>
				</ConfirmDialog>
			) }
		</div>
	);
}

export default function ControlStrip( { onChange } ) {
	return (
		<div className="bbai-strip">
			<DebugControl onChange={ onChange } />
			<div className="bbai-strip__end">
				<span
					className="bbai-strip__redact"
					title={ __(
						'Keys, tokens and email addresses are masked before anything is saved.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				>
					<Icon icon="lock" size={ 16 } />
					<span>
						{ __(
							'Secrets are hidden',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</span>
				</span>
				<RetentionControl onDeleted={ onChange } />
			</div>
		</div>
	);
}
