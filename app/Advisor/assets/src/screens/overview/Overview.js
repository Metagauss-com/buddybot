/**
 * Overview after setup (SRS 09 4.2, WP-18c): setup line (UIX-130), failure banner, Google
 * banners, run line, status cards, KPIs, opportunities, Needs you and competing pages.
 */
import { useEffect, useMemo } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { EmptyState, Skeleton } from '../../shell';
import { timeAgo } from '../notices/util';
import { LastRunCard, NextRunCard, PendingCard, UsageCard } from './Cards';
import { Competing, Kpis, NeedsYou, Opportunities } from './Insights';
import RunLine, { FailureBanner } from './RunLine';
import { adminPage } from './util';
import Tour from '../../shell/Tour';
import { overviewTour } from './tour';
import usePlanToast from '../../shell/plans/usePlanToast';

const BROKEN = [ 'needs_reauth', 'permission_denied', 'error' ];

/**
 * Google state from GET /connections (manage users only): broken, ga4 missing.
 *
 * @param {Object|null} conn Connections payload.
 * @return {{broken:boolean,noGa4:boolean}} State.
 */
export function googleState( conn ) {
	const rows = conn && Array.isArray( conn.google ) ? conn.google : [];
	const active = rows.filter( ( r ) => r.active && r.active.length );
	const broken = active.some( ( r ) => BROKEN.includes( r.status ) );
	const fams = active.flatMap( ( r ) => r.active );
	return {
		broken,
		noGa4: fams.includes( 'gsc' ) && ! fams.includes( 'ga4' ),
	};
}

export function SetupLine( { setup, canManage, adminUrl } ) {
	if ( ! setup || setup.setup_complete || ! ( setup.total > 0 ) ) {
		return null;
	}
	return (
		<p className="bbai-setupline">
			{ sprintf(
				/* translators: 1: tasks done, 2: tasks in total. */
				__(
					'Setup: %1$d of %2$d steps done.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				),
				Number( setup.done ) || 0,
				Number( setup.total ) || 0
			) }{ ' ' }
			{ canManage && (
				<a
					href={ adminPage( adminUrl, {
						page: 'bbai',
						view: 'setup',
					} ) }
				>
					{ __(
						'Continue',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</a>
			) }
		</p>
	);
}

export default function Overview() {
	const boot = useSelect( ( select ) => select( STORE_NAME ).getBoot(), [] );
	const canManage = !! ( boot.caps && boot.caps.manage );
	const { status, insights, dashboard, connections, entitlements } =
		useSelect( ( select ) => {
			const s = select( STORE_NAME );
			return {
				status: s.getStatus(),
				insights: s.getInsights(),
				dashboard: s.getDashboard(),
				connections: s.getConnections(),
				entitlements: s.getEntitlements(),
			};
		}, [] );
	const d = useDispatch( STORE_NAME );
	usePlanToast( entitlements.data );
	const tour = useMemo( overviewTour, [] );
	useEffect( () => {
		d.fetchStatus();
		d.fetchInsights();
		d.fetchDashboard();
		if ( canManage ) {
			d.fetchConnections();
			d.fetchEntitlements();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ canManage ] );

	if ( status.error && ! status.data ) {
		return (
			<Notice status="error" isDismissible={ false }>
				<p>
					{ __(
						"Couldn't load the status.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
				<Button variant="secondary" onClick={ () => d.fetchStatus() }>
					{ __(
						'Try again',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			</Notice>
		);
	}
	// Hold the whole body until every request that draws above the fold has answered
	// (DQ-21), so banners and rows do not push each other down as they arrive.
	const settled = ( r ) => r.data !== null || !! r.error;
	if (
		! settled( status ) ||
		! settled( insights ) ||
		! settled( dashboard ) ||
		( canManage && ! settled( connections ) )
	) {
		return <Skeleton lines={ 8 } />;
	}
	const st = status.data;
	const dash = dashboard.data || {};
	const lastRun = dash.status ? dash.status.last_run : null;
	const ins = insights.data;
	const g = googleState( connections.data );
	const plans =
		entitlements.data && Array.isArray( entitlements.data.plans )
			? entitlements.data.plans
			: [];
	const planLabel =
		( entitlements.data && entitlements.data.label ) ||
		( st.plan && st.plan.label ) ||
		( boot.plan && boot.plan.label ) ||
		'';
	const k = ( ins && ins.kpis ) || {};
	const noData =
		! lastRun &&
		! (
			Number( k.clicks_w0 ) ||
			Number( k.impressions_w0 ) ||
			Number( k.clicks_w1 )
		);

	return (
		<div className="bbai-overview">
			<Tour
				def={ tour }
				ready={
					!! status.data &&
					!! dashboard.data &&
					!! insights.data &&
					! status.error &&
					! dashboard.error &&
					! insights.error
				}
			/>
			<SetupLine
				setup={ st.setup }
				canManage={ canManage }
				adminUrl={ boot.adminUrl }
			/>
			<FailureBanner lastRun={ lastRun } canManage={ canManage } />
			{ g.broken && (
				<Notice status="error" isDismissible={ false }>
					<p>
						<strong>
							{ __(
								"Your Google connection stopped working, so BuddyBot can't read new data.",
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</strong>{ ' ' }
						{ __(
							'Connect Google again. Runs pause until you do.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
					<p>
						<a
							href={ adminPage( boot.adminUrl, {
								page: 'bbai-settings',
								section: 'connections',
							} ) }
						>
							{ __(
								'Reconnect Google',
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							) }
						</a>
					</p>
				</Notice>
			) }
			<RunLine run={ st.active_run } canManage={ canManage } />
			<div
				className="bbai-row bbai-row--status"
				data-bbai-tour="status-row"
			>
				<PendingCard
					pending={ Number( st.pending_review ) || 0 }
					adminUrl={ boot.adminUrl }
					canRun={ canManage }
				/>
				<LastRunCard
					lastRun={ lastRun }
					adminUrl={ boot.adminUrl }
					canManage={ canManage }
				/>
				<NextRunCard
					next={
						st.active_run ? st.active_run.next_scheduled_gmt : null
					}
					adminUrl={ boot.adminUrl }
					canManage={ canManage }
				/>
				<UsageCard
					plan={ planLabel }
					usage={ st.usage }
					plans={ canManage ? plans : [] }
					settingsUrl={
						canManage
							? adminPage( boot.adminUrl, {
									page: 'bbai-settings',
									section: 'plan',
								} )
							: ''
					}
				/>
			</div>
			{ insights.error && ! ins && (
				<Notice status="error" isDismissible={ false }>
					<p>
						{ __(
							"Couldn't load your Google numbers.",
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
					<Button
						variant="secondary"
						onClick={ () => d.fetchInsights() }
					>
						{ __(
							'Try again',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</Button>
				</Notice>
			) }
			{ ins && noData && (
				<EmptyState
					icon="chart-line"
					title={ __(
						'No Google data yet',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				>
					<p>
						{ __(
							'Finish setup and run BuddyBot once. Your numbers appear here after that.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
					</p>
				</EmptyState>
			) }
			{ ins && ! noData && (
				<>
					<div className="bbai-kpis-head">
						{ g.noGa4 && (
							<p className="bbai-kpis-head__note">
								{ __(
									"Google Analytics 4 isn't connected, so visit numbers are hidden. Search data still works.",
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</p>
						) }
						<p className="bbai-age">
							{ sprintf(
								/* translators: %s: time since the data was read, such as "2 hours ago". */
								__(
									'Updated %s',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								),
								timeAgo( ins.generated_gmt )
							) }
						</p>
					</div>
					<Kpis kpis={ ins.kpis } adminUrl={ boot.adminUrl } />
					<div className="bbai-row bbai-row--main">
						<Opportunities
							lists={ ins.lists }
							locked={ ins.locked }
							boot={ boot }
						/>
						<div className="bbai-side">
							<NeedsYou />
							<Competing
								rows={
									ins.lists ? ins.lists.competing_pages : []
								}
								locked={ ins.locked }
								boot={ boot }
							/>
						</div>
					</div>
				</>
			) }
		</div>
	);
}
