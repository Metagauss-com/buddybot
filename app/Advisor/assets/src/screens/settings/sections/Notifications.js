/**
 * Email notifications (section id `notifications`, D-123; SRS 10 2.1 with build notes).
 * "Your emails" for every user with bbai_review (PUT /notifications/prefs); "Site settings"
 * for bbai_manage (email_html, email_hour via POST /settings). Recipients are shown as a count:
 * no route lists the users who hold bbai_review, so no picker is rendered (gap, WP-18d).
 */
import { useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { post } from '../../../api/client';
import { Select, Toggle, hourOptions, useDraft } from '../fields';
import Card from '../Card';
import WebhookField, { WEBHOOK_KEY } from './WebhookField';

export function digestName( v ) {
	switch ( v ) {
		case 'daily':
			return __(
				'Daily',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		case 'weekly':
			return __(
				'Weekly',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
		default:
			return __(
				'Off',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			);
	}
}

function TestEmail() {
	const [ state, setState ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const send = async () => {
		setBusy( true );
		try {
			const out = await post( '/notifications/test-email', {} );
			setState( out && out.sent ? 'sent' : 'failed' );
		} catch ( e ) {
			setState(
				e && e.data && e.data.status === 429 ? 'wait' : 'failed'
			);
		}
		setBusy( false );
	};
	return (
		<div className="bbai-field">
			<Button
				variant="secondary"
				onClick={ send }
				isBusy={ busy }
				disabled={ busy }
			>
				{ __(
					'Send test email',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</Button>
			<p role="status">
				{ state === 'sent' &&
					__(
						'Test email sent. Check your inbox.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				{ state === 'failed' &&
					__(
						"The test email couldn't be sent. Check that your site can send email.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				{ state === 'wait' &&
					__(
						'You just sent a test email. Wait a minute, then try again.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
			</p>
		</div>
	);
}

/**
 * Per-user part; also used outside the settings screen.
 *
 * @param {Object}  props
 * @param {Object}  props.prefs  GET /notifications/prefs.
 * @param {boolean} props.manage User has bbai_manage.
 * @return {Element} Fields.
 */
export function YourEmails( { prefs, manage } ) {
	return (
		<Card
			title={ __(
				'Your emails',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			{ prefs.enabled === false && (
				<p className="bbai-field-warning">
					{ __(
						'Email is switched off on this site.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ prefs.muted && (
				<p className="bbai-field-warning">
					{ __(
						"Emails are paused because several couldn't be sent. They'll restart on their own.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			<Select
				k="prefs.digest"
				label={ __(
					'Summary email',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'A short note on new suggestions and how your search traffic changed.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				options={ [ 'off', 'daily', 'weekly' ].map( ( v ) => ( {
					value: v,
					label: digestName( v ),
				} ) ) }
			/>
			{ prefs.clamped && (
				<p className="bbai-note">
					{ sprintf(
						/* translators: %s: frequency actually used, such as Weekly. */
						__(
							'Your plan sends this summary weekly at most: %s.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						digestName( prefs.effective_digest )
					) }
				</p>
			) }
			<Toggle
				k="prefs.critical"
				label={ __(
					'Problems that need you now',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'For example when Google or your AI key stops working, or a run fails.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			/>
			<Select
				k="prefs.hour"
				label={ __(
					'Send my summary at',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'Uses your site timezone. "Site default" uses the site-wide hour.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				options={ [
					{
						value: '',
						label: __(
							'Site default',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
					},
					...hourOptions(),
				] }
				toValue={ ( v ) => ( v === '' ? null : Number( v ) ) }
			/>
			{ prefs.recipient === false && (
				<p className="bbai-note">
					{ __(
						"You're not on this site's recipient list yet. These choices apply once an administrator adds you.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ manage && <TestEmail /> }
		</Card>
	);
}

function SiteEmails( { settings, secrets } ) {
	const count = Array.isArray( settings.email_recipients )
		? settings.email_recipients.length
		: 0;
	return (
		<Card
			title={ __(
				'Site settings',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			<p>
				{ count > 0
					? sprintf(
							/* translators: %d: number of recipients. */
							_n(
								'%d person gets these emails.',
								'%d people get these emails.',
								count,
								'buddybot-ai-custom-ai-assistant-and-chat-agent'
							),
							count
						)
					: __(
							'Nobody is chosen yet, so the emails go to the people who can review suggestions.',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						) }
			</p>
			<Toggle
				k="email_html"
				label={ __(
					'Send HTML emails',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'Off sends plain text, which every email app shows well.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			/>
			<Select
				k="email_hour"
				label={ __(
					'Summary hour for the site',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				help={ __(
					'Uses your site timezone.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				options={ hourOptions() }
				toValue={ Number }
			/>
			{ secrets && WEBHOOK_KEY in settings && <WebhookField /> }
		</Card>
	);
}

export default function Notifications( { ctx } ) {
	const { value } = useDraft();
	const manage = !! ( ctx.boot.caps && ctx.boot.caps.manage );
	const secrets = !! ( ctx.boot.caps && ctx.boot.caps.secrets );
	const prefs = {
		...ctx.prefs,
		digest: value( 'prefs.digest' ),
	};
	return (
		<>
			<YourEmails prefs={ prefs } manage={ manage } />
			{ manage && (
				<SiteEmails settings={ ctx.settings } secrets={ secrets } />
			) }
		</>
	);
}

export function notificationsStatus( ctx ) {
	const digest = digestName( ctx.prefs.effective_digest || ctx.prefs.digest );
	const n = Array.isArray( ctx.settings.email_recipients )
		? ctx.settings.email_recipients.length
		: 0;
	if ( ! n ) {
		return digest;
	}
	return sprintf(
		/* translators: 1: summary frequency, 2: number of recipients. */
		_n(
			'%1$s, %2$d recipient',
			'%1$s, %2$d recipients',
			n,
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		),
		digest,
		n
	);
}
