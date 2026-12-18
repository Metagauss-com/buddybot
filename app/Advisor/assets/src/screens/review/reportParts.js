/**
 * Parts shared by the Results and History views (WP-19d): date range, pager, missing value.
 */
import { Button, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

export { setArgs } from './util';

export function NoData() {
	return (
		<>
			<span aria-hidden="true">-</span>
			<span className="screen-reader-text">
				{ __(
					'no data',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</span>
		</>
	);
}

export function DateRange( { from, to, onChange } ) {
	return (
		<>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="date"
				label={ __(
					'From',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				value={ from }
				max={ to || undefined }
				onChange={ ( v ) => onChange( { from: v || '' } ) }
			/>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="date"
				label={ __(
					'To',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				value={ to }
				min={ from || undefined }
				onChange={ ( v ) => onChange( { to: v || '' } ) }
			/>
		</>
	);
}

export function Pager( { total, page, perPage, onPage, label } ) {
	if ( ! total ) {
		return null;
	}
	const pages = Math.max( 1, Math.ceil( total / perPage ) );
	return (
		<div className="bbai-pager">
			<span>{ label( total ) }</span>
			<Button
				variant="tertiary"
				disabled={ page <= 1 }
				onClick={ () => onPage( page - 1 ) }
			>
				{ __(
					'Previous page',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			<span>
				{ sprintf(
					/* translators: 1: page, 2: pages. */
					__(
						'Page %1$d of %2$d',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					page,
					pages
				) }
			</span>
			<Button
				variant="tertiary"
				disabled={ page >= pages }
				onClick={ () => onPage( page + 1 ) }
			>
				{ __(
					'Next page',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
		</div>
	);
}
