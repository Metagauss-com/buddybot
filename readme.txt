=== BuddyBot AI - Custom AI Assistant and Chat Agent ===
Contributors: buddybot
Tags: AI, chatbot, OpenAI, AI assistant, SEO
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

BuddyBot, your AI assistant for content: suggestions from Search Console data, with your own AI key. You review every change.

== Description ==

[BuddyBot](https://getbuddybot.com) is an AI assistant for your WordPress content. It reads your Google Search Console data, compares it with your posts and pages, and suggests what to improve. Each suggestion comes with the reason behind it and the Google numbers that triggered it. You review every suggestion and decide what to apply. Nothing is published or changed without your approval.

BuddyBot works with the AI provider you choose. You connect your own OpenAI, Anthropic (Claude) or Google Gemini key, or an OpenAI-compatible service, and you pay your provider directly. BuddyBot sends nothing to any service until a site administrator accepts the consent screen.

= What BuddyBot does =

* Finds opportunities: pages that rank just below page one, pages that lost clicks, and pages that compete with each other for the same search.
* Suggests small, exact edits to existing posts, such as a paragraph, a heading, a search description, an internal link or image alt text.
* Suggests ideas for new posts. New posts are always saved as drafts.
* Shows the reason and the evidence for every suggestion, with an estimated gain that is always labelled an estimate.
* Lets you accept or reject each change, then apply the ones you chose. A revision is saved first, so you can go back.
* Measures results about a month after you apply a change, and labels it Improved, No clear change or Declined. It never claims the change caused the result.
* Learns your voice from your own posts, so suggestions sound like your site.

= Stay in control of cost and privacy =

* Set limits per run, per day and per month, and see an estimate before a run starts.
* See every AI request in a token ledger, with its estimated cost.
* Nothing is sent to any service before you consent. Visitor data, comments, user emails and orders are never sent.
* Disconnect any service at any time. You can remove all BuddyBot data with one option or a WP-CLI command.
* A developer switch turns the whole module off: constant `BBAI_DISABLE` or filter `bbai_enabled`.

= Built for WordPress =

* A review workspace that feels like the block editor: the list on the left, the changes in the middle, the reasoning on the right.
* Guided setup, short page tours and a notification bell.
* A plain-language log, run history and a health check with a fix button for each problem.
* WP-CLI commands (`wp bbai ...`), a REST API (`bbai/v1`) and WordPress Abilities for developers.
* Works with Site Kit by Google, a Google service account or a CSV upload.
* SEO fields for Yoast SEO, Rank Math, All in One SEO and SEOPress.

= Plans =

BuddyBot has a free plan. Paid plans (Plus, Pro and Agency) add more detectors, more than one AI provider, webhook notifications and client reports, and raise the limits. Your AI provider bill is separate and goes to your provider, not to BuddyBot.
<!-- [OWNER APPROVAL: Manvir] Prices and the Pro trial offer are not approved for public display. Do not add them until he approves. -->

= BuddyBot 2.0 and the earlier chatbot =

Earlier versions of BuddyBot (1.x) were an AI chatbot for WordPress built on OpenAI Assistants, with AI chat agents for support, FAQs and visitor questions. BuddyBot 2.0 is a complete rebuild with a different purpose: an AI assistant that helps you improve the content you already have. The old chat assistant, its shortcodes and its blocks are removed. Your old BuddyBot settings stay in the database and are left untouched.

== Installation ==

1. Upload the `buddybot-ai-custom-ai-assistant-and-chat-agent` folder to the `/wp-content/plugins/` directory, or install the plugin from Plugins > Add New.
2. Activate the plugin through the Plugins menu in WordPress.
3. Open BuddyBot in the admin menu and follow the setup checklist: read the data use notice, connect Google, connect an AI service and set a budget.
4. Run BuddyBot to get your first suggestions, and review them before anything changes on your site.

== Frequently Asked Questions ==

= What happened to the old BuddyBot chatbot? =
BuddyBot 2.0 is a complete rebuild. The old AI chatbot built on OpenAI Assistants, its shortcodes and its blocks are removed. Your old BuddyBot settings stay in the database, but BuddyBot 2.0 doesn't use them.

= Does BuddyBot publish or change my posts by itself? =
No. You review every suggestion and apply the changes you choose. A revision is saved first, so you can go back. New posts are always created as drafts.

= Which AI providers can I use? =
OpenAI, Anthropic (Claude), Google Gemini, and any OpenAI-compatible service such as OpenRouter or a local Ollama server. You use your own key and pay your provider directly.

= What data is sent to the AI provider? =
Post titles, URLs, excerpts or selected content, search performance numbers for those pages and the instructions BuddyBot writes. Visitor IP addresses, user emails, comments, orders and draft posts are never sent. The consent screen shows exactly what is sent. See the External services section below.

= Do I need Google Search Console? =
Yes. BuddyBot reads your Search Console data, through Site Kit by Google, a Google service account or a CSV upload. Google Analytics is optional.

= Does BuddyBot work with page builders? =
BuddyBot doesn't change builder layouts. It gives you copy-ready text to paste into the builder, and it can still update the SEO title, description and alt text.

= What happens when I uninstall BuddyBot? =
BuddyBot removes its secrets, caches and scheduled events. To remove everything else (its tables, settings and post meta), run `wp option update bbai_delete_data_on_uninstall 1` before you delete the plugin. To do it without deleting the plugin, set that option and then run `wp bbai purge --yes`. Data left by BuddyBot 1.x is never touched.

= Can I turn BuddyBot off without deactivating it? =
Yes. Define `BBAI_DISABLE` as true in wp-config.php, or return false from the `bbai_enabled` filter.

== Screenshots ==

1. The setup checklist.
2. The overview with opportunities and the plan meter.
3. The review workspace with a suggestion and its changes.
4. Results: how applied changes performed.
5. Settings: connections, budget and plan.
6. Logs and health.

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

== Upgrade Notice ==

= 2.0.0 =
BuddyBot 2.0 is a complete rebuild. The old chatbot, its shortcodes and its blocks are removed. Your old BuddyBot settings stay in the database, untouched. Read the changelog before you update.

== Changelog ==

= 2.0.0 =
* New: BuddyBot is rebuilt from scratch as an AI assistant for your content. It reads your Search Console data and suggests improvements to your posts and pages.
* New: a review workspace where you accept or reject each change, with the reason and the evidence for every suggestion. Nothing changes on your site without your approval.
* New: connect OpenAI, Anthropic (Claude), Google Gemini or an OpenAI-compatible service with your own key.
* New: budget limits per run, per day and per month, estimates before a run starts, and a token ledger.
* New: results measured after you apply a change, history, guided setup, page tours, notifications, logs and a health check.
* New: plans. The free plan covers the core workflow. Paid plans add detectors, more than one AI provider, webhook notifications and client reports.
* New: WP-CLI commands, a REST API and WordPress Abilities for developers.
* Hardened: data handling, permissions and secret storage.
* Removed: the old chat assistant, its shortcodes and its blocks. Old BuddyBot settings and tables are left untouched.

