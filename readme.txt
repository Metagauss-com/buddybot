=== BuddyBot AI - Custom AI Assistant and Chat Agent ===
Contributors: buddybot
Tags: AI, content, SEO, OpenAI, AI writing
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI content suggestions for your WordPress site, using the AI provider you choose.

== Description ==

<!-- DRAFT: owner copy pending -->
BuddyBot 2.0 suggests improvements to your existing posts and pages. You connect the AI provider of your choice with your own API key, review every suggestion, and decide what to apply. Nothing is sent to any service until a site administrator accepts the consent screen.

== External services ==

BuddyBot connects to external services only after a site administrator has accepted the consent screen and connected a service. Nothing is sent on activation, on upgrade or on uninstall.

= OpenAI =
Used to generate content suggestions when you connect an OpenAI API key. Sent: the text of the posts or pages you choose to analyse (titles, content excerpts, URLs and the metrics you allow), plus your instructions; sent each time a suggestion run starts. Terms: https://openai.com/policies/terms-of-use/ Privacy: https://openai.com/policies/privacy-policy/

= Anthropic (Claude) =
Used to generate content suggestions when you connect an Anthropic API key. Sent: the same data as above, each time a suggestion run starts. Terms: https://www.anthropic.com/legal/commercial-terms Privacy: https://www.anthropic.com/legal/privacy

= Google Gemini =
Used to generate content suggestions when you connect a Google Gemini API key. Sent: the same data as above, each time a suggestion run starts. Terms: https://ai.google.dev/gemini-api/terms Privacy: https://policies.google.com/privacy

= OpenAI-compatible endpoints =
Used when you enter the address of an OpenAI-compatible service yourself. Sent: the same data as above, to the address you enter, each time a suggestion run starts. The terms and privacy policy of the service you choose apply.

= Google Search Console =
Used to read search performance data (queries, clicks, impressions, positions per page) for your own site, through the Site Kit by Google plugin or a service account you provide. Sent: your site address and the date range requested, when data is refreshed. Terms: https://policies.google.com/terms Privacy: https://policies.google.com/privacy

== Source code ==

The admin screens are built from the readable source shipped in `app/Advisor/assets/src/`. To rebuild the compiled files in `app/Advisor/assets/build/`:

`cd app/Advisor/assets && npm ci && npm run build`

== Frequently Asked Questions ==

<!-- DRAFT: owner copy pending -->
= What happened to the old BuddyBot chatbot? =
BuddyBot 2.0 is a complete rebuild. The old chat assistant and its shortcodes are removed. Your old BuddyBot settings stay in the database but are no longer used.

== Upgrade Notice ==

= 2.0.0 =
BuddyBot 2.0 is a complete rebuild. The old chatbot and its shortcodes are removed. Your old BuddyBot settings stay in the database but are no longer used. Read the release notes before updating.

== Changelog ==

= 2.0.0 =
* Rebuilt from scratch: AI content suggestions for your posts and pages, with the AI provider you choose.
* Removed: the old chat assistant, its shortcodes and blocks.
