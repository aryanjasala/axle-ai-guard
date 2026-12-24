=== Axle AI Guard ===
Contributors: aryanjasala
Tags: ai, ai client, budget, privacy, kill switch
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See and control every AI call your plugins make: what it cost, what site data it carried, budgets, rate limits, data rules and a kill switch.

== Description ==

Since WordPress 7.0, any plugin can call an AI provider through the WordPress AI Client, using the API key you saved under Settings > Connectors. That is handy. It also means a chatbot on the front end, an SEO tool in a cron job and a helper you forgot about all spend from the same key, and you cannot see which one sent what.

Axle AI Guard sits between those plugins and the provider. It logs every call, adds up what it costs, stops personal data from leaving the site, and gives you budgets, rate limits and a kill switch.

Part of Axle by AryanX, a family of plugins for running WordPress sites safely.

**Data rules:**

* Detectors for emails of registered users, any email address, phone numbers, IP addresses, payment card numbers (with the Luhn check), password hashes, WordPress salts and keys, connector API keys and other secret options, plus your own strings and regular expressions.
* Each detector is off, log, redact or block. By default user emails are redacted, and password hashes, salts and API keys are blocked. The rest are logged.
* Redact replaces the value with a placeholder in the request body before it leaves the site, for OpenAI, Anthropic and Google request formats. No map back to the original value is kept.
* Test a rule against recent calls: pick a detector and a mode and see how many of the last days' calls it would have blocked or redacted, and from which plugins, before you switch it on. One click switches the rule and one click switches it back. Budgets can be tested the same way.
* Try your rules: paste text, pick a plugin and a context, and see every match marked and labelled, the outcome (sent as it is, sent redacted, blocked) and the rule that decided. The text is never stored and never sent anywhere.

**Budgets and limits:**

* Daily and monthly budgets in tokens and in money, for the whole site and per plugin. An alert at 80% (you pick the share), a block at 100%.
* A forecast says when each monthly budget runs out at the pace of the last 7 days, for the site and per plugin, with one alert a month.
* Rate limits per plugin (60 calls a minute), per logged-in user (20), per visitor IP address (5, so a chatbot or a form cannot become a free AI proxy; behind a proxy, name the header in wp-config.php, see the reference) and for the site (120).
* Allowed contexts (front end, wp-admin, REST, Ajax, cron, WP-CLI), providers, models and roles, per plugin or for the site.

**Usage per user and role:**

* Users and roles shows who triggered the AI calls, with calls, blocked calls, tokens and cost, for today, the last 7 or 30 days, this month or last month.
* Cost is listed per currency. Each user counts under their first role, so the role totals add up to the site total.
* Download it as CSV. The file has login names and no email addresses. Only people with the AI Guard capability can see or download it.

**Tell the person, and let them ask for more:**

* When a signed-in person's AI call is blocked by a budget, a rate limit or a rule, the block editor and wp-admin show why in plain words, with an Ask for more button. They never see amounts, limits or anyone else's usage.
* You get the request on the Overview screen. Allow for today gives that person a number of calls (20 by default) until the end of the day (site time zone). It is counted in the same atomic counters as everything else, so a burst of parallel calls cannot use more than you gave. Undo ends it.
* An allowance never passes a kill switch, plugin approval or a data rule.

**Kill switches:**

* For the whole site, one plugin, one provider or one context, from the screen, WP-CLI or the `AXLE_AI_GUARD_KILL` constant in wp-config.php. On multisite, a network switch.
* Reuse an identical answer: opt a plugin in and the same request from it, for the same person, within a set time is answered from a stored copy. The provider is not called, budgets are not charged and the log shows what it saved, and the Overview adds up the answers reused and the cost saved this month. Never for calls with files or personal data found by a data rule. One button forgets every stored answer.
* Runaway protection learns how many calls each plugin makes in a normal hour. A plugin that makes ten times that (and at least 100 in an hour) is paused on its own on new installs, or flagged on existing ones, you get an alert, and one click resumes it, with or without a higher limit.
* Optional auto-trip when the monthly money budget is reached, or when too many calls fail in 5 minutes.
* While a switch is on, or a runaway is flagged, administrators see a notice and "AI is off" (or "AI warning") in the toolbar, also on phones.

**What was sent, and what it cost:**

* Every call: which plugin made it (and the file it was traced to), context, user, provider, model, tokens, estimated cost, duration, HTTP status and bytes.
* A data profile instead of the prompt: message count, characters per role, attached file types and sizes, what the detectors found and what was done. Previews and a full redacted prompt store are there for debugging, off by default.
* Costs come from a price table per provider and model that ships with list prices. You can edit it, export and import it as JSON, undo the last change, and models with no price are flagged with a link to add one.

**Callers:**

* A plugin making its first AI call is allowed with an alert by default. You can allow silently, or block new plugins until you approve them.

Alerts go by email and, if you set one, to a webhook (JSON, for Slack or anything else), at most once an hour per event and subject.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

= Why WordPress 7.0 =

The WordPress AI Client, its `wp_ai_client_prevent_prompt` filter and its before and after events arrived in WordPress 7.0. On an older WordPress there is nothing to guard, so the plugin deactivates itself and says why.

= How it works, and its limits =

The checks that need no model (kill switches, approvals, contexts, roles, used-up budgets, rate limits) run in the `wp_ai_client_prevent_prompt` filter, and the caller gets the usual `prompt_prevented` error. Checks that need the model or the messages (provider and model lists, estimated size, data rules in block mode) run in the `wp_ai_client_before_generate_result` event. Core has no clean way to stop a call there, so the plugin throws an exception that core turns into a `prompt_builder_error`. The `axle_ai_guard_block_in_before_event` filter turns that off.

* Core does not say which plugin made a call. The plugin walks the call stack and takes the first plugin, theme or must-use plugin file. A shared library shows up as the plugin it lives in. The Calls screen shows the file it used.
* Redaction works for providers that send through the AI Client's HTTP transport. A provider with its own transport can be blocked but not redacted; Site Health tells you when it sees one.
* Files sent with a prompt (images, PDFs, audio) are not scanned. You can block calls with files per plugin.
* Budgets are checked before a call. A call that is already running can go past a hard limit by its own size.
* Plugins with their own keys often skip the AI Client and use the WordPress HTTP API. Those direct calls can be watched and counted, or held to your budgets, rate limits, model lists and data rules. New installs start by watching; an update keeps your setting. Calls made with cURL or Guzzle directly, and providers that are not on the list of known hosts, cannot be seen.
* Data rules on a direct call rewrite a JSON body. When a redact rule matches and the body cannot be rewritten, the call is blocked instead of sent.
* If the guard itself fails, calls go through and an admin notice says so. The `axle_ai_guard_fail_closed` filter blocks instead.

= WP-CLI =

* `wp axle-ai-guard usage [--period=day|month] [--by=plugin|provider|model|user]` and `calls`, `call <id>` read the log.
* `wp axle-ai-guard kill [--plugin=<caller>] [--provider=<id>] [--from=<context>]` and `resume [--all]` work the switches.
* `wp axle-ai-guard budget set global --monthly-cost=50`, `limit set plugin:<caller> --per-minute=10`, `rules list|set|test`, `runaway status|resume`, `user-usage [--period=<period>] [--by=user|role]`, `prices list|set|reset|undo|export|import|missing|recalc`, `callers`, `approve`, `deny`, `settings` and `prune` cover the rest.

= For developers =

Every default, limit, list and message has a filter, and every call, block, redaction, alert and switch fires an action. The final decision for each call goes through `axle_ai_guard_policy`. The full list is in [the reference](https://github.com/aryanjasala/axle-ai-guard/blob/main/docs/REFERENCE.md).

= Privacy =

The log stores user IDs, and for visitors who are not logged in an anonymised IP address. Prompt text is not stored unless you turn on previews or the prompt store, and stored text has every detector finding redacted. Calls are kept for 90 days, usage totals for 400 days and stored prompts for 7 days. The plugin takes part in Tools > Export Personal Data and Tools > Erase Personal Data, and adds suggested text to Settings > Privacy. The Users and roles report reads the log, so someone who is erased moves to the No user row.

== External services ==

The plugin itself sends nothing anywhere, with one exception: if you enter an alert webhook URL, each alert is sent to that URL as JSON (event, subject, message, site address, time and details such as the budget numbers). Nothing is sent when the field is empty. The service behind the URL is yours to choose; its terms and privacy policy apply.

== Frequently Asked Questions ==

= Does it work with every AI plugin? =

With every plugin that uses the WordPress AI Client, which is what WordPress 7.0 provides. Plugins with their own HTTP code to a provider are covered too when they use the WordPress HTTP API: the Overview lists them, shows what your limits would have stopped in the last 7 days, and applies them with one button. Plugins that use cURL or Guzzle directly cannot be seen.

= How exact are the costs? =

They are estimates: tokens times the price table. The table ships with list prices dated on the Prices screen. Check them against your provider and edit them; "Recalculate the last 30 days" applies new prices to the log.

= What does a blocked plugin see? =

A `WP_Error`, as it would for any failed AI call. `prompt_prevented` (503) for kill switches, approvals, contexts, roles, used-up budgets and rate limits, and `prompt_builder_error` (500) with a message that names the rule for data rules, model rules and estimated budgets.

= Behind a proxy, every visitor shares one limit. What do I do? =

The visitor limit uses the address that connected to the web server. A forwarded header such as `X-Forwarded-For` is never trusted unless you name it: `define( 'AXLE_AI_GUARD_IP_HEADER', 'HTTP_CF_CONNECTING_IP' );` in wp-config.php, and optionally `AXLE_AI_GUARD_TRUSTED_PROXIES` with the proxy addresses. The `axle_ai_guard_visitor_ip` filter has the last word.

= Can an AI agent turn the guard off? =

No. Agents get abilities to read usage, calls, limits and runaway status, and test the data rules. Every ability only reads. None changes a kill switch or a plugin's pause, raises a budget, loosens a rule or allows a person for today. Only a person in wp-admin or on WP-CLI can.

= Does it work with the official AI plugin? =

Yes. Its request logging and AI Guard both work, side by side; Site Health notes the double logging. If its Connector Approval experiment is on, approve connectors there and set AI Guard's new-plugin default to allow or alert.

= Does it work on multisite? =

Yes, per site: each site has its own log, budgets and rules. Network Admin has a network kill switch, one monthly budget for the whole network with an optional share per site, and a usage summary per site.

== Screenshots ==

1. Overview: usage today and this month, each plugin with its budget and kill switch, providers, models and recent blocks.
2. Calls: every AI call with caller, status, model, tokens and cost.
3. Call details: the file the call was traced to, the data profile, what was found and redacted, tokens, cost and timing.
4. Budgets and limits per plugin: tokens and money, rate limits, contexts, providers, models and roles.
5. Data rules with Try your rules: each match marked and labelled, the outcome and the rule that decided.
6. Prices per provider and model, editable, with the date they are from.
7. A blocked call in the block editor: the reason in plain words, with Ask for more.
8. The request on the Overview screen, with Allow for today.

== Changelog ==

= 1.3.0 =
* Fix: drop a deleted site's tables on multisite
* New: apply limits to plugins that call AI directly

= 1.2.1 =
* Fix: check the nonce before the capability on admin forms
* Fix: print call IDs for calls --format=ids

= 1.2.0 =
* New: show answers reused and cost saved on the Overview
* Fix: escape admin output where it is printed
* Fix: show AI Guard notices only on its own screen
* Fix: remove the ability that switches AI off
* New: reuse an identical AI answer for plugins that opt in
* New: test a data rule or a budget against recent calls
* Fix: drop a staged call that never reached its before event
* Fix: page the network usage table and create tables on every site
* Fix: tell anonymous visitors apart in the AI rate limit
* Fix: run daily and monthly counters on site time
* New: one monthly AI budget for a whole network
* Fix: watch connector hosts from their real data
* Fix: stop two access requests at once from overwriting each other
* Fix: keep empty JSON objects when redacting a request body
* Fix: hold the estimate of a running call against budgets

= 1.1.0 =
* New: wrap long code values on small screens and prefix the UI asset handles

= 1.0.1 =
* Fix: pick the request context in WP-CLI with --from
* Fix: support WordPress 7.2

= 1.0.0 =
* First release.
