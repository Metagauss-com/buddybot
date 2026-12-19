/**
 * Token ledger (WP-18e): GET /ledger with a group_by switch, a month meter (money "about")
 * and "Download CSV" exports (GET /reports/export, manage only; blob download, never stored).
 */
import { Button, SelectControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { download, saveBlob } from '../../api/client';
import { STORE_NAME } from '../../store';
import { Meter, Skeleton, useToast } from '../../shell';
import { money } from '../setup/util';
import { formatTokens } from '../settings/util';

export const EXPORT_KINDS = [ 'history', 'suggestions', 'outcomes', 'ledger' ];

function exportLabel( kind ) {
	switch ( kind ) {
		case 'history':
			return __(
				'Download history CSV',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'suggestions':
			return __(
				'Download suggestions CSV',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'outcomes':
			return __(
				'Download results CSV',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Download ledger CSV',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

export function ExportButtons() {
	const toast = useToast();
	const [ busy, setBusy ] = useState( '' );
	const run = async ( kind ) => {
		setBusy( kind );
		try {
			const { blob, filename } = await download(
				'/reports/export',
				{ kind, format: 'csv' },
				`buddybot-${ kind }.csv`
			);
			saveBlob( blob, filename );
		} catch ( error ) {
			toast( error.message, { status: 'error' } );
		}
		setBusy( '' );
	};
	return (
		<div className="bbai-export">
			<h3>
				{ __(
					'Export',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h3>
			<div className="bbai-export__buttons">
				{ EXPORT_KINDS.map( ( kind ) => (
					<Button
						key={ kind }
						variant="secondary"
						isBusy={ busy === kind }
						disabled={ !! busy }
						onClick={ () => run( kind ) }
					>
						{ exportLabel( kind ) }
					</Button>
				) ) }
			</div>
		</div>
	);
}

export function MonthMeter( { budget } ) {
	if ( ! budget ) {
		return null;
	}
	const spent = Number( budget.spent_month ) || 0;
	const cap = Number( budget.caps && budget.caps.month_cap_micros ) || 0;
	const label =
		cap > 0
			? sprintf(
					/* translators: 1: money spent, 2: monthly cap. */
					__(
						'This month: about %1$s of %2$s',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					money( spent ),
					money( cap )
				)
			: sprintf(
					/* translators: %s: money spent. */
					__(
						'This month: about %s (no monthly limit set)',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					money( spent )
				);
	return cap > 0 ? (
		<Meter value={ spent } max={ cap } label={ label } />
	) : (
		<p>{ label }</p>
	);
}

function groupLabel( groupBy, key ) {
	if ( groupBy === 'run' ) {
		return Number( key ) > 0
			? sprintf(
					/* translators: %d: run number. */
					__(
						'Run #%d',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					Number( key )
				)
			: __(
					'Outside a run',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				);
	}
	return String( key || '-' );
}

export default function Ledger( { canManage } ) {
	const { fetchLedger, fetchBudget } = useDispatch( STORE_NAME );
	const { ledger, budget } = useSelect(
		( select ) => ( {
			ledger: select( STORE_NAME ).getLedger(),
			budget: select( STORE_NAME ).getBudget(),
		} ),
		[]
	);
	const [ groupBy, setGroupBy ] = useState( 'day' );
	useEffect( () => {
		fetchLedger( groupBy );
	}, [ fetchLedger, groupBy ] );
	useEffect( () => {
		fetchBudget();
	}, [ fetchBudget ] );

	const rows =
		ledger.data && ledger.data.group_by === groupBy
			? ledger.data.rows || []
			: [];
	const colName = {
		day: __( 'Day', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		run: __( 'Run', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		model: __( 'Model', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	}[ groupBy ];

	return (
		<div className="bbai-ledger">
			<p className="description">
				{ __(
					'Every AI request is listed with its tokens and estimated cost.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<MonthMeter budget={ budget.data } />
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __(
					'Group by',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				value={ groupBy }
				options={ [
					{
						value: 'day',
						label: __(
							'Day',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
					{
						value: 'run',
						label: __(
							'Run',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
					{
						value: 'model',
						label: __(
							'Model',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
				] }
				onChange={ setGroupBy }
			/>
			{ ledger.isLoading && ! rows.length && <Skeleton lines={ 3 } /> }
			{ ledger.error && (
				<p className="bbai-error" role="alert">
					{ ledger.error.message }
				</p>
			) }
			{ ! ledger.isLoading && ! ledger.error && ! rows.length && (
				<p className="bbai-empty">
					{ __(
						'No AI requests in the last 30 days.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ rows.length > 0 && (
				<table className="widefat striped bbai-table bbai-table--ledger">
					<thead>
						<tr>
							<th scope="col">{ colName }</th>
							<th scope="col">
								{ __(
									'Requests',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col">
								{ __(
									'Tokens in',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col">
								{ __(
									'Tokens out',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
							<th scope="col">
								{ __(
									'AI bill (estimate)',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( r, i ) => (
							<tr key={ `${ r.group_key }-${ r.unit }-${ i }` }>
								<td data-label={ colName }>
									{ groupLabel( groupBy, r.group_key ) }
								</td>
								<td
									data-label={ __(
										'Requests',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								>
									{ Number( r.calls ) || 0 }
								</td>
								<td
									data-label={ __(
										'Tokens in',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								>
									{ formatTokens( r.tokens_in ) }
								</td>
								<td
									data-label={ __(
										'Tokens out',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								>
									{ formatTokens( r.tokens_out ) }
								</td>
								<td
									data-label={ __(
										'AI bill (estimate)',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								>
									{ r.unit === 'usd_micros'
										? sprintf(
												/* translators: %s: money amount. */
												__(
													'about %s',
													'buddybot-ai-custom-ai-assistant-and-chat-agent'
												),
												money( r.cost_micros )
											)
										: '-' }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ canManage && <ExportButtons /> }
		</div>
	);
}
