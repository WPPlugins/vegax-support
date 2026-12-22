=== Vegax Support ===
Contributors: vegaxclaw
Tags: woocommerce, customer support, live chat, abandoned cart, cart recovery
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
WC requires at least: 7.0
WC tested up to: 11.1

WooCommerce support agent: answers from your catalogue, order status in chat, abandoned cart recovery.

== Description ==

* **Agent-Ready:** publishes `/agents.md`, `/llms.txt`, `/.well-known/ucp` and a read-only MCP endpoint (`/wp-json/vegax/v1/agent-ready/mcp`) automatically from your own store data, so AI agents can read your catalogue and ask the Agent Support Agent.

[Vegax Support](https://vegaxclaw.com/woocommerce) puts a support agent on your WooCommerce store. It reads your product catalogue and policy pages, so it answers from what you actually sell and how you actually do business &mdash; never on guesses.

* Answers product, price, stock, shipping and returns questions.
* Lets a customer check their own order status right in the chat (WISMO).
* Replies in the language the customer writes in.
* Your agent's name and photo appear in the chat header &mdash; set them in the Vegax dashboard, not in WordPress.
* Chat bubble appears on your storefront without editing your theme.
* Optional abandoned cart recovery: a reminder after 1 hour, 1 day and 2 days (the steps are yours to set), with a link that puts the shopper's exact cart back and takes them straight to checkout.
* Works with WooCommerce High-Performance Order Storage and the legacy post tables.

The [Vegax service](https://vegaxclaw.com) is required. The plugin itself is open-source (GPL) and is never locked or broken: you see the settings screen, the connect screen, the notices and the uninstall flow with or without a subscription. Only the answering engine lives outside your site.

A 7-day free trial is included. After the trial you can choose a plan to keep the service running. See [vegaxclaw.com/woocommerce](https://vegaxclaw.com/woocommerce) for current plans and pricing.

== External services ==

This plugin relies on the Vegax service, a third-party hosted service, to generate support answers and order-status replies.

* **Service:** Vegax &mdash; [https://vegaxclaw.com](https://vegaxclaw.com)
* **Base endpoint:** https://office.vegaxclaw.com
* **Service terms of use:** [https://vegaxclaw.com/terms](https://vegaxclaw.com/terms)
* **Privacy policy:** [https://vegaxclaw.com/privacy](https://vegaxclaw.com/privacy)

**What the plugin sends and when**

Each request identifies the store it belongs to &mdash; the two connection requests use the site URL instead, since the store is not connected yet. The catalogue, heartbeat and token-refresh payloads also carry the plugin version, and the catalogue, heartbeat and order-status payloads carry the time they were sent. None of those fields adds personal data.

The plugin contacts the Vegax service in two situations. (1) When an administrator starts the connection &mdash; pressing **Connect with Vegax**, or sending a one-time pairing code &mdash; the plugin asks the service for this store's credentials. That call is made by the administrator, through an action protected by a capability check and a nonce, and it is what the connection itself needs. (2) Once the store is connected **and** the data-sharing consent checkbox on the settings screen is ticked, the plugin sends the data listed below. Connecting ticks that box for you; untick it, or press **Disconnect**, and no further data request leaves your site &mdash; the only remaining calls are those two connection requests, and they happen only when an administrator triggers them (Disconnect also deletes the stored credentials and removes every scheduled job).

* **Catalogue sync** (separate from the heartbeat, triggered by an administrator or by the daily sync cron &mdash; never on heartbeat): product id, name, SKU, type, prices (regular, sale and current), on-sale flag, stock status, in-stock flag, stock quantity, categories, product link, image link, description (up to 600 characters: the short description, or the start of the full description when the short one is empty), attributes, weight, dimensions, variant data (options, price, sale price, stock) for up to 12 variations together with the total number of variations, plus the store key, the platform (`woocommerce`), the product count (with a note of how it was counted) and a site metadata block (site name, site URL, currency, locale, timezone, WooCommerce version, WordPress version, HPOS flag).
* **Policy pages and custom rules** (shipping, returns, warranty and similar&mdash;named pages found on your own site), plus the FAQs and store rules the administrator types into the settings, as plain text: sent on the same sync.
* **Order status events** (order number, status, status label, order date, total, currency, item count, shipped flag, shipment tracking numbers, providers and URLs, plus the ship date when the tracking entry carries one) and a hashed customer e-mail: sent when an order status changes. The clear-text e-mail is only sent if the administrator enables the "Send the customer e-mail with order events" option.
* **Daily heartbeat** (a small status payload sent once a day): store key, site URL, site name, WordPress version, WooCommerce version, PHP version, currency, HPOS flag, order-lookup enabled flag, widget enabled flag, product count.
* **Token refresh** (only for stores connected with the expiring-token connection, only when the access token is close to expiry, and only while the data-sharing consent checkbox is ticked): the store key, the refresh token and the plugin version, so the service can issue a fresh token pair. This runs in the background and is never triggered by a shopper's page view.
* **Pairing request** (only when the administrator uses the one-time pairing code or the Connect with Vegax authorization): the site URL, the one-time code and the plugin version; the **Connect with Vegax** authorization also sends the OAuth `state` value.
* **Identity token** (only when the administrator switches on Identity verification, and only for a signed-in customer): a short-lived signed token carrying the customer id and the store key, and an expiry. It is a signature, not personal data &mdash; no name, e-mail or address is included.
* **Abandoned cart reminder** (only when the administrator switches cart recovery on, and only while the data-sharing consent checkbox is ticked): the shopper's e-mail address, first name, the cart contents (product name, quantity and line total for each item), the cart total and currency, the reminder step, the rendered subject line and message body, and the recovery and unsubscribe links. This is sent once per configured step, from a background job &mdash; never from a shopper's page view &mdash; and the service uses it to send that one e-mail. The same data is stored in a table on your own site (see below) until it is deleted.

The storefront chat widget script is loaded from the Vegax service so replies can be generated. It is only loaded when (a) the widget is enabled in the settings, (b) the store is connected to the service, and (c) the data-sharing consent checkbox is ticked. Turning consent off removes the script from the storefront on the next page view.

**What is never sent**

Customer names, addresses, phone numbers, order addresses and payment details are never transmitted. The abandoned cart table stores only the e-mail address, the first name and the cart snapshot &mdash; no address, phone number or payment data &mdash; and it is dropped when the plugin is uninstalled. Your WordPress or WooCommerce credentials are never transmitted. No order data leaves your store in bulk: an order lookup answers either the single order a customer identified (when they supply the order number) or, when they only give the e-mail address they ordered with, at most the five most recent orders for that address.

**Agent-Ready endpoints (served locally by this plugin)**

When the **Agent-Ready** feature is enabled (on by default), your store serves its own public `/agents.md`, `/llms.txt`, `/.well-known/ucp` files and a read-only MCP endpoint at `/wp-json/vegax/v1/agent-ready/mcp`. These endpoints read only public catalogue and policy-page data from your site. They do not send anything to Vegax and do not expose customer names, addresses, e-mails, phone numbers, payment details or order data. Turn the feature off in **WooCommerce &gt; Vegax Support** to stop serving those paths.

== Installation ==

1. Install WooCommerce and set up your products and policy pages.
2. Install the &ldquo;Vegax Support&rdquo; plugin from the WordPress Plugin Directory.
3. Go to **WooCommerce &gt; Vegax Support** in your WordPress admin.
4. Click **Connect with Vegax** on the settings screen and approve the store on the Vegax site &mdash; you are returned and the store connects automatically. (Stores that already hold a token and secret, or use a one-time pairing code, keep working exactly as before.)
5. (Optional) Switch on **Identity verification** to tie chats to signed-in customers, then click **Test connection** to verify.

== Frequently Asked Questions ==

= Does this replace my staff? =

It answers common questions and order-status lookups. It does not handle escalated support, exchanges, refunds or outbound calls &mdash; those still go to your team.

= Can customers see my prices and stock? =

Yes, through the widget. That is the point &mdash; so customers get immediate answers.

= Where can I see the current plans and pricing? =

At [vegaxclaw.com/woocommerce](https://vegaxclaw.com/woocommerce).

= Is the plugin open source? =

Yes, it is GPL-2.0-or-later. The Vegax service is a paid subscription; the plugin itself is never locked or broken when the subscription expires.

== Developers ==

The plugin exposes these filters, so a site can adapt the integration without editing the plugin:

* `vegax_ais_widget_tag_attributes` &mdash; change the attributes printed on the chat widget tag.
* `vegax_ais_widget_should_render` &mdash; decide whether the widget is printed on the current request.
* `vegax_ais_widget_on_checkout` &mdash; print (or keep away from) the widget on the checkout page.
* `vegax_ais_knowledge_product` &mdash; add, rename or drop fields for a product in the catalogue sync.
* `vegax_ais_heartbeat_payload` &mdash; add or remove fields in the daily heartbeat.
* `vegax_ais_order_event_payload` &mdash; add or remove fields in the order-status event.
* `vegax_ais_tracking_items` &mdash; change the shipment tracking items read from an order.
* `vegax_ais_abandoned_payload` &mdash; add or remove fields in the abandoned-cart reminder payload.

== Changelog ==

= 1.1.1 =

* Added the Agent-Ready feature (on by default): auto-publishes `/agents.md`, `/llms.txt`, `/.well-known/ucp` and a read-only MCP endpoint `/wp-json/vegax/v1/agent-ready/mcp` built from the store's own public WooCommerce catalogue and pages.
* The MCP endpoint exposes 8 read-only tools: `search_catalog`, `get_product`, `get_policy`, `get_contact`, `get_shipping_policy`, `get_availability`, `get_order_help`, `ask_store_agent`. It returns explicit handoffs when a fact is not published; it never invents email addresses, stock, prices or order status.
* Added an Agent-Ready toggle and local activity summary to the settings screen; added cleanup of the local activity option on uninstall.

= 1.1.0 =
* Chat now shows **product cards** inside the conversation: your shopper's question is matched against the catalogue and up to three cards appear with the product photo, price and available variants (size, colour) plus stock state. Cards are served by the Vegax service, so this arrives without any plugin update; the widget also shows your support agent's name and photo in the conversation header.
* New: the chat header can show your support agent's **name and photo**. Both are set once in the Vegax dashboard (the same place the Shopify app is configured) — no plugin setting, no theme edit, and the storefront picks the change up on the next page load.

* New: **abandoned cart recovery**, off by default. A shopper who starts a checkout and leaves an e-mail address is remembered, and an hourly background job asks the Vegax service to send the reminder ladder the merchant configured (1 h, 24 h and 48 h out of the box; up to five steps, all editable).
* The reminder mail contains the cart itself (item, quantity and line price), links back to a real checkout with the exact cart restored, and a one-click unsubscribe link. Unsubscribing is permanent and is checked again immediately before every send.
* Capture works on both the classic (shortcode) checkout and the block checkout. A completed order &mdash; thankyou page, processing or completed status &mdash; closes every open reminder for that shopper, so nobody is reminded about an order they already placed.
* Sending goes through the Vegax service with the same HMAC signature as every other request, so the store needs no SMTP credentials and its web server never sends bulk mail. A `wp_mail()` fallback exists but is off unless the administrator ticks it.
* Safety rails: a hard cap on mails per hour, a maximum of three attempts per step, a stop date (14 days by default) after which a cart is no longer reminded, and automatic deletion of finished carts after the retention period (90 days by default). Nothing is captured while the feature switch is off.
* Consent is respected in both directions: reminders require the store's data-sharing consent to still be ticked, and an optional switch limits reminders to shoppers who recorded a marketing opt-in at checkout or on their account.
* New **WooCommerce &gt; Vegax Cart Recovery** screen: on/off switch, step hours, subject template, hourly cap, retention, opt-in rule, fallback sending, counters (carts saved, waiting, reminded, link opened, recovered, unsubscribed), the ten most recent carts and a delete-everything button. Every action is capability checked and nonce protected.
* New public route `GET /wp-json/vegax/v1/unsubscribe?token=…`, protected by the per-cart token itself: it only stops mail to that one address and never reveals cart data or the token.
* Uninstalling now drops the abandoned cart table and removes every scheduled job, including the new hourly one.
* Readme: the data disclosure lists the abandoned-cart payload, and the plugin's privacy policy text covers the stored cart.

= 1.0.9 =

Security release: the /health REST route now requires the manage_options capability, the signature check for /order-lookup and /knowledge moved into each route's permission_callback, credentials are no longer printed in the settings page, and consent is enforced on every path.
* The signature check for the `/order-lookup` and `/knowledge` routes now runs in each route's `permission_callback` (the documented place for authorisation) instead of only inside the callback body, so every route declares its access rule explicitly.
* The saved store token and secret are no longer printed back into the settings HTML. An empty field now means "keep the stored value", and **Disconnect** is the way to erase credentials, so a shop manager can no longer read the signing secret in the page source.
* A pairing link received by URL no longer changes settings by itself: the code is only staged until the administrator confirms it with the nonce-protected Connect button.
* **Disconnect** now deletes the stored credentials including the expiring-token pair, clears the connection status shown on the settings screen and removes **every** scheduled job; uninstalling the plugin removes every scheduled job as well. The jobs are created again automatically once the store is connected again, so a reconnect never leaves the store without token renewal.
* Data sharing is now enforced on both directions of every path: the catalogue sync, the heartbeat, the token refresh and the storefront widget script stop when the consent box is unticked, and the signed `/order-lookup` and `/knowledge` routes refuse to serve data while consent is withdrawn. Connecting the store ticks the consent box; it is unticked on a fresh install and can be unticked at any time.
* The readme's data lists were corrected to match the payloads the code actually sends.



= 1.0.8 =

* One-click connect: the **Connect with Vegax** button sends the merchant to a Vegax authorization page that names the store, then returns and connects the store automatically using a single-use, short-lived code together with an anti-forgery `state` value. The older paste-a-pairing-code path is kept for backward compatibility and keeps working unchanged.
* Added an optional **Identity verification** switch (off by default). When on, a signed-in customer is tagged with a short-lived signed token so a chat can never be answered for the wrong person (for example when a cache reuses a conversation).
* Data sharing is now strictly opt-in: the consent checkbox is unticked by default on a fresh install, and the plugin sends nothing to the Vegax service until the administrator ticks it. (1.0.7 pre-ticked the box for the previous default.)
* Unified the plugin name to a single identifier `vegax-support` everywhere: the plugin folder, the main file, the text domain, the readme and the `data-plugin` marker printed by the widget.
* Changed the outbound `User-Agent`/plugin header value to `Vegax-Support` for consistency.
* Updated the readme's External services and Description sections so the documented fields match the payload that is actually sent.
* The storefront widget tag is now guaranteed cache-safe: when Identity verification is on, a response that carries a signed customer token is marked uncacheable (DONOTCACHEPAGE plus no-cache headers plus `Vary: Cookie`), so a page cache or CDN can never hand one shopper's verified chat to another visitor.
* Consolidated all input sanitising and output escaping into one shared helper (`Vegax_AIS_Safe`) used by the admin screen and the storefront widget.
* Added developer extension points &mdash; see the plugin README "Developers" section: `vegax_ais_widget_tag_attributes`, `vegax_ais_knowledge_product`, `vegax_ais_heartbeat_payload`, `vegax_ais_order_event_payload`.
* Added a PHPUnit test suite and a GitHub Actions workflow (syntax check across PHP versions, PHPUnit, PHPCS) for maintainers.
* The connection now uses a **short-lived access token together with a longer-lived refresh token** (issued when the store is connected). The plugin reads the lifetime from the service response and renews the pair in the **background** (a WordPress cron job) before it expires &mdash; never during a shopper's page view, so the storefront is never slowed down. If a renewal cannot be completed the store **pauses sending data** instead of failing, and the settings screen shows a **Reconnect with Vegax** prompt. Stores connected with the older static token and secret keep working exactly as before.

= 1.0.7 =

* Complete rewrite of the WordPress.org listing readme: every data field now matches the actual payload and each outbound call is documented separately (catalogue sync, heartbeat, order event, pairing request).
* Added explicit data-sharing consent checkbox (WooCommerce &gt; Vegax Support). The checkbox is pre-ticked for stores that were already connected; on a fresh install it is unticked until the store connects.
* Added in-plugin disconnect action that clears all credentials and stops all outbound traffic.
* Added in-plugin privacy policy text (Tools &gt; Privacy).
* Widget script no longer loads before the store is connected &mdash; prevents any pre-consent phone-home.
* Brand text is &ldquo;Vegax Support&rdquo; with no engine name shown to shoppers.
* Plugin header requires at least WordPress 6.5 (for `Requires Plugins` support).
* Removed stale `Domain Path: /languages` header (directory did not exist).

= 1.0.6 =

* Removed the old default name from every user-facing screen. The canned agent name &ldquo;Vegax Support&rdquo; replaces the previous default.
* Brand colour defaults to `#07A87F` (`#18B287` was the old one).
* Added HPOS compatibility declaration.
* Added custom store rules and merchant FAQ fields to the settings screen.
* Widget is hidden on the checkout page by default.

= 1.0.0 =

* Initial release.

== Upgrade Notice ==

= 1.1.1 =

New Agent-Ready feature: your store now automatically serves `/agents.md`, `/llms.txt`, `/.well-known/ucp` and a read-only MCP endpoint for AI agents. No new outbound calls. You can turn it off under WooCommerce > Vegax Support.

= 1.1.0 =

Adds optional abandoned-cart recovery (off by default) and lets the chat header show your agent's name and photo, set in your Vegax dashboard. Chat, catalogue sync, order lookup and consent behaviour are unchanged.

= 1.0.9 =

Security release: the status route is now administrator-only, the signature check moved into each route's permission_callback, credentials are no longer printed in the settings page, and consent is enforced on every path.

= 1.0.8 =

Data sharing is now opt-in. After updating, the plugin stops sending your catalogue and order status events until you tick "Data sharing" on the WooCommerce > Vegax Support settings screen. The storefront widget keeps working once the store is connected.

= 1.0.7 =

The widget script no longer loads before the store is connected. If you had the widget enabled but kept the token/secret fields empty, you will not see the widget until you connect.