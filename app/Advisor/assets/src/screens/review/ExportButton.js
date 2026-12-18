/**
 * "Export CSV" (WP-19d, UIX-122): GET /reports/export (manage only, 6 an hour). The body goes
 * response -> Blob -> saved file and never enters the store (18e pattern).
 */
import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { download, saveBlob } from '../../api/client';
import { useToast } from '../../shell/Toasts';

export const EXPORT_KINDS = [ 'outcomes', 'history', 'suggestions' ];

/**
 * Query for the export route; empty dates are left out.
 *
 * @param {string} kind Kind.
 * @param {string} from Y-m-d or ''.
 * @param {string} to   Y-m-d or ''.
 * @return {Object} Query.
 */
export function exportQuery( kind, from, to ) {
	const q = { kind, format: 'csv' };
	if ( from ) {
		q.from = from;
	}
	if ( to ) {
		q.to = to;
	}
	return q;
}

/**
 * Error text for a failed export.
 *
 * @param {Object} error Normalised error.
 * @return {string} Text.
 */
export function exportError( error ) {
	const status = error && error.data ? Number( error.data.status ) : 0;
	if ( status === 429 || ( error && error.code === 'bbai_rate_limited' ) ) {
		return __(
			'You can export 6 files an hour. Try again later.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return error && error.message
		? error.message
		: __(
				'The file could not be made. Try again.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
}

export default function ExportButton( {
	kind,
	from = '',
	to = '',
	canManage,
} ) {
	const toast = useToast();
	const [ busy, setBusy ] = useState( false );
	if ( ! canManage || ! EXPORT_KINDS.includes( kind ) ) {
		return null;
	}
	const help = __(
		'Downloads a spreadsheet file of this list. It contains no passwords, keys or article text.',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);
	const run = async () => {
		setBusy( true );
		try {
			const { blob, filename } = await download(
				'/reports/export',
				exportQuery( kind, from, to ),
				`buddybot-${ kind }.csv`
			);
			saveBlob( blob, filename );
		} catch ( error ) {
			toast( exportError( error ), { status: 'error' } );
		}
		setBusy( false );
	};
	return (
		<Button
			variant="secondary"
			className="bbai-export-button"
			isBusy={ busy }
			disabled={ busy }
			accessibleWhenDisabled
			describedBy={ help }
			title={ help }
			onClick={ run }
		>
			{ __(
				'Export CSV',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		</Button>
	);
}
