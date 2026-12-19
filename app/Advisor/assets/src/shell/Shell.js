/**
 * App shell: boot data, module-off and session-expired states, error boundary and toasts.
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../store';
import ErrorBoundary from './ErrorBoundary';
import ModuleOff from './ModuleOff';
import SessionExpired from './SessionExpired';
import Toasts from './Toasts';
import ResumeBanner from './ResumeBanner';
import LegacyNotice from './LegacyNotice';
import NoticeBell from '../screens/notices/NoticeDrawer';

const BANNER_SCREENS = [ 'review', 'settings', 'logs' ];

export default function Shell( { screen, children } ) {
	const app = useSelect( ( select ) => select( STORE_NAME ).getApp(), [] );
	// The resume banner lands above the screen once onboarding and ui-state answer. Until
	// then the screen waits, so the banner never pushes drawn content down (layout shift,
	// WP-QA-d1).
	const bannerPending = useSelect( ( select ) => {
		const s = select( STORE_NAME );
		const boot = s.getBoot();
		if ( ! ( boot && boot.caps && boot.caps.manage ) ) {
			return false;
		}
		const waiting = ( r ) => ! r || ( null === r.data && ! r.error );
		return waiting( s.getOnboarding() ) || waiting( s.getUiState() );
	}, [] );
	const { logClientError } = useDispatch( STORE_NAME );
	const banner = ! app.moduleOff && BANNER_SCREENS.includes( screen );
	let body = children;
	if ( app.moduleOff ) {
		body = <ModuleOff />;
	} else if ( banner && bannerPending ) {
		body = (
			<div className="bbai-app__loading" aria-busy="true">
				<span className="screen-reader-text">
					{ __(
						'Loading…',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</span>
			</div>
		);
	}
	return (
		<div className={ `bbai-app bbai-app--${ screen }` }>
			{ app.sessionExpired && <SessionExpired /> }
			{ ! app.moduleOff && <LegacyNotice /> }
			{ banner && <ResumeBanner /> }
			<ErrorBoundary
				onLog={ ( message ) => logClientError( message, screen ) }
			>
				{ body }
			</ErrorBoundary>
			{ ! app.moduleOff && <NoticeBell /> }
			<Toasts />
		</div>
	);
}
