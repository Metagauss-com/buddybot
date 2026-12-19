<?php
/**
 * External services of BuddyBot: the single data file behind the readme `== External services ==` section
 * (NFR-053, NFR-058, LIC-041, TST-082). Read by bin/readme-external-services.php, which builds the readme text from it
 * and fails when a provider class in app/Advisor/Providers/ has no entry here.
 *
 * Each provider entry is keyed by the class name in app/Advisor/Providers/ and holds: title, what (what it is), sent, when,
 * service (home page), terms, privacy and hosts (the hosts the code calls). An entry with `skip` => reason is a provider class
 * that makes no request in this version and so has no readme text. The URLs in this file are the only remote URLs
 * allowed in the plugin PHP, besides the host constants of the adapters named in `hosts` (ExternalServicesTest).
 *
 * @package BuddyBot\Advisor
 */

defined( 'ABSPATH' ) || exit;

return array(
	'intro'     => "BuddyBot is optional. It makes no external requests until a site administrator accepts the consent screen and connects a service. Nothing is sent on activation, on upgrade or on uninstall. You choose which of the services below to use.\n\nWhen BuddyBot sends post text to an AI service, it sends post titles, URLs, excerpts or selected post content (depending on the \"what to send\" setting), search performance numbers for those pages and the instructions BuddyBot writes. Your API key is sent in the request header. Comments, visitor data such as IP addresses, user accounts and emails, orders, and draft and private posts are not sent.",
	'providers' => array(
		'Anthropic_Provider'         => array(
			'title'   => 'Anthropic (Claude API)',
			'what'    => 'an AI service that analyses your posts and drafts suggested edits, when you connect an Anthropic API key.',
			'sent'    => 'the data described above, to api.anthropic.com.',
			'when'    => 'only after you accept the consent screen and connect the key, when you click Test connection, Run or Regenerate, or when a scheduled run you turned on starts.',
			'service' => 'https://www.anthropic.com',
			'terms'   => 'https://www.anthropic.com/legal/commercial-terms',
			'privacy' => 'https://www.anthropic.com/legal/privacy',
			'hosts'   => array( 'api.anthropic.com' ),
		),
		'OpenAI_Provider'            => array(
			'title'   => 'OpenAI API',
			'what'    => 'an AI service that analyses your posts and drafts suggested edits, when you connect an OpenAI API key.',
			'sent'    => 'the data described above, to api.openai.com.',
			'when'    => 'only after you accept the consent screen and connect the key, when you click Test connection, Run or Regenerate, or when a scheduled run you turned on starts.',
			'service' => 'https://openai.com/api/',
			'terms'   => 'https://openai.com/policies/business-terms/',
			'privacy' => 'https://openai.com/policies/privacy-policy/',
			'hosts'   => array( 'api.openai.com' ),
		),
		'Gemini_Provider'            => array(
			'title'   => 'Google Gemini API',
			'what'    => 'an AI service that analyses your posts and drafts suggested edits, when you connect a Google Gemini API key. Use a key from an account with billing turned on: Google may use data sent with free-tier keys to improve its products.',
			'sent'    => 'the data described above, to generativelanguage.googleapis.com.',
			'when'    => 'only after you accept the consent screen and connect the key, when you click Test connection, Run or Regenerate, or when a scheduled run you turned on starts.',
			'service' => 'https://ai.google.dev',
			'terms'   => 'https://ai.google.dev/gemini-api/terms',
			'privacy' => 'https://policies.google.com/privacy',
			'hosts'   => array( 'generativelanguage.googleapis.com' ),
		),
		'OpenAI_Compatible_Provider' => array(
			'title'   => 'An OpenAI-compatible service you configure (for example OpenRouter, Groq or a local Ollama server)',
			'what'    => 'any AI service that accepts OpenAI-style requests, at the address you enter yourself.',
			'sent'    => 'the data described above, to the address you enter, together with your API key and any extra headers you add. BuddyBot can\'t list the terms of an address you choose, so check the terms and privacy policy of that service. A local server receives the data on your own network only.',
			'when'    => 'only after you accept the consent screen and save the address, when you click Test connection, Run or Regenerate, or when a scheduled run you turned on starts.',
			'service' => '',
			'terms'   => '',
			'privacy' => '',
			'hosts'   => array(),
		),
		'WP_Client_Provider'         => array(
			'title'   => 'WordPress AI Client and Connectors (WordPress 7.0 and later, optional)',
			'what'    => 'the AI connection built into WordPress, if you choose it instead of a key in BuddyBot.',
			'sent'    => 'the data described above, to the provider you connected under Settings > Connectors. BuddyBot makes no request of its own to that provider.',
			'when'    => 'only after you accept the consent screen and choose this connection, and only when a run or test starts.',
			'service' => '',
			'terms'   => '',
			'privacy' => '',
			'hosts'   => array(),
		),
		'Hosted_Provider'            => array(
			'skip' => 'Hosted AI is not active in 2.0.0: the adapter registers only behind a wp-config constant and has no send path.',
		),
	),
	'services'  => array(
		'google'   => array(
			'title'   => 'Google Search Console API and Google Analytics Data API',
			'what'    => 'Google services that provide search and traffic numbers for your own site.',
			'sent'    => 'your Google authorisation (through Site Kit by Google or a service account you provide) and a request for report data for your own site. When you use a service account, BuddyBot sends a signed token request to oauth2.googleapis.com and report requests to www.googleapis.com (Search Console), analyticsdata.googleapis.com and analyticsadmin.googleapis.com (Google Analytics). No post content is sent to Google by this feature. Site Kit calls run inside WordPress, and Site Kit talks to Google under its own disclosure. CSV upload makes no external request.',
			'when'    => 'only after you accept the consent screen and connect Google, when you click Connect or Refresh data, or when a scheduled refresh you turned on runs.',
			'service' => 'https://developers.google.com/webmaster-tools',
			'terms'   => 'https://developers.google.com/terms',
			'privacy' => 'https://policies.google.com/privacy',
			'hosts'   => array( 'oauth2.googleapis.com', 'www.googleapis.com', 'analyticsdata.googleapis.com', 'analyticsadmin.googleapis.com' ),
		),
		'freemius' => array(
			'title'   => 'Freemius (licensing and optional usage data)',
			'what'    => 'the licensing service BuddyBot uses for its plans. The Freemius SDK is included in the plugin.',
			'sent'    => 'nothing, until you opt in on the Freemius screen or enter a licence key. After that: your site address, the WordPress, PHP and BuddyBot versions, and the licence key when you activate or check a licence. Your name and email address are sent only if you opt in. If you skip the opt-in, nothing is sent. If you submit the feedback form shown when you deactivate the plugin, your answer is sent.',
			'when'    => 'when you opt in, activate or check a licence, change plan, or deactivate the plugin and submit the feedback form, and in the daily licence check after you have opted in or activated a licence.',
			'service' => 'https://freemius.com',
			'terms'   => 'https://freemius.com/terms/',
			'privacy' => 'https://freemius.com/privacy/',
			'hosts'   => array( 'api.freemius.com', 'wp.freemius.com', 'users.freemius.com', 'checkout.freemius.com' ),
		),
	),
);
