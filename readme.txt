=== BuddyBot AI - SEO Content Automation ===
Contributors: buddybot
Tags: AI, SEO, OpenAI, Anthropic, content
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Content suggestions from your Search Console data, with your own AI key. Nothing is applied without admin approval. New posts are always drafts.

== Description ==

**Major change in 2.0:** BuddyBot 2.0 replaces the chatbot with an AI content advisor. Shortcodes and the chat block stop working. Back up your site and read the announcement before updating.

[BuddyBot](https://getbuddybot.com) is an AI content advisor for your WordPress site. It reads your Google Search Console data, compares it with your posts and pages, and suggests what to improve. Each suggestion comes with the reason behind it and the Google numbers that triggered it. Nothing is applied or published without an administrator's approval: you review every suggestion and decide what to apply. New posts are always saved as drafts.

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

BuddyBot has a free plan. Paid plans (Plus, Pro and Agency) add more detectors, more than one AI provider, webhook notifications and client reports. All plans run on your own AI key; plans differ by features. Your AI provider bill is separate and goes to your provider, not to BuddyBot.
<!-- [OWNER APPROVAL: Manvir] Prices and the Pro trial offer are not approved for public display. Do not add them until he approves. -->

= BuddyBot 2.0 and the earlier chatbot =

Earlier versions of BuddyBot (1.x) were an AI chatbot for WordPress built on OpenAI Assistants, with AI chat agents for support, FAQs and visitor questions. BuddyBot 2.0 is a complete rebuild with a different purpose: an AI content advisor that helps you improve the content you already have. The chatbot is gone. The old chat assistant, its shortcodes and its blocks are removed. Your old BuddyBot settings stay in the database and are left untouched.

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
BuddyBot removes its secrets, caches and scheduled events. To remove everything else (its tables, settings and post meta), open BuddyBot > Settings > Plan and licence and tick "Delete all BuddyBot data when the plugin is deleted" before you delete the plugin. You can also run `wp option update bbai_delete_data_on_uninstall 1` instead. To do it without deleting the plugin, turn that setting on and then run `wp bbai purge --yes`. Data left by BuddyBot 1.x is never touched.

= Can I turn BuddyBot off without deactivating it? =
Yes. Define `BBAI_DISABLE` as true in wp-config.php, or return false from the `bbai_enabled` filter.

= Which licence does BuddyBot use, and what does it bundle? =
BuddyBot is GPLv2 or later. It bundles GPL-compatible libraries: the Freemius SDK 2.13.5 (GPLv3) and webpack helpers (MIT). `THIRD-PARTY.txt` in the plugin folder lists each one.

== Screenshots ==

1. The setup checklist.
2. The overview with opportunities and your plan.
3. The review workspace with a suggestion and its changes.
4. Results: how applied changes performed.
5. Settings: connections, budget and plan.
6. Logs and health.

== External services ==

BuddyBot is optional. It makes no external requests until a site administrator accepts the consent screen and connects a service. Nothing is sent on activation, on upgrade or on uninstall. You choose which of the services below to use.

When BuddyBot sends post text to an AI service, it sends post titles, URLs, excerpts or selected post content (depending on the "what to send" setting), search performance numbers for those pages and the instructions BuddyBot writes. Your API key is sent in the request header. Comments, visitor data such as IP addresses, user accounts and emails, orders, and draft and private posts are not sent.

= Anthropic (Claude API) =
* What it is: an AI service that analyses your posts and drafts suggested edits, when you connect an Anthropic API key.
* What is sent: the data described above, to api.anthropic.com.
* When: only after you accept the consent screen and connect the key, when you click Test connection, Run or Regenerate, or when a scheduled run you turned on starts.
* Service: https://www.anthropic.com
* Terms: https://www.anthropic.com/legal/commercial-terms
* Privacy: https://www.anthropic.com/legal/privacy

= OpenAI API =
* What it is: an AI service that analyses your posts and drafts suggested edits, when you connect an OpenAI API key.
* What is sent: the data described above, to api.openai.com.
* When: only after you accept the consent screen and connect the key, when you click Test connection, Run or Regenerate, or when a scheduled run you turned on starts.
* Service: https://openai.com/api/
* Terms: https://openai.com/policies/business-terms/
* Privacy: https://openai.com/policies/privacy-policy/

= Google Gemini API =
* What it is: an AI service that analyses your posts and drafts suggested edits, when you connect a Google Gemini API key. Use a key from an account with billing turned on: Google may use data sent with free-tier keys to improve its products.
* What is sent: the data described above, to generativelanguage.googleapis.com.
* When: only after you accept the consent screen and connect the key, when you click Test connection, Run or Regenerate, or when a scheduled run you turned on starts.
* Service: https://ai.google.dev
* Terms: https://ai.google.dev/gemini-api/terms
* Privacy: https://policies.google.com/privacy

= An OpenAI-compatible service you configure (for example OpenRouter, Groq or a local Ollama server) =
* What it is: any AI service that accepts OpenAI-style requests, at the address you enter yourself.
* What is sent: the data described above, to the address you enter, together with your API key and any extra headers you add. BuddyBot can't list the terms of an address you choose, so check the terms and privacy policy of that service. A local server receives the data on your own network only.
* When: only after you accept the consent screen and save the address, when you click Test connection, Run or Regenerate, or when a scheduled run you turned on starts.
* Terms and privacy: the terms and privacy policy of the service you use apply.

= WordPress AI Client and Connectors (WordPress 7.0 and later, optional) =
* What it is: the AI connection built into WordPress, if you choose it instead of a key in BuddyBot.
* What is sent: the data described above, to the provider you connected under Settings > Connectors. BuddyBot makes no request of its own to that provider.
* When: only after you accept the consent screen and choose this connection, and only when a run or test starts.
* Terms and privacy: the terms and privacy policy of the service you use apply.

= Google Search Console API and Google Analytics Data API =
* What it is: Google services that provide search and traffic numbers for your own site.
* What is sent: your Google authorisation (through Site Kit by Google or a service account you provide) and a request for report data for your own site. When you use a service account, BuddyBot sends a signed token request to oauth2.googleapis.com and report requests to www.googleapis.com (Search Console), analyticsdata.googleapis.com and analyticsadmin.googleapis.com (Google Analytics). No post content is sent to Google by this feature. Site Kit calls run inside WordPress, and Site Kit talks to Google under its own disclosure. CSV upload makes no external request.
* When: only after you accept the consent screen and connect Google, when you click Connect or Refresh data, or when a scheduled refresh you turned on runs.
* Service: https://developers.google.com/webmaster-tools
* Terms: https://developers.google.com/terms
* Privacy: https://policies.google.com/privacy

= Freemius (licensing and optional usage data) =
* What it is: the licensing service BuddyBot uses for its plans. The Freemius SDK is included in the plugin.
* What is sent: nothing, until you opt in on the Freemius screen or enter a licence key. After that: your site address, the WordPress, PHP and BuddyBot versions, and the licence key when you activate or check a licence. Your name and email address are sent only if you opt in. If you skip the opt-in, nothing is sent. If you submit the feedback form shown when you deactivate the plugin, your answer is sent.
* When: when you opt in, activate or check a licence, change plan, or deactivate the plugin and submit the feedback form, and in the daily licence check after you have opted in or activated a licence.
* Service: https://freemius.com
* Terms: https://freemius.com/terms/
* Privacy: https://freemius.com/privacy/

== Source code ==

The admin screens are built from the readable source shipped in `app/Advisor/assets/src/`. To rebuild the compiled files in `app/Advisor/assets/build/`:

`cd app/Advisor/assets && npm ci && npm run build`

== Upgrade Notice ==

= 2.0.0 =
Major change: 2.0 replaces the chatbot with an AI content advisor. Shortcodes and the chat block stop working. Back up and read the announcement before updating.

== Changelog ==

= 2.0.0 =
* New: BuddyBot is rebuilt from scratch as an AI content advisor. It reads your Search Console data and suggests improvements to your posts and pages.
* New: a review workspace where you accept or reject each change, with the reason and the evidence for every suggestion. Nothing changes on your site without your approval.
* New: connect OpenAI, Anthropic (Claude), Google Gemini or an OpenAI-compatible service with your own key.
* New: budget limits per run, per day and per month, estimates before a run starts, and a token ledger.
* New: results measured after you apply a change, history, guided setup, page tours, notifications, logs and a health check.
* New: plans. The free plan covers the core workflow. Paid plans add detectors, more than one AI provider, webhook notifications and client reports.
* Changed: BuddyBot 2.0 needs PHP 8.2 or newer and WordPress 6.6 or newer. Suggestions per run and Days to keep history are settings on every plan.
* New: WP-CLI commands, a REST API and WordPress Abilities for developers.
* Hardened: data handling, permissions and secret storage.
* Removed: the old chat assistant, its shortcodes and its blocks. Old BuddyBot settings and tables are left untouched.

