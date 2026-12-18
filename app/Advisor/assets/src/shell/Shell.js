/**
 * App shell: boot data, module-off and session-expired states, error boundary and toasts.
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { STORE_NAME } from '../store';
import ErrorBoundary from './ErrorBoundary';
import ModuleOff from './ModuleOff';
import SessionExpired from './SessionExpired';
import Toasts from './Toasts';
import ResumeBanner from './ResumeBanner';
import NoticeBell from '../screens/notices/NoticeDrawer';

const BANNER_SCREENS = [ 'review', 'settings', 'logs' ];

export default function Shell( { screen, children } ) {
	const app = useSelect( ( select ) => select( STORE_NAME ).getApp(), [] );
	const { logClientError } = useDispatch( STORE_NAME );
	let body = children;
	if ( app.moduleOff ) {
		body = <ModuleOff />;
	}
	return (
		<div className={ `bbai-app bbai-app--${ screen }` }>
			{ app.sessionExpired && <SessionExpired /> }
			{ ! app.moduleOff && BANNER_SCREENS.includes( screen ) && (
				<ResumeBanner />
			) }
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
