/**
 * Overview (WP-18c fills it): loads /status, shows loading, error or the empty state.
 * While onboarding is incomplete a bbai_manage user sees the setup checklist (UIX-011; WP-18b).
 */
import { useEffect } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { EmptyState, Skeleton } from '../../shell';
import SetupScreen from '../setup/Screen';

export default function OverviewScreen() {
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	const manage = !! ( boot && boot.caps && boot.caps.manage );
	const onboarding = useSelect(
		( select ) => select( STORE_NAME ).getOnboarding(),
		[]
	);
	const { fetchOnboarding } = useDispatch( STORE_NAME );
	useEffect( () => {
		if ( manage ) {
			fetchOnboarding();
		}
	}, [ manage, fetchOnboarding ] );

	if ( manage && ! onboarding.data && ! onboarding.error ) {
		return <Skeleton />;
	}
	if ( manage && onboarding.data && ! onboarding.data.setup_complete ) {
		return <SetupScreen />;
	}
	return <StatusView />;
}

function StatusView() {
	const status = useSelect(
		( select ) => select( STORE_NAME ).getStatus(),
		[]
	);
	const { fetchStatus } = useDispatch( STORE_NAME );
	useEffect( () => {
		fetchStatus();
	}, [ fetchStatus ] );

	if ( status.isLoading || ( ! status.data && ! status.error ) ) {
		return <Skeleton />;
	}
	if ( status.error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				<p>
					{ __(
						'Could not load the status.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				<Button variant="secondary" onClick={ () => fetchStatus() }>
					{ __(
						'Try again',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</Notice>
		);
	}
	return (
		<EmptyState
			icon="lightbulb"
			title={ __(
				'Nothing to show yet',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			<p>
				{ __(
					'Your overview appears here after BuddyBot has looked at your site.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
		</EmptyState>
	);
}
