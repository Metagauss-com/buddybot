/**
 * Health (WP-18e): checklist from GET /diagnostics/health (status word + icon, one-line
 * explanation, "Fix this" deep link to the matching Settings section, "Check again" =
 * force=1), repair buttons with confirm, "Could not check" rows with Retry.
 */
import { Button } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { post } from '../../api/client';
import { STORE_NAME } from '../../store';
import { ConfirmDialog, Skeleton, StatusBadge, useToast } from '../../shell';
import {
	FIX_SECTIONS,
	REPAIRS,
	adminPage,
	checkName,
	healthStatus,
	repairText,
} from './util';

export default function Health( { adminUrl } ) {
	const { fetchHealth, fetchHealthForced } = useDispatch( STORE_NAME );
	const health = useSelect(
		( select ) => select( STORE_NAME ).getHealth(),
		[]
	);
	const toast = useToast();
	const [ confirm, setConfirm ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		fetchHealth();
	}, [ fetchHealth ] );

	const rows = Array.isArray( health.data ) ? health.data : [];
	const repair = async () => {
		setBusy( true );
		try {
			await post( '/diagnostics/repair', {
				action: confirm.action,
				confirm: true,
			} );
			toast(
				__(
					'Done. The check was run again.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				{
					status: 'success',
				}
			);
			fetchHealthForced();
		} catch ( error ) {
			toast( error.message, { status: 'error' } );
		}
		setBusy( false );
		setConfirm( null );
	};

	return (
		<div className="bbai-health">
			<div className="bbai-health__head">
				<h2>
					{ __(
						'Health checks',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</h2>
				<Button
					variant="secondary"
					isBusy={ health.isLoading }
					disabled={ health.isLoading }
					onClick={ () => fetchHealthForced() }
				>
					{ __(
						'Check again',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
			{ health.isLoading && ! rows.length && <Skeleton lines={ 4 } /> }
			{ health.error && (
				<ul className="bbai-health__list">
					<li className="bbai-health__row">
						<StatusBadge
							status="warn"
							label={ __(
								'Could not check',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						/>
						<span>{ health.error.message }</span>
						<Button
							variant="secondary"
							onClick={ () => fetchHealthForced() }
						>
							{ __(
								'Retry',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</Button>
					</li>
				</ul>
			) }
			{ rows.length > 0 && (
				<ul className="bbai-health__list">
					{ rows.map( ( row ) => {
						const st = healthStatus( row );
						const bad =
							row.status === 'warn' || row.status === 'fail';
						const section = FIX_SECTIONS[ row.id ];
						const repairs = bad ? REPAIRS[ row.id ] || [] : [];
						return (
							<li key={ row.id } className="bbai-health__row">
								<StatusBadge
									status={ st.badge }
									label={ st.label }
								/>
								<div className="bbai-health__text">
									<strong>{ checkName( row.id ) }</strong>
									{ row.message && <p>{ row.message }</p> }
									{ bad && row.fix && (
										<p className="description">
											{ row.fix }
										</p>
									) }
								</div>
								<div className="bbai-health__actions">
									{ st.unknown && (
										<Button
											variant="secondary"
											onClick={ () =>
												fetchHealthForced()
											}
										>
											{ __(
												'Retry',
												'buddybot-ai-custom-ai-assistant-and-chat-agent'
											) }
										</Button>
									) }
									{ bad && section && (
										<a
											className="components-button is-secondary"
											href={ adminPage( adminUrl, {
												page: 'bbai-settings',
												section,
											} ) }
										>
											{ __(
												'Fix this',
												'buddybot-ai-custom-ai-assistant-and-chat-agent'
											) }
										</a>
									) }
									{ repairs.map( ( action ) => (
										<Button
											key={ action }
											variant="secondary"
											onClick={ () =>
												setConfirm( { action } )
											}
										>
											{ repairText( action ).button }
										</Button>
									) ) }
								</div>
							</li>
						);
					} ) }
				</ul>
			) }
			{ confirm && (
				<ConfirmDialog
					title={ repairText( confirm.action ).title }
					confirmLabel={ repairText( confirm.action ).button }
					isBusy={ busy }
					onConfirm={ repair }
					onCancel={ () => setConfirm( null ) }
				>
					<p>{ repairText( confirm.action ).body }</p>
				</ConfirmDialog>
			) }
		</div>
	);
}
