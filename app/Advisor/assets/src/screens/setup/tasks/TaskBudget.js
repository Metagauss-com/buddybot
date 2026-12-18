/**
 * Task 5: Set a budget. Monthly cap suggested at 1.4 x the first-run estimate rounded up (floor
 * $5), saved with POST /onboarding/budget `month_cap_micros` (the route validates and writes
 * `budget.month_cap_micros` through the settings schema itself; A-18b-6). Money is shown as
 * "about" values (UIX-063).
 */
import { useEffect, useState } from '@wordpress/element';
import { Button, Spinner, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { get, post } from '../../../api/client';
import TaskError from '../TaskError';
import { money, suggestCap } from '../util';

export default function TaskBudget( { onSaved } ) {
	const [ value, setValue ] = useState( null );
	const [ expected, setExpected ] = useState( 0 );
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const load = async () => {
		setError( null );
		try {
			const [ budget, dry ] = await Promise.all( [
				get( '/budget' ),
				post( '/runs', { mode: 'dry_run', quality: 'balanced' } ),
			] );
			const level = ( dry && dry.levels && dry.levels.balanced ) || {};
			const exp = Number( level.expected_micros ) || 0;
			const cap =
				Number(
					budget && budget.caps && budget.caps.month_cap_micros
				) || 0;
			setExpected( exp );
			setValue(
				String( ( cap > 0 ? cap : suggestCap( exp ) ) / 1000000 )
			);
		} catch ( e ) {
			setError( e );
			setValue( String( suggestCap( 0 ) / 1000000 ) );
		}
	};

	useEffect( () => {
		load();
	}, [] );

	if ( value === null ) {
		return <Spinner />;
	}
	const dollars = Number( value );
	const valid = Number.isFinite( dollars ) && dollars >= 0;

	const save = async () => {
		setBusy( true );
		setError( null );
		try {
			await post( '/onboarding/budget', {
				month_cap_micros: Math.round( dollars * 1000000 ),
			} );
			await onSaved();
		} catch ( e ) {
			setError( e );
		}
		setBusy( false );
	};

	return (
		<div className="bbai-task-body">
			<p>
				{ __(
					'BuddyBot never lets your AI bill go past the limits you set here.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="number"
				min={ 0 }
				step={ 1 }
				label={ __(
					'Monthly cap for your AI bill (US dollars)',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ sprintf(
					/* translators: %s: amount of money. */
					__(
						'Your first run is estimated at about %s on your AI bill. The suggested cap leaves some room above that.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					money( expected )
				) }
				value={ value }
				onChange={ setValue }
			/>
			<TaskError error={ error } onRetry={ error ? save : undefined } />
			<div className="bbai-actions">
				<Button
					variant="primary"
					onClick={ save }
					disabled={ busy || ! valid }
					isBusy={ busy }
				>
					{ __(
						'Save this step',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</div>
		</div>
	);
}
