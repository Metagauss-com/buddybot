/**
 * Log entry drawer (WP-18e): "What happened", "What you can do" (catalogue text from
 * GET /logs/{id}; unknown code -> fallback), collapsed "Technical details" with Copy,
 * Previous/Next. Focus trap, Esc and focus return come from the shell Drawer. The entry is
 * kept in component state only.
 */
import { Button } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { get } from '../../api/client';
import { Drawer, Skeleton, useToast } from '../../shell';
import Level from './Level';
import { timeText } from './util';

export function technicalText( entry ) {
	return JSON.stringify(
		{
			id: entry.id,
			time: entry.time,
			level: entry.level,
			channel: entry.channel,
			code: entry.code,
			run_id: entry.run_id,
			message: entry.message,
			context: entry.context,
		},
		null,
		2
	);
}

export default function EntryDrawer( {
	id,
	returnTo,
	onClose,
	onPrev,
	onNext,
} ) {
	const toast = useToast();
	const [ entry, setEntry ] = useState( null );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let live = true;
		setEntry( null );
		setError( null );
		if ( ! id ) {
			return undefined;
		}
		get( `/logs/${ Number( id ) }` ).then(
			( out ) => live && setEntry( out ),
			( e ) => live && setError( e )
		);
		return () => {
			live = false;
		};
	}, [ id ] );

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText(
				technicalText( entry )
			);
			toast(
				__(
					'Copied.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				)
			);
		} catch {
			toast(
				__(
					"Couldn't copy. Select the text and copy it yourself.",
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				{
					status: 'error',
				}
			);
		}
	};

	return (
		<Drawer
			isOpen={ !! id }
			onClose={ onClose }
			labelId="bbai-entry-title"
			returnTo={ returnTo }
		>
			<div className="bbai-drawer__head">
				<h2 id="bbai-entry-title">
					{ __(
						'Log entry',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</h2>
				<Button variant="tertiary" onClick={ onClose }>
					{ __(
						'Close',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
			<div className="bbai-drawer__body">
				{ ! entry && ! error && <Skeleton lines={ 3 } /> }
				{ error && (
					<p className="bbai-error" role="alert">
						{ error.message }
					</p>
				) }
				{ entry && (
					<>
						<p className="bbai-entry__meta">
							<Level level={ entry.level } />{ ' ' }
							<span>{ timeText( entry.time ) }</span>
						</p>
						<h3>
							{ __(
								'What happened',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</h3>
						<p>
							{ entry.admin_message ||
								__(
									"There's no plain explanation for this entry yet. Technical details are below.",
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
						</p>
						{ entry.fix_action && (
							<>
								<h3>
									{ __(
										'What you can do',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</h3>
								<p>{ entry.fix_action }</p>
							</>
						) }
						<details className="bbai-entry__tech">
							<summary>
								{ __(
									'Technical details',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</summary>
							<pre>
								<code>{ technicalText( entry ) }</code>
							</pre>
							<Button variant="secondary" onClick={ copy }>
								{ __(
									'Copy',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</Button>
						</details>
					</>
				) }
			</div>
			<div className="bbai-drawer__foot">
				<Button
					variant="secondary"
					disabled={ ! onPrev }
					onClick={ onPrev || undefined }
				>
					{ __(
						'Previous',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
				<Button
					variant="secondary"
					disabled={ ! onNext }
					onClick={ onNext || undefined }
				>
					{ __(
						'Next',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
		</Drawer>
	);
}
