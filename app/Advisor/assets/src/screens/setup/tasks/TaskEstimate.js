/**
 * Task 6: First-run estimate (UIX-036). POST /estimate (no AI call, no run row) marks the task
 * done server-side. Shows posts scanned and the AI bill per quality level as a range tagged
 * "Estimate" (UIX-007) plus the "most it could cost" figure (1.5x expected, D-025). Table at
 * wide widths, definition list at 782px and below.
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../../store';
import TaskError from '../TaskError';
import { money } from '../util';

const ORDER = [ 'economy', 'balanced', 'premium' ];

function levelName( q ) {
	switch ( q ) {
		case 'economy':
			return __(
				'Lowest cost',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'premium':
			return __(
				'Best quality',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Balanced',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

export function range( level ) {
	return sprintf(
		/* translators: 1: low amount, 2: high amount. */
		__(
			'about %1$s to %2$s',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		money( level.low_micros ),
		money( Math.max( level.expected_micros, level.low_micros ) )
	);
}

export function most( level ) {
	return sprintf(
		/* translators: %s: amount of money. */
		__(
			'The most your AI provider could charge is %s.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		money( Math.round( ( Number( level.expected_micros ) || 0 ) * 1.5 ) )
	);
}

export default function TaskEstimate( { onSaved } ) {
	const estimate = useSelect(
		( select ) => select( STORE_NAME ).getEstimate(),
		[]
	);
	const { fetchEstimate } = useDispatch( STORE_NAME );

	const run = async () => {
		const data = await fetchEstimate();
		if ( data ) {
			await onSaved();
		}
	};

	const data = estimate.data;
	const levels = ORDER.filter(
		( q ) => data && data.levels && data.levels[ q ]
	);
	const tag = __(
		'Estimate',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	);

	return (
		<div className="bbai-task-body">
			<p>
				{ __(
					'The estimate counts the posts BuddyBot would analyse and works out your AI bill. It makes no AI calls and changes nothing on your site.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<TaskError error={ estimate.error } onRetry={ run } />
			<div className="bbai-actions">
				<Button
					variant={ data ? 'secondary' : 'primary' }
					onClick={ run }
					disabled={ estimate.isLoading }
					isBusy={ estimate.isLoading }
				>
					{ __(
						'Run estimate',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
			{ data && (
				<>
					<p>
						{ sprintf(
							/* translators: %d: number of posts. */
							__(
								'Posts counted: %d',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							Number( data.posts ) || 0
						) }
					</p>
					<table className="widefat striped bbai-estimate-table">
						<caption className="screen-reader-text">
							{ __(
								'Estimated AI bill for the first run, paid to your provider',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</caption>
						<thead>
							<tr>
								<th scope="col">
									{ __(
										'Quality level',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</th>
								<th scope="col">
									{ __(
										'Estimated AI bill for the first run, paid to your provider',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</th>
								<th scope="col">
									{ __(
										'Highest it could be',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ levels.map( ( q ) => (
								<tr key={ q }>
									<th scope="row">{ levelName( q ) }</th>
									<td>
										<span className="bbai-tag">
											{ tag }
										</span>{ ' ' }
										{ range( data.levels[ q ] ) }
									</td>
									<td>{ most( data.levels[ q ] ) }</td>
								</tr>
							) ) }
						</tbody>
					</table>
					<dl className="bbai-estimate-list">
						{ levels.map( ( q ) => (
							<div key={ q }>
								<dt>{ levelName( q ) }</dt>
								<dd>
									{ tag }: { range( data.levels[ q ] ) }.{ ' ' }
									{ most( data.levels[ q ] ) }
								</dd>
							</div>
						) ) }
					</dl>
				</>
			) }
		</div>
	);
}
