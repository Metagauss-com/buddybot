/**
 * Resume-setup banner (09b s.resume_banner, UIX-130): part of the app frame on module pages
 * other than Overview/setup, for bbai_manage users, dismissible per user via /ui-state
 * `resume_banner_dismissed_until` (unix seconds). Never an admin-wide notice.
 */
import { useEffect } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../store';

export const HIDE_SECONDS = 7 * 24 * 3600;

export default function ResumeBanner( { now = () => Date.now() } ) {
	const { boot, onboarding, uiState } = useSelect( ( select ) => {
		const s = select( STORE_NAME );
		return {
			boot: s.getBoot(),
			onboarding: s.getOnboarding().data,
			uiState: s.getUiState().data,
		};
	}, [] );
	const manage = !! ( boot && boot.caps && boot.caps.manage );
	const { fetchOnboarding, fetchUiState, saveUiState } =
		useDispatch( STORE_NAME );

	useEffect( () => {
		if ( manage ) {
			fetchOnboarding();
			fetchUiState();
		}
	}, [ manage, fetchOnboarding, fetchUiState ] );

	if ( ! manage || ! onboarding || onboarding.setup_complete || ! uiState ) {
		return null;
	}
	const until = Number( uiState.resume_banner_dismissed_until ) || 0;
	const nowSec = Math.floor( now() / 1000 );
	if ( until > nowSec ) {
		return null;
	}
	const left = Math.max(
		0,
		( Number( onboarding.total ) || 7 ) - ( Number( onboarding.done ) || 0 )
	);
	const href = ( boot.adminUrl || '' ) + 'admin.php?page=bbai&view=setup';
	return (
		<div className="notice notice-info inline bbai-resume">
			<p>
				{ sprintf(
					/* translators: %d: number of setup steps left. */
					_n(
						'Your setup is not finished yet. %d step left.',
						'Your setup is not finished yet. %d steps left.',
						left,
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					left
				) }{ ' ' }
				<a className="button button-primary" href={ href }>
					{ __(
						'Resume setup',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</a>{ ' ' }
				<Button
					variant="tertiary"
					onClick={ () =>
						saveUiState( {
							resume_banner_dismissed_until:
								nowSec + HIDE_SECONDS,
						} )
					}
				>
					{ __(
						'Hide for now',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</p>
		</div>
	);
}
