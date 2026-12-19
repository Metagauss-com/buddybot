/**
 * Section registry (record ids, SRS 09 UIX-060 with D-123): conn, budget, trig, auth, voice,
 * rules, notifications, plan, tours. Each entry: id, title, intro, labels (filter), status(ctx),
 * Component, admin (needs manage_options too, UIX-062), group (GROUPS key) and icon (../icons).
 */
import { __ } from '@wordpress/i18n';
import Connections, { connectionsStatus } from './Connections';
import Budget, { budgetStatus } from './Budget';
import Triggers, { triggersStatus } from './Triggers';
import Authorship, { authorshipStatus } from './Authorship';
import Voice, { voiceStatus } from './Voice';
import Rules, { rulesStatus } from './Rules';
import Notifications, { notificationsStatus } from './Notifications';
import Plan, { planStatus } from './Plan';
import Tours, { toursStatus } from './Tours';

export const GROUPS = {
	data: __( 'Data and AI', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	automation: __(
		'Automation',
		'buddybot-ai-custom-ai-assistant-and-chat-agent'
	),
	content: __( 'Content', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
	account: __( 'Account', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
};

const SECTIONS = [
	{
		id: 'conn',
		group: 'data',
		icon: 'link',
		title: __(
			'Connections',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'Google data and the AI service that writes suggestions.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		labels: [
			__( 'Google', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			__(
				'AI service',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__( 'API key', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			__(
				'Service address',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'How much to log',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Allow outside tools to use BuddyBot',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		status: connectionsStatus,
		Component: Connections,
	},
	{
		id: 'budget',
		group: 'data',
		icon: 'coin',
		title: __(
			'Token budget',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'Spending limits, quality levels and a cost estimate.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		labels: [
			__(
				'Spending limits',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Run limit (tokens)',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Overall balance',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__( 'Estimate', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		],
		status: budgetStatus,
		Component: Budget,
	},
	{
		id: 'trig',
		group: 'automation',
		icon: 'clock',
		title: __(
			'Triggers',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'When BuddyBot looks for new suggestions.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		labels: [
			__(
				'Scheduled run',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Earliest time',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		status: triggersStatus,
		Component: Triggers,
	},
	{
		id: 'auth',
		group: 'automation',
		icon: 'person',
		title: __(
			'Authorship',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'Who is credited on approved posts, and whether to show an AI note.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		labels: [
			__(
				'Assignment',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Credited authors',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Show an AI-assisted note',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		status: authorshipStatus,
		Component: Authorship,
	},
	{
		id: 'voice',
		group: 'content',
		icon: 'lines',
		title: __(
			'Voice and tone',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'Guidelines every draft follows.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		labels: [
			__(
				'Guidelines',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__( 'Tone', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			__( 'Humour', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		],
		status: voiceStatus,
		Component: Voice,
	},
	{
		id: 'rules',
		group: 'content',
		icon: 'checkbox',
		title: __(
			'Content rules',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			"What BuddyBot should leave alone and what it won't suggest again.",
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		labels: [
			__(
				'Content types to analyse',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'New posts per run',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Never regenerate',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Allow new articles on health, money, legal or safety topics',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		status: rulesStatus,
		Component: Rules,
	},
	{
		id: 'notifications',
		group: 'account',
		icon: 'mail',
		title: __(
			'Email notifications',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'Which emails BuddyBot sends you.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		labels: [
			__(
				'Your emails',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Summary email',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Send test email',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Send HTML emails',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		status: notificationsStatus,
		Component: Notifications,
	},
	{
		id: 'plan',
		group: 'account',
		icon: 'lock',
		title: __(
			'Plan and licence',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'Your plan and what it includes.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		labels: [
			__( 'Your plan', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			__(
				'Delete all BuddyBot data when the plugin is deleted',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Keep history for (days)',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		admin: true,
		status: planStatus,
		Component: Plan,
	},
	{
		id: 'tours',
		group: 'account',
		icon: 'flag',
		title: __(
			'Onboarding tours',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'Guided tours of each screen, and keyboard shortcuts.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		labels: [
			__(
				'Reset all tours',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			__(
				'Single-key shortcuts',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		status: toursStatus,
		Component: Tours,
	},
];

export default SECTIONS;
