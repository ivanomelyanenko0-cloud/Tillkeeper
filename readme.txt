=== Tillkeeper – AI Agent Approvals & MCP Security for WooCommerce ===
Contributors: lukystile
Tags: mcp, ai agent, woocommerce, abilities api, security
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 1.3.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI agent and MCP security for WooCommerce: log every agent action, and approve before agents delete products or finalise orders.

== Description ==

AI agents such as ChatGPT, Claude or your own bots can now work with a WooCommerce store directly, through the WordPress Abilities API and MCP. WooCommerce itself registers abilities that let an agent **delete products** and **change order statuses** - and they run immediately, with no confirmation.

**[Try the live demo](https://founder.cognitolab.net/tillkeeper-demo/index.html)**: a real WooCommerce store in your browser, with a simulator that plays the AI agent. No install needed.

**Tillkeeper** is an AI agent guard for WooCommerce. It sits between the agent and your store:

* **Approval for dangerous actions.** When an agent tries to delete a product or move an order to Completed, Cancelled or Refunded, nothing happens. The request waits on the Tillkeeper page until a store manager clicks Approve or Reject. The agent gets "pending approval" back and has no way to approve it itself - so even a confused or manipulated agent cannot do damage on its own.
* **You hear about it at once.** When a request starts waiting, the store's administrators get an email with a link to the queue. An agent that sends twenty requests in a minute causes one email, not twenty.
* **The agent can say why.** Guarded abilities accept an optional `tillkeeper_reason`; whoever decides sees the agent's explanation next to the request, in the email and on the Tillkeeper page.
* **Decide from the command line too.** `wp tillkeeper queue list`, `wp tillkeeper queue approve <id>` and `wp tillkeeper queue reject <id>`.
* **What agents did today, in plain words.** The Tillkeeper page tells you per agent what was changed, what is waiting for you, what was blocked and why, and how much was only looked up - for today, yesterday or the last seven days. Repeated calls are one line, and a request and your decision on it are one line too.
* **A log of everything agents do.** Every call to a WooCommerce ability - reads and changes - is recorded: which ability, which product or order, which user, and what happened. The log stores IDs only, never customer names, emails or addresses.
* **See which agent did it.** Give each AI client its own application password ("Claude Desktop", "Support bot"), and the log, the queue and the emails show which one made each call.
* **Other plugins' abilities too.** Any plugin can mark its own abilities as low, medium or high risk. Tillkeeper logs them, and high-risk ones wait for approval like a product deletion does. You can switch approval off for each one.
* **A clear picture of what agents can do.** The Tillkeeper page lists every store ability available to agents, which ones change data, and which ones are protected.
* **Your choice of strictness.** Require approval for every order status change, only for final statuses, or not at all; turn product deletion protection on or off.
* **Works with any agent.** Tillkeeper protects WooCommerce's own standard abilities, so any agent or MCP client that calls them is covered without learning anything new.

When Sitekeel or StoreWhy is installed, requests and rejections also go into their shared change journal, next to the changes agents made, so "who changed this price?" has an answer.

Tillkeeper also adds two read abilities WooCommerce does not have yet: `tillkeeper/list-customers` and `tillkeeper/get-customer`, available only to users who can list site users. They return names and emails, so MCP clients and the REST API only see them after you turn them on under **Tillkeeper > Protection**.

= Tillkeeper Pro =

[Tillkeeper Pro](https://cognitolab.net/products/tillkeeper) goes deeper on the same protection: a preview of every change before it is applied, limits for discounts and stock changes (anything over them goes to the approval queue), protection for product edits, a policy for each agent (which abilities it may use, and how much it may change and refund in a day or a week), an hourly limit on agent changes, a before/after history, one-click rollback for price and stock changes, alerts in Slack, Microsoft Teams or through a webhook, a weekly digest, and CSV downloads.

== External services ==

This plugin does not connect to any external service. No data leaves your site. It only watches and guards abilities that software already running on your site (an MCP server, the REST API or an AI-agent integration) may call.

== Installation ==

1. Upload the `tillkeeper` folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate it. WooCommerce must be active, on WordPress 6.9 or later. The guard covers the abilities WooCommerce registers for agents (tested with WooCommerce 11.0).
3. Open **Tillkeeper** in the admin menu. Protection is on from the start: product deletion and final order statuses need approval.

== Frequently Asked Questions ==

= Is it safe to connect ChatGPT or Claude to my WooCommerce store through MCP? =

Only with guardrails. WooCommerce's own abilities let a connected agent delete products and change order statuses at once, with no confirmation. With Tillkeeper active, those actions wait for a store manager's approval, and every agent call to a WooCommerce ability is logged.

= Does an agent need to know about Tillkeeper? =

No. Tillkeeper wraps WooCommerce's own `product-delete` and `order-update-status` abilities. Any agent calling those standard abilities is protected automatically.

= How long is the activity kept? =

The log keeps the last 500 calls and the queue the last 200 requests. You can change both under Tillkeeper > Protection (up to 5000 and 1000). When the queue is full, requests that are already decided are dropped first.

= Can an agent approve its own request? =

No. Approving happens only on the Tillkeeper page in wp-admin, by a logged-in user who can manage WooCommerce, or with WP-CLI on the server. The agent never receives anything it could use to approve.

= Who gets the email about a waiting request? =

The site admin email, or the addresses you enter under Tillkeeper > Protection. You can turn the emails off there. At most one email goes out every 15 minutes; requests that arrive in between are listed in the next one. Emails go out through WordPress's normal mail, so an SMTP plugin is recommended if your host's mail is unreliable.

= How does an agent explain a request? =

Every guarded ability accepts an optional `tillkeeper_reason` text (up to 500 characters). Agents see it in the ability's input schema. It is shown to the person who decides; it is not stored in the activity log or the change journal.

= Who can see customer data through the customer abilities? =

Only users with the `list_users` capability (administrators and, by default, shop managers). An agent acting as a user without it gets a permission error. MCP clients and the REST API don't see these abilities at all until you turn on **Customer data** under Tillkeeper > Protection. The activity log records the customer ID only.

= How do I tell my agents apart in the log? =

Create an application password for each agent under Users > Profile > Application Passwords, with a name such as "Claude Desktop" or "Support bot", and connect each agent with its own. Tillkeeper shows that name next to every call, request and email. Agents that run without one (for example through WP-CLI) show the user only.

= I make a plugin. How do I tell Tillkeeper how risky my abilities are? =

Add a `tillkeeper` key to your ability's `meta` when you register it:

`'meta' => array( 'tillkeeper' => array( 'risk' => 'high', 'object_type' => 'campaign', 'id_key' => 'id' ) )`

`risk` is `low` (reads), `medium` (changes a person can put back) or `high` (irreversible changes or money: these wait for approval). `object_type` and `id_key` are optional and only make the log easier to read. The key is ignored when Tillkeeper isn't active, so your plugin needs no dependency. For abilities you don't register yourself, use the `tillkeeper_ability_risks` filter with the same values, keyed by ability name. WooCommerce's and Tillkeeper's own abilities keep their built-in rules.

= Does Tillkeeper slow my store down? =

No. It does nothing on the storefront. It only runs when an ability is called, and adds one small database write per call.

= What is not protected? =

Tillkeeper guards the abilities WooCommerce registers for deleting products and changing order status. Product edits (prices, stock) are logged; guarding them with limits and previews is part of Tillkeeper Pro. Abilities from other plugins are logged, and held for approval when high risk, if their plugin declares a risk (see above); other abilities are not touched.

== Screenshots ==

1. Requests waiting for approval, with Approve and Reject, and what agents did today in plain words.
2. Store abilities agents can use and how each one is protected.
3. The full activity log.
4. Protection settings: what needs approval, access to customer data, emails and how much to keep.

== Changelog ==

= 1.3.0 =
* New: "What agents did" on the Tillkeeper page. Per agent and in plain words: what was changed, what is waiting for you, what was blocked and why, and how much was only looked up. Today, yesterday or the last 7 days. The full log is still there below.
* New: choose how many log entries and requests to keep under Protection (the log used to stop at 500, the queue at 200).
* New: calls that a rule turned down are logged as "Blocked", with the reason. An agent that repeats the same refused call is one entry with a count, so it can't push everything else out of the log.
* Changed: when the approval queue is full, decided requests are dropped before ones that still wait.
* Fix: something an agent created (a product, for example) is logged with its ID.
* Fix: product names with special characters, such as "&", were shown as HTML code in the queue, emails and WP-CLI.
* For developers: new action `tlkp_activity_logged`; log entries about a request carry its `approval_id`, and decisions carry the `agent` that asked.

= 1.2.0 =
* New: Risk registry. Any plugin can declare its abilities low, medium or high risk in the ability's `meta` (or with the `tillkeeper_ability_risks` filter). Declared abilities are logged; high-risk ones wait for approval, and you can switch that off per ability under Protection.
* New: The activity log, the approval queue, emails and WP-CLI show which application password an agent used ("admin via Claude Desktop").
* Changed: The customer abilities are now properly marked for MCP and the REST API, and are only offered there after you turn on **Customer data** under Protection (off by default, since they return names and emails).
* For developers: approved requests pass `requested_by` and `connection` in the run context of `tlkp_guard_before_run` / `tlkp_guard_after_run`.

= 1.1.0 =
* New: Email to the store's administrators when a request starts waiting for approval, with a link to the queue (at most one every 15 minutes; configurable recipients; can be turned off).
* New: Agents can explain a request with the optional `tillkeeper_reason` input; the reason is shown in the queue, in the email and in WP-CLI.
* New: WP-CLI commands `wp tillkeeper queue list|approve|reject` (IDs can be shortened to the first 8 characters).
* New: Requests, rejections and approvals that failed to run are reported to the shared change journal of Sitekeel and StoreWhy, next to the agent changes they already show.
* Fix: Approving a request in a request where no ability had been used yet could fail with "The underlying WooCommerce ability is not registered".

= 1.0.0 =
* First public release.
* Approval queue for `woocommerce/product-delete` and `woocommerce/order-update-status` (final statuses by default).
* Activity log of every WooCommerce ability call, IDs only.
* Overview of store abilities and their protection.
* Read abilities for customers: `tillkeeper/list-customers`, `tillkeeper/get-customer`.
