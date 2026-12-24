# Reference

## Call checks

The WordPress AI Client gives a plugin two places to act on a call, and neither is complete. Axle AI Guard uses both, plus the HTTP transport.

1. **`wp_supports_ai`** (priority 1000). Off while the global switch, the network switch, the `AXLE_AI_GUARD_KILL` constant or the switch for the current context is on. Every `is_supported_*()` call then says no, so features hide themselves. A real generation in that state is logged as blocked.
2. **`wp_ai_client_prevent_prompt`** (priority 1000). The caller, context and user are known, the prompt and model are not. Checks, in order: kill switches, caller approval, allowed contexts, allowed roles, budgets already used up, rate limits. A block here gives the caller `WP_Error( 'prompt_prevented', 503 )`. Support checks (`is_supported_*`) only see the kill switches and caller approval, and are not logged or counted.
3. **`wp_ai_client_before_generate_result`** (priority 1000). Provider, model and messages are known. Checks: the provider kill switch, allowed providers and models, the estimated size against the budgets, file attachments, and data rules in block mode. A pending row is written with the data profile. A block here throws `AryanX\Axle\AiGuard\BlockedException`; core turns it into `WP_Error( 'prompt_builder_error', 500 )` with a message that names the rule.
4. **The transport decorator.** Installed on `init` with `AiClient::defaultRegistry()->setHttpTransporter()`, around whatever transport is there, so it chains with other decorators. It redacts data rules in redact mode from the JSON body, and records the request and response size, the HTTP status and failures.
5. **`wp_ai_client_after_generate_result`**. Tokens from the result, cost from the price table, the row to `ok`, the counters updated, budget alerts.
6. **`shutdown`**. A row still pending becomes `error` (`incomplete`).

Direct SDK use (`WordPress\AiClient\AiClient::prompt()`) skips step 2; step 3 then runs its checks too. WordPress 7.2 embeddings go through the same steps through `wp_ai_client_prevent_embedding` and the embedding events, logged with path `embedding`.

**Direct calls**, the ones that skip the AI Client, have their own section below.

**Failing open.** If the guard's tables are missing or a check throws, the call goes through and a notice says the guard is degraded. `axle_ai_guard_fail_closed` blocks instead.

## Direct calls

A request sent with the WordPress HTTP API to a known provider host, not through the AI Client transport. The **Direct calls** setting (`direct_monitoring`) has three values:

| Value | What happens |
| --- | --- |
| `off` | The request is left alone |
| `watch` | Logged with path `direct` and counted. Only the kill switches and caller approval stop it |
| `enforce` | The same checks in the same order as an AI Client call: kill switch, caller approval, contexts and roles, used-up budgets, rate limits, model list, estimate against the budgets, data rules, budget reservation |

New installs start at `watch`. An update keeps what you had, and the old "on" becomes `watch`. The Overview has **Apply my limits to them too**, which first shows what the last 7 days would have stopped. `wp axle-ai-guard replay direct` prints the same. It covers caller approval, contexts, model lists, budgets and rate limits. Data rules cannot be replayed, because the text of a watched call is never scanned.

Known hosts: `api.openai.com`, `api.anthropic.com`, `generativelanguage.googleapis.com`, `api.mistral.ai`, `api.groq.com`, `api.deepseek.com`, `api.x.ai`, `openrouter.ai/api`, `*.openai.azure.com`, the hosts connectors expose and whatever `axle_ai_guard_provider_hosts` adds.

A blocked request returns `WP_Error( 'axle_ai_guard_blocked' )` with `status` 503 and the `rule` in its data, and nothing is sent.

**Estimate.** Characters of the text in the body / 4, plus the output limit (`max_tokens`, `max_completion_tokens`, `max_output_tokens` or `generationConfig.maxOutputTokens`, times `n` or `candidateCount`). It is held against the budgets while the request runs and replaced by the real size from the answer. An answer with no token counts is estimated and marked so. Images, audio and video with no token counts are counted as calls only.

**Redaction** happens in `http_request_args`, so only a JSON string body can be rewritten. After the rewrite every string in the body is checked again. The request is blocked, not sent, when a redact rule still matches (a field no rewriter knows, tool call arguments, a form or multipart body, an uploaded text file) or when the body cannot be read while a rule could apply (compressed or binary bytes, JSON lines).

Not counted: requests that only read (a GET with no body, such as the list of models), and requests another plugin answers itself from `pre_http_request`.

## Runaway protection and forecast

Every finished call adds one to the caller's bucket for the current hour (one upsert, no extra read). Every 10th call, and when the caller reaches its floor, the hour is compared with the caller's baseline: the average of its active hours in the last 7 days, not counting this one. A caller is a **runaway** when its calls reach the larger of the floor (100 calls, or what "Resume and raise the limit" set) and 10 times its baseline, or when its spend reaches the larger of 5 currency units and 10 times its baseline spend. A new or quiet caller has no baseline, so only the floor applies.

Modes: **Off**, **Alert only** (the default for installs that existed before this feature) and **Pause** (the default for new installs). Pause switches only that caller off, through its kill switch. Alert and a notice on every admin screen follow in both modes, with **Resume**, **Resume and raise the limit** (the floor becomes twice what ran away) or **Dismiss**. WordPress itself (`core`) and callers on the `axle_ai_guard_runaway_exempt` list are never flagged. Turning the caller's switch on by hand also closes its event.

The **forecast** takes the average daily use of the last 7 days and says when each monthly budget (site and plugins that have one) runs out. A daily job alerts once per month and budget when that day falls before the month ends. Hour counters are kept for 8 days.

## Test a rule against recent calls

On Data rules, **Test a rule against recent calls** takes a detector, a mode (log, redact or block) and a number of days (1 to 30, default 7), and says what that mode would have done to the calls already in the log: "This rule would have blocked 14 of 612 calls in the last 7 days, from 3 plugins", with the plugins, their counts and the latest calls. Nothing is changed and nothing is sent. A button then switches the detector to that mode, and the card keeps a button that switches it back (for a week).

The log keeps which rules found something and how many matches, never the text, so a data rule can only be replayed for calls made while it was on (log, redact or block). Calls made while it was off count as not matching, and the card says so when the detector is off now. Calls with no record of what they carried (blocked before the scan, too large to scan, made by an older version) are counted separately and left out. A window with more than 5,000 calls is cut (`axle_ai_guard_replay_max_calls`) and says so.

On Budgets and limits, **Test a budget against recent days** takes a limit and an amount and lists the days it would have been used up, from the day counters (a monthly limit shows the day the month's total passed it). It shows days, not calls: the counters keep no per-call times.

Rate limits are not replayed: the minute counters are deleted within the hour.

## Try your rules

On Data rules, paste text, pick a plugin and a context, and see the text with every match marked and labelled with its detector and mode, the outcome (sent as it is, sent redacted, blocked) and the rule that decided. It runs the live detection path (`Guard::data_check()`, so `axle_ai_guard_policy` applies too). The text is posted to the page and answered in the same request: it is not stored and not sent anywhere.

## Reuse an identical answer

On Budgets and limits, a plugin can opt in with **Reuse identical answers for (minutes)**. While that time lasts, the same request from that plugin for the same person (the same provider, model and body) is answered from a stored copy: the provider is not called, nothing is counted against budgets, and the call log shows "reused, saved" with the tokens and cost the first call had. Calls with files, calls where a data rule found something and calls that failed are never stored. Stored answers are kept in transients for that time only, never longer than a week, and **Forget every stored answer** (or `wp axle-ai-guard reuse clear`) ends them at once. Erasing a person through the privacy tools forgets them too. Reuse is off for every plugin until you turn it on.

## Callers

Core passes no caller, so the plugin walks the backtrace and takes the first frame outside WordPress core and outside this plugin. The caller key is the plugin folder (`chatbot`), `mu:<name>` for a must-use plugin, `theme:<slug>`, `core` or `unknown`. A shared library inside one plugin, used by another, shows up as the first one. The file and line it used are stored and shown in the call details. `axle_ai_guard_caller` overrides it.

A caller seen for the first time is handled by the **new caller** setting: allow, alert (allow and send an alert, the default) or deny (block until approved on Budgets and limits, or with `wp axle-ai-guard approve <caller>`).

## Data rules

| ID | Finds | Default |
| --- | --- | --- |
| `user_email` | Email addresses that belong to a user of the site (each looked up with `email_exists()`, no user list is loaded) | redact |
| `email` | Any email address | log |
| `phone` | 8 to 15 digits with a + or separators | log |
| `ip` | IPv4 and IPv6 addresses | log |
| `card` | 13 to 19 digits that pass the Luhn check | log |
| `password_hash` | phpass (`$P$`), WordPress bcrypt (`$wp$2y$`), bcrypt and Argon2 hashes | block |
| `salts` | The values of the eight salts and keys in wp-config.php | block |
| `secrets` | The values of connector API key options and `axle_ai_guard_secret_option_names` | block |
| `custom-N` | Your strings (any case) and regular expressions | your choice |

Modes: **off**, **log** (counted in the profile), **redact** (replaced with `[redacted:<id>]` in the request body; the original is not kept anywhere), **block** (the call stops before any request). Matching runs on the user, model and tool messages and the system instruction, up to 200 KB per call (`axle_ai_guard_max_scan_bytes`); above it, a call is blocked when any rule is in block mode. Files are never scanned; block them per plugin.

Redaction rewrites the JSON body for three formats: OpenAI (`messages[].content`, `input`, `instructions`), Anthropic (`system`, `messages[].content`) and Google (`contents[].parts[].text`, `systemInstruction`). Other bodies get every string under `content`, `text`, `system`, `input`, `prompt` and `instructions` redacted. Add a format with `axle_ai_guard_provider_body_rewriters`.

## Budgets, rate limits and costs

- Budgets per subject (`global`, `plugin:<caller>`): tokens per day and month, money per day and month. Days and months follow the site time zone (`axle_ai_guard_period_timezone`), and so does Allow for today. Money is stored as integer micro-units of the site currency (1 USD = 1,000,000).
- Before a call: blocked when a budget is already used up (prevent filter), or when usage plus the estimate goes past it (before event). The estimate is characters / 4 plus the max output tokens when the caller set them (`axle_ai_guard_token_estimator`).
- After a call: counters go up with `INSERT ... ON DUPLICATE KEY UPDATE x = x + n`, so parallel requests never lose a count. Crossing the soft share (80%) and the limit each fire an action and an alert. While a call runs, its estimated size is held on the counters, so calls at the same time cannot all pass the same remaining budget; the hold is replaced by the real size when the call ends or fails (`axle_ai_guard_reserve_estimate` turns it off). A call can still go past a limit by the gap between its estimate and its real size.
- Rate limits count calls per minute: global 120, per caller 60, per logged-in user 20, per anonymous visitor 5. 0 is off. A visitor who is not logged in is counted under a salted hash of the full address (never the anonymised /24 the call log shows). Behind a proxy or CDN, name the header with `AXLE_AI_GUARD_IP_HEADER` and list the proxies in `AXLE_AI_GUARD_TRUSTED_PROXIES`, or every visitor shares one limit; Site Health warns when the server only sees a private or proxy address. Buckets live in the object cache when it is persistent, else in the usage table (rows older than an hour are pruned).
- Cost = prompt tokens x input price + completion tokens x output price + thought tokens x thought price, per million. The price table ships with list prices; keys ending in `*` match every model id that starts with the rest, and the longest match wins.

### One budget for a network

On multisite, **Network Admin > Settings > AI Guard** has a **Network budget**: money and tokens per month for the whole network, and an optional share, the most one site may use as a percent of the budget. A site that has used its share is stopped, and the other sites keep running. When the whole network passes the budget every site is stopped. The screen shows what is used and what is left. The network total is one counter on the main site, written next to each site's own counter, and nothing extra is read or written until a network budget is set. Money is in the currency of the main site. A soft alert goes out once a month when the network passes 80 percent. `wp axle-ai-guard network-budget` shows or sets it.

## Usage per user and role

**Tools > AI Guard > Users and roles** shows who triggered the AI calls, for today, the last 7 days, the last 30 days, this month or last month (UTC). It reads the call log, so every call keeps the currency it was priced in: cost is listed per currency and never added across currencies.

- Calls are the calls that ran. Blocked calls are counted in their own column.
- Each user counts under their first role, as they have it now, so the role totals add up to the site total. Change that with `axle_ai_guard_user_report_role`. Calls with no logged-in user (visitors, cron, WP-CLI) are in a **No user** row, deleted users in **Deleted users**.
- **Download users as CSV** and **Download roles as CSV** give one row per user (or role) and currency, with the cost as a plain number. Cells that start with `=`, `+`, `-` or `@` are prefixed with a quote so a spreadsheet does not run them. The file has login names and no email addresses.
- Only people with `axle_ai_guard_manage` (see `axle_ai_guard_capability`) see the tab, download the file or run the ability.
- A person erased through **Tools > Erase Personal Data** has no user on their calls any more, so they move to No user and the totals stay the same.
- The report reads up to 1,000 user and currency groups. A notice says when that cut it short.

## Hooks

### Filters

| Hook | Arguments | Use |
| --- | --- | --- |
| `axle_ai_guard_capability` | `( string $cap )` | Capability for the screens, REST, abilities. Default `axle_ai_guard_manage` |
| `axle_ai_guard_caller` | `( array $guess, array $frames )` | Override who made a call: `type`, `slug`, `file`, `line` |
| `axle_ai_guard_context` | `( string $context )` | admin, front, cron, rest, ajax or cli |
| `axle_ai_guard_policy` | `( array $decision, array $call, string $phase )` | Final allow or block. `$decision` has `allow`, `rule`, `message`; `$phase` is pre, model, estimate or data |
| `axle_ai_guard_network_budget` | `( array $budget )` | The network budget: `monthly_tokens`, `monthly_cost` (micro-units), `share_percent` |
| `axle_ai_guard_network_soft_ratio` | `( float $ratio )` | Share of the network budget at which the alert goes out. Default 0.8 |
| `axle_ai_guard_budget` | `( array $budget, string $subject )` | `daily_tokens`, `monthly_tokens`, `daily_cost`, `monthly_cost` (micro-units); 0 is none |
| `axle_ai_guard_rate_limit` | `( int $limit, string $subject )` | Calls per minute for `global`, `plugin:<caller>`, `user:<id>`, `ip:<hash of the address>` |
| `axle_ai_guard_soft_limit_ratio` | `( float $ratio, string $subject )` | Share of a budget that sends the soft alert. Default 0.8 |
| `axle_ai_guard_token_estimator` | `( int $estimate, int $chars, int $max_tokens, array $call )` | Estimated tokens before a call |
| `axle_ai_guard_prices` | `( array $table )` | Prices per million tokens keyed by `provider/model` |
| `axle_ai_guard_cost` | `( int $cost, string $provider, string $model, array $tokens )` | Cost of a call in micro-units |
| `axle_ai_guard_currency` | `( string $code )` | ISO 4217 code. Default from the settings, USD |
| `axle_ai_guard_detectors` | `( array $detectors )` | Add or change detectors: `label`, `default` mode, `match` callback returning the matched strings |
| `axle_ai_guard_replay_days` | `( int $days )` | Default days a rule or budget is tested against. Default 7, at most 30 |
| `axle_ai_guard_replay_max_calls` | `( int $max )` | Most calls one test reads. Default 5000, 100 to 50000 |
| `axle_ai_guard_rule_mode` | `( string $mode, string $detector, string $caller )` | Mode per detector and caller |
| `axle_ai_guard_secret_option_names` | `( string[] $names )` | Options whose values must never be sent |
| `axle_ai_guard_redact_placeholder` | `( string $placeholder, string $detector )` | Default `[redacted:<detector>]` |
| `axle_ai_guard_provider_body_rewriters` | `( array $rewriters )` | Callables `( array $body, callable $redact ): ?array`, one per body format |
| `axle_ai_guard_provider_hosts` | `( array $hosts )` | Provider id keyed by host, or host and path prefix, for direct calls. A host that starts with `*.` matches every subdomain |
| `axle_ai_guard_direct_mode` | `( string $mode, array $call )` | off, watch or enforce for one direct call. Default the Direct calls setting |
| `axle_ai_guard_direct_estimate` | `( int $tokens, mixed $body, string $provider )` | Estimated tokens of a direct call, held against the budgets while it runs |
| `axle_ai_guard_period_timezone` | `( DateTimeZone|string $zone )` | The time zone of the daily and monthly counters and Allow for today. Default the site time zone. Return `UTC` for the old behaviour |
| `axle_ai_guard_visitor_ip` | `( string $ip, string $context )` | The visitor's address before it is hashed for the per-visitor limit and anonymised for the log. Empty skips the limit |
| `axle_ai_guard_network_sites_per_page` | `( int $per_page )` | Sites per page in the Network Admin usage table. Default 50, 10 to 200 |
| `axle_ai_guard_staged_call_seconds` | `( float $seconds )` | How long a call staged by the prevent filter stays valid for the before event that follows. Default 5 |
| `axle_ai_guard_reserve_estimate` | `( bool $reserve, array $call )` | Whether a running call holds its estimated size against the budgets. Default true |
| `axle_ai_guard_ip_header` | `( string $header )` | `$_SERVER` key of the header that carries the real client address. Default the `AXLE_AI_GUARD_IP_HEADER` constant, else none |
| `axle_ai_guard_trusted_proxies` | `( string[] $proxies )` | Addresses or CIDR ranges allowed to set that header. Default the `AXLE_AI_GUARD_TRUSTED_PROXIES` constant |
| `axle_ai_guard_allowance_calls` | `( int $calls, int $asked )` | Calls "Allow for today" gives. Default 20, between 1 and 1000 |
| `axle_ai_guard_allowance_rules` | `( string[] $rules )` | Rules a grant may pass. Never kill, caller, files or data |
| `axle_ai_guard_wall` | `( array $wall, string $rule, array $caller, array $row )` | The wall data a blocked person gets. Empty shows nothing |
| `axle_ai_guard_wall_message` | `( string $text, string $rule )` | The plain-words reason. Keep it free of amounts |
| `axle_ai_guard_wall_enabled` | `( bool $load )` | Whether the wall script loads for the person |
| `axle_ai_guard_request_retention_days` | `( int $days )` | Days requests for more AI are kept. Default 30 |
| `axle_ai_guard_block_in_before_event` | `( bool $block, array $call )` | `false` lets calls that would be blocked in the before event go ahead, with block-mode data redacted |
| `axle_ai_guard_block_message` | `( string $message, string $rule, array $call )` | What a blocked caller is told |
| `axle_ai_guard_new_caller_default` | `( string $mode, array $caller )` | allow, alert or deny for a caller seen for the first time |
| `axle_ai_guard_store_preview` | `( bool $store, array $call )` | Store the first characters of the prompt, redacted |
| `axle_ai_guard_preview_length` | `( int $length, array $call )` | Default 300 |
| `axle_ai_guard_retention_days` | `( int $days, string $table )` | calls 90, usage 400, prompts 7 |
| `axle_ai_guard_alert_recipients` | `( string[] $emails, string $type )` | Default the setting, else the admin email |
| `axle_ai_guard_alert_throttle` | `( int $seconds, string $type, string $subject )` | Default one hour |
| `axle_ai_guard_webhook_payload` | `( array $payload, string $type )` | The JSON sent to the webhook; empty skips it |
| `axle_ai_guard_autotrip_error_threshold` | `( int $percent )` | Error rate over 5 minutes that switches AI off. Default from the settings, 0 (off) |
| `axle_ai_guard_count_support_checks` | `( bool $count, array $call )` | `true` makes `is_supported_*` calls face every rule |
| `axle_ai_guard_max_scan_bytes` | `( int $bytes, array $call )` | Most prompt text the data rules scan. Default 200 KB |
| `axle_ai_guard_fail_closed` | `( bool $closed, Throwable $error )` | Block calls while the guard itself is failing |
| `axle_ai_guard_runaway_mode` | `( string $mode )` | off, alert or pause. Default from the settings |
| `axle_ai_guard_runaway_multiple` | `( int $multiple, string $caller )` | Times the baseline that counts as a runaway. Default 10 |
| `axle_ai_guard_runaway_min_calls` | `( int $calls, string $caller )` | Fewest calls an hour that can count. Default 100 |
| `axle_ai_guard_runaway_min_cost` | `( int $micros, string $caller )` | Least spend an hour that can count. Default 5 units |
| `axle_ai_guard_runaway_exempt` | `( string[] $callers )` | Callers never paused or flagged. `core` is always on it |
| `axle_ai_guard_runaway_check_every` | `( int $calls )` | Check a caller every this many calls in an hour. Default 10 |
| `axle_ai_guard_forecast_days` | `( int $days )` | Days of use the forecast takes its pace from. Default 7 |
| `axle_ai_guard_forecast` | `( array $forecast, string $subject )` | The forecast of a budget |
| `axle_ai_guard_user_report_periods` | `( array $periods )` | The periods of the usage report: each key has `label`, `since` and `until` (UTC `Y-m-d H:i:s`, until excluded). Invalid ones are dropped |
| `axle_ai_guard_user_report_limit` | `( int $limit )` | Most user and currency groups the report reads. Default 1000, 1 to 5000 |
| `axle_ai_guard_user_report_role` | `( string $role, WP_User $user )` | The role a user counts under. Default their first role |
| `axle_ai_guard_user_report` | `( array $report, string $period )` | The finished report, before the screen, CSV or ability use it |
| `axle_ai_guard_user_report_csv_row` | `( array $row, array $item, string $by )` | One CSV row. `$by` is `user` or `role` |
| `axle_ai_guard_prices_import_max` | `( int $max )` | Most models per import. Default 500 |
| `axle_ai_guard_recalc_seconds` | `( int $seconds )` | Seconds one recalculation request may run. Default 15 |

### Actions

| Hook | Arguments | When |
| --- | --- | --- |
| `axle_ai_guard_answer_reused` | `( int $id, int $saved_cost, array $call )` | A call was answered from a stored answer |
| `axle_ai_guard_reuse_cleared` | none | Every stored answer was forgotten |
| `axle_ai_guard_network_budget_saved` | `( array $budget, int $user_id )` | The network budget was saved |
| `axle_ai_guard_network_budget_soft_reached` | `( string $limit, int $used, int $budget )` | The network passed the soft share of its monthly budget |
| `axle_ai_guard_access_requested` | `( array $request )` | A blocked person asked for more AI |
| `axle_ai_guard_allowance_granted` | `( int $user_id, int $calls, int $by, array $request )` | An admin allowed a person for today |
| `axle_ai_guard_allowance_used` | `( int $user_id, string $rule, int $left, array $call )` | A call went ahead on an allowance |
| `axle_ai_guard_allowance_revoked` | `( int $user_id, int $left, int $by )` | An allowance was ended by hand |
| `axle_ai_guard_call_started` | `( int $id, array $call )` | A call passed every rule and its row is open |
| `axle_ai_guard_call_finished` | `( int $id, array $row, array $call )` | A call finished and was counted |
| `axle_ai_guard_call_failed` | `( int $id, string $code, array $call )` | The provider answered with an error, the request failed, or the call never finished |
| `axle_ai_guard_call_blocked` | `( string $rule, array $caller, array $row )` | A call was blocked |
| `axle_ai_guard_data_redacted` | `( string $detector, int $count, int $id )` | Values were replaced in a request |
| `axle_ai_guard_direct_redacted` | `( array $call, array $counts )` | A direct call is about to go out with values replaced |
| `axle_ai_guard_direct_blocked` | `( array $call, array $block )` | A direct call was blocked before anything was sent |
| `axle_ai_guard_budget_soft_reached` | `( string $subject, string $limit, int $used, int $budget )` | Usage passed the soft share |
| `axle_ai_guard_budget_hard_reached` | `( string $subject, string $limit, int $used, int $budget )` | Usage reached a limit |
| `axle_ai_guard_rate_limited` | `( string $subject, int $limit, array $call )` | A call went over a rate limit |
| `axle_ai_guard_rule_mode_changed` | `( string $detector, string $mode, string $previous, int $user_id )` | A data rule changed mode from the test card, or was switched back |
| `axle_ai_guard_kill_switch_on` | `( string $scope, string $subject, array $info )` | A switch was turned on (scope `network` for the network switch) |
| `axle_ai_guard_kill_switch_off` | `( string $scope, string $subject, int $user_id )` | A switch was turned off |
| `axle_ai_guard_new_caller_seen` | `( array $caller, string $mode )` | A caller made its first call |
| `axle_ai_guard_alert_sent` | `( string $type, string $subject, string $message, string[] $channels )` | An alert went out |
| `axle_ai_guard_logs_pruned` | `( array $counts )` | Old rows were deleted |
| `axle_ai_guard_runaway_detected` | `( array $event )` | A caller was flagged. `$event` has id, caller, at, mode, paused, calls, cost, base_calls, base_cost, multiple, by |
| `axle_ai_guard_runaway_resumed` | `( array $event, bool $raised, int $user_id )` | Someone resumed a flagged caller |
| `axle_ai_guard_user_report_exported` | `( string $by, string $period, int $rows, int $user_id )` | Someone downloaded the usage CSV |
| `axle_ai_guard_forecast_crossed` | `( string $subject, array $forecast )` | A forecast shows a monthly budget running out early. Once a month per budget |
| `axle_ai_guard_prices_saved` | `( array $table )` | The price table was saved or imported |
| `axle_ai_guard_costs_recalculated` | `( array $summary, int $days )` | Costs were recalculated |

`$call` has `path` (client, embedding, direct), `caller`, `context`, `user_id`, `roles`, `ip`, `provider`, `model` and `capability`.

Examples:

```php
// Stop the chatbot on weekends.
add_filter( 'axle_ai_guard_policy', function ( $decision, $call, $phase ) {
	if ( 'pre' === $phase && 'chatbot' === $call['caller']['slug'] && in_array( gmdate( 'N' ), array( '6', '7' ), true ) ) {
		return array( 'allow' => false, 'rule' => 'weekend', 'message' => 'The assistant is off at weekends.' );
	}
	return $decision;
}, 10, 3 );

// Redact German IBANs.
add_filter( 'axle_ai_guard_detectors', function ( $detectors ) {
	$detectors['iban'] = array(
		'label'   => 'IBAN',
		'default' => 'redact',
		'match'   => function ( $text ) {
			return preg_match_all( '/\bDE\d{20}\b/', $text, $m ) ? $m[0] : array();
		},
	);
	return $detectors;
} );

// Post blocked calls to a log service.
add_action( 'axle_ai_guard_call_blocked', function ( $rule, $caller, $row ) {
	error_log( "AI call from {$caller['slug']} blocked by {$rule}" );
}, 10, 3 );
```

### JavaScript (`wp.hooks`, on Tools > AI Guard)

| Hook | Type | Use |
| --- | --- | --- |
| `axleAiGuard.overviewCards` | filter | `( cards )`. The Overview cards, each `{ id, label, value, kind }` with kind `number` or `cost` |
| `axleAiGuard.callColumns` | filter | `( columns )`. Columns of the Calls table, each `{ key, label, render( call ) }` |
| `axleAiGuard.formatCost` | filter | `( text, micros, currency )`. How a cost is shown |
| `axleAiGuard.killSwitchToggled` | action | `( result )`. A switch changed: `{ scope, subject, on, changed }` |

Filters are read when the screen draws, and a filter added later redraws it:

```js
wp.hooks.addFilter( 'axleAiGuard.callColumns', 'my-plugin', ( columns ) => [
	...columns,
	{ key: 'bytes', label: 'Bytes sent', render: ( call ) => String( call.request_bytes ) },
] );
```

## Abilities

Category `axle-ai-guard`, all behind `axle_ai_guard_manage`, all listed for the MCP adapter.

| Ability | Annotations | Input | Output |
| --- | --- | --- | --- |
| `axle-ai-guard/get-usage` | readonly | `period` (day, month), `by` (plugin, provider, model, user) | `total` and `groups` with calls, tokens, cost (micro-units), blocked |
| `axle-ai-guard/get-user-usage` | readonly | `period` (today, 7d, 30d, month, last_month), `by` (user, role) | `totals`, `groups` (users or roles) with calls, blocked, tokens, costs per currency (micro-units), `truncated` |
| `axle-ai-guard/list-calls` | readonly | `status`, `plugin`, `provider`, `model`, `context`, `since`, `limit`, `include_preview` | Calls with their data profile; previews only when asked and stored |
| `axle-ai-guard/get-limits` | readonly | none | Budgets with usage, rate limits, data rule modes, kill switches that are on |
| `axle-ai-guard/test-data-rules` | readonly | `text`, `plugin`, `context` | Findings, the redacted text, whether it would be blocked, the outcome, the deciding rule and where each match is |
| `axle-ai-guard/get-runaway-status` | readonly | none | Mode, each caller's hour against its baseline and limit, open events, month-end forecasts |
| `axle-ai-guard/list-access-requests` | readonly | `status` (open, allowed, dismissed, all) | `requests` with person, rule, plugin, time, status |

Every ability only reads. None pulls or releases a kill switch, raises a budget, loosens a rule or allows a person for today: only a person in wp-admin or on WP-CLI can. Axle Read-Only Mode still allows the readonly ones during a freeze.

## REST API

Routes under `axle-ai-guard/v1`, for the screens, behind the same capability: `GET /calls` (`status`, `plugin`, `provider`, `page`), `GET /calls/<id>` (with the preview and stored prompt), `POST /kill` (`scope`, `subject`, `on`, `reason`), `POST /rules/test` (`text`, `plugin`, `context`), `GET /runaway`, `GET /prices` (the export file), `POST /access-requests` (any signed-in person who was just blocked), `GET /access-requests`, `POST /access-requests/<id>/allow|undo|dismiss` and `DELETE /allowances/<user>`.

## WP-CLI

```sh
wp axle-ai-guard usage [--period=day|month] [--by=plugin|provider|model|user] [--format=<format>]
wp axle-ai-guard user-usage [--period=today|7d|30d|month|last_month] [--by=user|role] [--format=<format>]
wp axle-ai-guard calls [--status=<status>] [--plugin=<caller>] [--provider=<id>] [--since=<date>] [--limit=<n>] [--format=<format>]
wp axle-ai-guard call <id>
wp axle-ai-guard kill [--plugin=<caller>] [--provider=<id>] [--from=<context>] [--reason=<reason>]
wp axle-ai-guard resume [--plugin=<caller>] [--provider=<id>] [--from=<context>] [--all]
wp axle-ai-guard switches [--format=<format>]
wp axle-ai-guard budget list [--format=<format>]
wp axle-ai-guard budget set <global|plugin:caller> [--daily-tokens=<n>] [--monthly-tokens=<n>] [--daily-cost=<amount>] [--monthly-cost=<amount>]
wp axle-ai-guard reuse set <plugin> --minutes=<n>
wp axle-ai-guard reuse clear
wp axle-ai-guard network-budget [--monthly-cost=<amount>] [--monthly-tokens=<n>] [--share=<percent>]
wp axle-ai-guard limit set <global|plugin:caller|plugins|users|ips> --per-minute=<n>
wp axle-ai-guard rules list [--format=<format>]
wp axle-ai-guard rules set <detector> <off|log|redact|block>
wp axle-ai-guard rules test <text|-> [--plugin=<caller>] [--from=<context>]
wp axle-ai-guard replay rule <detector> <log|redact|block> [--days=<n>] [--format=<format>]
wp axle-ai-guard replay budget <global|plugin:caller> <daily_tokens|monthly_tokens|daily_cost|monthly_cost> <amount> [--days=<n>] [--format=<format>]
wp axle-ai-guard replay direct [--days=<n>] [--format=<format>]
wp axle-ai-guard runaway [status|resume <caller>|dismiss <caller>] [--raise-limit] [--format=<format>]
wp axle-ai-guard prices list [--format=<format>]
wp axle-ai-guard prices set <provider/model> --input=<price> --output=<price> [--thought=<price>]
wp axle-ai-guard prices reset
wp axle-ai-guard prices undo
wp axle-ai-guard prices export
wp axle-ai-guard prices import <file|->
wp axle-ai-guard prices missing [--format=<format>]
wp axle-ai-guard prices recalc [--days=30] [--dry-run]
wp axle-ai-guard callers [--format=<format>]
wp axle-ai-guard approve <caller>
wp axle-ai-guard deny <caller>
wp axle-ai-guard settings [list|set <key> <value>]
wp axle-ai-guard prune [--older-than=<days>]
```

With no `--plugin`, `--provider` or `--from`, `kill` and `resume` work the switch for the whole site. `--from` takes the context a call is made from: `admin`, `front`, `cron`, `rest`, `ajax` or `cli`.

`--from` used to be called `--context`, and that never worked: WP-CLI keeps `--context` for itself, to choose how it loads WordPress, and does not pass it on. `kill --context=admin` switched AI off for the whole site, `resume --context=admin` switched the site-wide switch back on, and `rules test --context=admin` tested in the default context. When `--context` is on the command line without `--from`, `kill`, `resume` and `rules test` now stop with an error that names `--from` (`kill` and `resume` still run when `--plugin` or `--provider` says what to work on).

## Data

| Stored | What |
| --- | --- |
| `{prefix}axle_ai_guard_calls` | One row per call: time, duration, status, block rule, path, caller and file, user, context, anonymised visitor IP, provider, model, capability, tokens, estimated flag, cost and currency, request and response bytes, HTTP status, error code, data profile (JSON), preview |
| `{prefix}axle_ai_guard_usage` | Counters per period (`d:2026-10-30`, `m:2026-10`, `h:<hour>` for runaway protection, `n:<minute>` for rate limits) and subject (`global`, `plugin:<caller>`, `provider:<id>`, `user:<id>`, `ip:<address>`): calls, tokens, cost, blocked |
| `{prefix}axle_ai_guard_prompts` | Redacted prompts, only when the prompt store is on, with an expiry |
| `axle_ai_guard_settings` | Settings |
| `axle_ai_guard_policies` | Budgets, rate limits, contexts, providers, models, roles and file blocking per subject |
| `axle_ai_guard_rules` | Data rule modes and custom rules |
| `axle_ai_guard_prices` | The edited price table and its date |
| `axle_ai_guard_kill` | Switches that are on, with who, when and why |
| `axle_ai_guard_runaway` | Runaway events, raised limits and forecast alerts already sent |
| `axle_ai_guard_prices_undo` | The price table before the last change, for Undo |
| `h:<YmdH>` periods in the usage table | Calls and cost per caller per hour, kept 8 days |
| `axle_ai_guard_seen_callers` | Callers and their approval status |
| `axle_ai_guard_db_version` | Schema version |
| `axle_ai_guard_network_kill` (network option) | The network switch |
| `axle_ai_guard_network_budget` (network option) | The network budget |
| `axle_ai_guard_manage` capability | Given to Administrator on activation |
| `axle_ai_guard_cleanup` cron event | Daily clean-up, in batches of 1,000 rows |

Uninstalling removes the tables, options, transients, cron event and capability on every site of a network.

## Privacy

User IDs and anonymised visitor IP addresses are personal data (the per-visitor rate limit uses a salted hash of the full address in a minute counter that is deleted within the hour), as are previews and stored prompts when they are on (redacted). **Tools > Export Personal Data** lists a user's calls; **Tools > Erase Personal Data** removes the user, IP address, preview and stored prompt and keeps the record that a call happened, so totals stay right. The Users and roles report reads the call log, so an erased user moves to No user in it. The Get started card is hidden per user with a user meta value, removed on uninstall. Settings > Privacy gets suggested text. The only outgoing request the plugin makes is the optional alert webhook.

## Limits

- Caller attribution is a best guess from the call stack.
- Blocking once the model is known uses an exception, which core turns into a generic `prompt_builder_error`. The prevent filter cannot pass a reason, so `prompt_prevented` blocks carry core's generic message; the log has the rule.
- Redaction only reaches providers that send through the AI Client transport.
- Images, audio and PDFs are not scanned.
- Streaming is not covered (the AI Client does not stream in 7.1).
- On multisite, site budgets are per site; the network has a kill switch, one monthly budget with an optional share per site, and a summary.
- Prices are a local table, not a live feed.
- Calls made with cURL or Guzzle directly cannot be seen, and neither can providers that are not on the host list.
- A request another plugin sends itself after answering `pre_http_request` is not counted.
- Direct calls watches the provider hosts the plugin knows and the hosts that connectors expose in their own data. A connector that does not expose a host is not watched.
- Runaway protection is per site. It checks every 10th call, so a runaway is caught within 10 calls of the threshold.
