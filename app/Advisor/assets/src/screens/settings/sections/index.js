/**
 * Section registry (record ids, SRS 09 UIX-060 with D-123): conn, budget, trig, auth, voice,
 * rules, notifications, plan, tours. Each entry: id, title, intro, labels (filter), status(ctx),
 * Component, admin (needs manage_options too).
 */
import { __ } from '@wordpress/i18n';
import Notifications, { notificationsStatus } from './Notifications';
import Tours, { toursStatus } from './Tours';

const SECTIONS = [
	{
		id: 'notifications',
		title: __(
			'Email notifications',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'What lands in your inbox.',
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
				'Send formatted (HTML) emails',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		],
		status: notificationsStatus,
		Component: Notifications,
	},
	{
		id: 'tours',
		title: __(
			'Onboarding tours',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		intro: __(
			'Guided walkthroughs of each screen, and keyboard shortcuts.',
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
