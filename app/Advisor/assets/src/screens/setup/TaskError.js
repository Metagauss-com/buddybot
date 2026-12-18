/**
 * Inline task error with Retry (09 4.1 states: other tasks unaffected).
 */
import { Button, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function TaskError( { error, onRetry } ) {
	if ( ! error ) {
		return null;
	}
	return (
		<Notice
			status="error"
			isDismissible={ false }
			className="bbai-task-error"
		>
			<p>{ error.message }</p>
			{ onRetry && (
				<Button variant="secondary" onClick={ onRetry }>
					{ __(
						'Retry',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			) }
		</Notice>
	);
}
