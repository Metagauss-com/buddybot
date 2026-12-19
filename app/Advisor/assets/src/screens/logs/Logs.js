/**
 * Logs and health screen (page=bbai-logs; WP-18e): control strip, nav-tab links
 * Logs / Run history / Token ledger / Health (`tab` in the URL), the UIX-075 failure
 * banner shared with Overview, and the entry deep link `entry=<id>`.
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { useUrlState } from '../../shell';
import { FailureBanner } from '../overview/RunLine';
import ControlStrip, { BundleControl } from './ControlStrip';
import LogTable from './LogTable';
import RunHistory from './RunHistory';
import Ledger from './Ledger';
import Health from './Health';
import { TABS } from './util';
import Tour from '../../shell/Tour';
import { logsTour } from './tour';

function tabLabel( tab ) {
	switch ( tab ) {
		case 'runs':
			return __(
				'Run history',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'ledger':
			return __(
				'Token ledger',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'health':
			return __(
				'Health',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Logs',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

export default function Logs() {
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	const dashboard = useSelect(
		( select ) => select( STORE_NAME ).getDashboard(),
		[]
	);
	const { fetchDashboard } = useDispatch( STORE_NAME );
	const [ tab, setTab ] = useUrlState( 'tab', TABS, 'logs' );
	const [ reloadKey, setReloadKey ] = useState( 0 );
	const caps = boot.caps || {};
	const logs = useSelect( ( select ) => select( STORE_NAME ).getLogs(), [] );
	const tour = useMemo( logsTour, [] );
	useEffect( () => {
		fetchDashboard();
	}, [ fetchDashboard ] );
	const dash = dashboard.data || {};
	const lastRun = dash.status ? dash.status.last_run : null;
	// WP-QA-d3: the failure banner sits above the strip and depends on /dashboard. Keep
	// the body invisible (still laid out, tab fetches already running) until it answered,
	// so a late banner never pushes the strip, tabs and panel down.
	const dashDone = !! dashboard.data || !! dashboard.error;

	return (
		<div
			className={ `bbai-logs${ dashDone ? '' : ' bbai-logs--holding' }` }
			aria-busy={ dashDone ? undefined : true }
		>
			<Tour
				def={ tour }
				ready={
					tab === 'logs' &&
					!! logs.data &&
					! logs.isLoading &&
					! logs.error
				}
			/>
			<div className="bbai-logs__head">
				<p className="bbai-logs__intro">
					{ __(
						'See what BuddyBot did, what it cost and why something failed. Select any entry for a plain explanation.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				{ !! caps.secrets && <BundleControl /> }
			</div>
			<FailureBanner lastRun={ lastRun } canManage={ !! caps.manage } />
			<ControlStrip onChange={ () => setReloadKey( reloadKey + 1 ) } />
			<nav
				className="nav-tab-wrapper bbai-tabs"
				aria-label={ __(
					'Logs and health sections',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			>
				{ TABS.map( ( t ) => (
					<a
						key={ t }
						href={ `?page=bbai-logs&tab=${ t }` }
						className={ `nav-tab${ t === tab ? ' nav-tab-active' : '' }` }
						aria-current={ t === tab ? 'page' : undefined }
						data-bbai-tour={
							t === 'runs' ? 'run-history-tab' : undefined
						}
						onClick={ ( e ) => {
							e.preventDefault();
							setTab( t );
						} }
					>
						{ tabLabel( t ) }
					</a>
				) ) }
			</nav>
			<div className="bbai-logs__panel">
				{ tab === 'logs' && <LogTable reloadKey={ reloadKey } /> }
				{ tab === 'runs' && (
					<RunHistory canManage={ !! caps.manage } />
				) }
				{ tab === 'ledger' && <Ledger canManage={ !! caps.manage } /> }
				{ tab === 'health' && <Health adminUrl={ boot.adminUrl } /> }
			</div>
		</div>
	);
}
