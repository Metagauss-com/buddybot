/**
 * Overview entry (page=bbai): setup checklist until setup is complete for bbai_manage users
 * (WP-18b), then nav tabs Overview / Notifications with a count badge (URL tab=notifications; WP-18c).
 */
import { useEffect } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { Skeleton } from '../../shell';
import useUrlState from '../../shell/useUrlState';
import SetupScreen from '../setup/Screen';
import NoticeList from '../notices/NoticeList';
import MyEmails from '../settings/MyEmails';
import Overview from './Overview';
import { adminPage } from './util';
import './overview.scss';

const TABS = [ 'overview', 'notifications' ];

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
	return <Tabs />;
}

export function Tabs() {
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	const manage = !! ( boot && boot.caps && boot.caps.manage );
	const [ tab, setTab ] = useUrlState( 'tab', TABS, 'overview' );
	const { unread, known } = useSelect(
		( select ) => ( {
			unread: select( STORE_NAME ).getUnread(),
			known: select( STORE_NAME ).hasUnread(),
		} ),
		[]
	);
	const { fetchUnreadCount } = useDispatch( STORE_NAME );
	useEffect( () => {
		if ( ! known ) {
			fetchUnreadCount();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
	const go = ( next ) => ( event ) => {
		event.preventDefault();
		setTab( next );
	};
	const link = ( key, label, count = 0 ) => (
		<a
			href={ adminPage(
				boot.adminUrl,
				key === 'overview'
					? { page: 'bbai' }
					: { page: 'bbai', tab: key }
			) }
			className={ `nav-tab${ tab === key ? ' nav-tab-active' : '' }` }
			aria-current={ tab === key ? 'page' : undefined }
			onClick={ go( key ) }
		>
			{ label }
			{ count > 0 && (
				<span
					className={ `awaiting-mod bbai-tabcount count-${ count }` }
				>
					<span className="pending-count" aria-hidden="true">
						{ count }
					</span>
					<span className="screen-reader-text">
						{ sprintf(
							/* translators: %d: unread notifications. */
							_n(
								'%d unread',
								'%d unread',
								count,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							count
						) }
					</span>
				</span>
			) }
		</a>
	);
	return (
		<>
			<nav
				className="nav-tab-wrapper bbai-overview-tabs"
				aria-label={ __(
					'BuddyBot sections',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				{ link(
					'overview',
					__(
						'Overview',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				) }
				{ link(
					'notifications',
					__(
						'Notifications',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
					Number( unread ) || 0
				) }
			</nav>
			{ tab === 'notifications' ? <NoticeList /> : <Overview /> }
			{ tab === 'notifications' && ! manage && <MyEmails /> }
		</>
	);
}
