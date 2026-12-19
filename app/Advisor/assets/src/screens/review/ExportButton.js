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
				"The file couldn't be made. Try again.",
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
}

/**
 * Id of the visible privacy note that describes an export button.
 *
 * @param {string} kind Export kind.
 * @return {string} Element id.
 */
export const exportNoteId = ( kind ) => `bbai-export-note-${ kind }`;

/**
 * Visible, muted privacy statement for an export (it must not live in a tooltip).
 *
 * @param {Object}  props           Props.
 * @param {string}  props.kind      Export kind.
 * @param {boolean} props.canManage Whether the user may export.
 * @param {string}  props.className Extra class.
 * @return {Element|null} The note.
 */
export function ExportNote( { kind, canManage, className = '' } ) {
	if ( ! canManage || ! EXPORT_KINDS.includes( kind ) ) {
		return null;
	}
	return (
		<p
			id={ exportNoteId( kind ) }
			className={ `bbai-filters__note bbai-export-note ${ className }` }
		>
			{ __(
				'Downloads a spreadsheet of this list. It has no passwords, keys or article text.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		</p>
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
			aria-describedby={ exportNoteId( kind ) }
			onClick={ run }
		>
			{ __(
				'Export CSV',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		</Button>
	);
}
