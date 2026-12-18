/**
 * Loading placeholder with an accessible label.
 */
import { Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function Skeleton( { lines = 3 } ) {
	return (
		<div className="bbai-skeleton" aria-busy="true">
			<Spinner />
			<span className="screen-reader-text">
				{ __(
					'Loading…',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</span>
			{ Array.from( { length: lines }, ( _, i ) => (
				<div
					key={ i }
					className="bbai-skeleton__line"
					aria-hidden="true"
				/>
			) ) }
		</div>
	);
}
