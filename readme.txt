=== PaywallProject ===
Contributors: paywall
Tags: paywall, subscriptions, stripe, memberships, publishers
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 4.11.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

All-in-one paywall and subscription plugin for news publishers and magazines.

== Description ==

PaywallProject helps publishers sell access to protected content with Stripe-powered subscriptions, gifts, coupons, subscriber management, and reporting.

Learn more, read the documentation and get support at [paywallproject.com](https://www.paywallproject.com/).

= Payments and fees =

Payments go through Connect with Stripe. Connect your Stripe account in one click, with no API keys or webhooks to set up. PaywallProject charges a platform fee of 10% on each payment, on top of Stripe's own fees. The fee is shown on the Connect button before you agree to it.

= Gift articles =

Let subscribers share single stories with people who don't subscribe. Turn it on per level under Levels → Gift articles and set how many gifts each subscriber gets a month. Each gift is a link that unlocks one article for one reader, once, and expires after 72 hours. A level gifts every article by default. You can limit it to some categories, or allow every category except some. A category includes its subcategories. When a level is limited to some categories, posts with no category can't be gifted. When it allows every category except some, posts with no category can be gifted, and so can post types without categories. Gift links already sent keep working until they expire, even if you change the categories.

= AI Shield =

Keep AI companies from crawling your stories while Google, Bing and other search engines index your site as before. Turn it on under Settings → AI Shield and PaywallProject adds a rule for each AI crawler to your robots.txt — training crawlers such as GPTBot, ClaudeBot and CCBot, and AI search and assistant fetchers such as ChatGPT-User and PerplexityBot. robots.txt only stops crawlers that respect it, so the tab also gives you a ready-to-copy Cloudflare WAF rule that blocks the same crawlers at the edge, which works even when your pages are served from a full-page cache. Untick any crawler you want to let in. Googlebot, Bingbot, Applebot and DuckDuckBot are never blocked. Off by default.

= AI and MCP =

Connect your staff's MCP client to your own site to read subscriber data and run support actions. MCP needs WordPress 6.9 or newer and the separate MCP Adapter plugin. Tested with MCP Adapter 0.7.1. Each staff member connects with an Application Password and the permissions of their WordPress account. Write tools allow 30 attempts per minute per Application Password. Read tools do not use the write allowance.

Open PaywallProject → Settings → AI and MCP to set it up in three steps: install the MCP Adapter with one click, connect, and copy the ready-made setup for Claude Code, Cursor, or Claude Desktop. A Test connection button checks it works. Support staff connect from their own Profile page. The bundled MCP connection guide covers manual setup.

== External services ==

This plugin connects to the third-party services below. Nothing is sent to a service until you configure it.

= Stripe =

Stripe processes payments unless you switch to Authorize.net. The plugin calls the Stripe API (api.stripe.com) when a reader checks out, buys a gift, changes or cancels a subscription, when tax is calculated at checkout, and when an administrator manages subscribers or coupons. It sends the reader's email address, name, billing and shipping address, the plan and price, and for tax estimates without an address, the reader's IP address. Checkout pages load Stripe.js from js.stripe.com, which collects card details directly; card numbers never reach your site.

* Terms: https://stripe.com/legal/ssa
* Privacy: https://stripe.com/privacy

= Authorize.net =

Used only when you switch on Authorize.net (Settings → Advanced) and choose it as the active payment gateway. Checkout, gift and card-update forms then load Accept.js from js.authorize.net (jstest.authorize.net in Sandbox mode), which collects card details directly; card numbers never reach your site. The plugin calls the Authorize.net API (api.authorize.net, or apitest.authorize.net in Sandbox mode) to create customer and payment profiles, charge payments, set up and manage recurring subscriptions, refund payments and register a webhook. It sends the reader's email address, name, billing and shipping address, and the plan and amount.

* Terms: https://www.authorize.net/about-us/terms.html
* Privacy: https://usa.visa.com/legal/privacy-policy.html

= PaywallProject Connect hub (paywallproject.com) =

Used for all payments made through Connect with Stripe. Before you connect, the plugin asks the hub for the platform fee rate and sends your site URL. When you connect, disconnect, or refresh the connection, it sends your site URL and the connection credentials. While connected, every Stripe API request listed above goes through the hub (https://paywallproject.com/wp-json/ppconnect/v1), which forwards it to Stripe and applies the platform fee. That includes the reader data listed under Stripe.

* Terms: https://www.paywallproject.com/terms-of-service/
* Privacy policy: https://www.paywallproject.com/privacy-policy/

= Google reCAPTCHA =

Used only when reCAPTCHA is selected as the signup protection. Registration and checkout forms load the reCAPTCHA script from google.com, which collects data about the visitor's browser. When a form is submitted, the plugin sends the captcha token, your secret key and the visitor's IP address to Google to verify it.

* Terms: https://policies.google.com/terms
* Privacy: https://policies.google.com/privacy

= Cloudflare Turnstile =

Used only when Turnstile is selected as the signup protection. Registration and checkout forms load the Turnstile script from challenges.cloudflare.com. When a form is submitted, the plugin sends the Turnstile token, your secret key and the visitor's IP address to Cloudflare to verify it.

* Terms: https://www.cloudflare.com/website-terms/
* Privacy: https://www.cloudflare.com/privacypolicy/

= Slack =

Used only when you enter a Slack webhook URL. When a subscriber signs up, renews or cancels, the plugin posts a message with the subscriber's email address and plan to that webhook.

* Terms: https://slack.com/terms-of-service
* Privacy: https://slack.com/trust/privacy/privacy-policy

= Mailchimp =

Used only when you switch on the Mailchimp integration and enter an API key. The plugin calls the Mailchimp API (<data-center>.api.mailchimp.com) to list your audiences and, when a reader becomes a subscriber or their subscription changes, to add or update them in the audience you chose. It sends the reader's email address, first and last name, and tags for their level and subscription status. It never unsubscribes anyone.

* Terms: https://www.intuit.com/legal/terms/en-us/mailchimp/
* Privacy: https://www.intuit.com/privacy/statement/

= Minilytics =

Used only when you switch on the Minilytics integration and enter the address of your own Minilytics installation. Every page then loads the Minilytics tracking script from that address, which records the visit and keeps a visitor ID in a first-party cookie. For logged-in readers it also sends their email address and name. When a reader pays, or a payment is refunded, the plugin sends the amount, currency, the reader's visitor ID, account ID, email address and name to your Minilytics installation. Minilytics is self-hosted, so this data goes to a server you run.

* Source and terms: https://github.com/rizaardiyanto1412/minilytics

= Outgoing webhooks (Zapier and others) =

Used only when you add a webhook URL. On the subscriber events you select, the plugin posts the event name and subscriber details (email address, name, plan and status) to the URL you entered. The data goes to whichever service owns that URL, under that service's terms.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/paywallproject` directory, or install the plugin through the WordPress plugins screen.
2. Activate the plugin through the Plugins screen in WordPress.
3. Go to PaywallProject, choose Connect with Stripe, and set up your access settings.

== Frequently Asked Questions ==

= Does this require Stripe? =

Stripe is the default payment gateway. You can use Authorize.net instead: switch it on under Settings → Advanced, then choose it on the Authorize.net tab.

= Is there a fee? =

Yes. PaywallProject takes a platform fee of 10% of each payment made through Connect with Stripe. Stripe's own fees apply as well.

= Can my theme check whether a reader is a subscriber? =

Yes. Call `ppaccess_is_active_subscriber()` for the current user, or pass a user ID. To check for specific plans, pass a list of level IDs as the second argument. Group plan members count as subscribers while their group's owner is subscribed. `ppaccess_get_subscriber_level_id()` returns the reader's level ID, or 0. Wrap calls in `function_exists()` so your theme keeps working if the plugin is turned off.

= Where can I get help? =

Visit [paywallproject.com](https://www.paywallproject.com/) for guides and support, or post in the plugin's support forum here on WordPress.org.

== Screenshots ==

1. Dashboard with revenue, new subscribers, and the content that converts readers.
2. The reader's account page: plan, renewal date, profile, and gift articles.
3. The paywall on an article, asking the reader to create a free account or log in.
4. Checkout with the plan summary and card payment.
5. Analytics: revenue, conversion funnel, churn, and gifts over a date range.
6. The subscribers list with search, filters, and bulk actions.

== Changelog ==

= 4.11.0 =
* Feature: Last paid on Subscribers — a new column shows when each reader last paid, with a New or Renewed badge for a week, and sorts newest first. Existing columns and sorting stay as they were, any column can be hidden from Screen Options, and export templates can sort by last payment and include it as a column.
* Feature: Add-ons in My Account only — a level can offer its add-ons from My Account only, keeping checkout short. Set it per level under Add-ons at checkout → Where to offer them.
* Improvement: Newsletter Glue "Sync all subscribers" is much faster — it runs in larger batches back to back, keeps going on its own while Tools is open, and shows live progress. You can leave the page: it carries on in the background.
* Improvement: Admin payment emails now label Authorize.net renewals as renewals.
* Fix: Authorize.net — cancelling a subscription no longer stops integrations (Zapier, Mailchimp, CRMs) and stats from hearing about the change.

= 4.10.0 =
* Feature: Givebutter and Little Green Light sync — add subscribers as Givebutter contacts or Little Green Light constituents, tagged (Givebutter) or grouped (Little Green Light) by level and status, and record each payment as a transaction or gift. Off by default, under Settings → Givebutter and Settings → Little Green Light. Tools adds the subscribers and past payments you already have.
* Feature: Weekly export email — a saved export template can email its file to up to five people on a chosen weekday, so staff without a login, such as a delivery coordinator, get the subscriber list without anyone downloading it. A failed send is tried again later that day, and a file too big to attach is replaced by a link to Tools.

= 4.9.0 =
* Feature: Authorize.net payment gateway — take plans, gifts, add-ons and products through Authorize.net instead of Stripe. Off by default: switch it on under Settings → Advanced. Readers who signed up through Stripe stay on Stripe.
* Feature: Mailchimp sync — add subscribers to a Mailchimp audience with tags for their level and status. Off by default, under Settings → Mailchimp. Tools → Sync to Mailchimp adds the subscribers you already have.
* Feature: A level that asks for both a billing and a shipping address can ask for one and offer a “… is the same as my …” box, shipping first or billing first. Off by default, so existing checkouts don’t change.
* Improvement: The admin “Payment received” email says whether a payment is a new subscription, a renewal, a plan change or an add-on (new `{payment_type}` tag), and names the reader’s level on renewals. If you edited this template, add the tag yourself.
* Improvement: Tested with WordPress 7.2.
* Fix: The Payment failed email now fills in `{update_card_url}`, `{amount}`, `{item_name}` and `{retry_date}`.
* Fix: A free level claimed from its sign-up link now sends the `subscriber.created` webhook.
* Fix: A gift code meant for someone else, or already used, no longer cancels the signed-in member’s plan or changes their address. A gift refunded in full before it’s redeemed is canceled.
* Fix: The admin “Payment received” email for a gift purchase shows the buyer’s email instead of `{user_email}`.

= 4.8.0 =
* Feature: Newsletter Glue ESP (Beta): on sites that send with Newsletter Glue’s new ESP, each reader’s status (free, active, payment failed, expired or canceled), plan and expiry date are kept on their Newsletter Glue profile, so paying members join “Paying members only” newsletters and leave them when they stop paying. No list or segments to set up. Sites without it work as before.
* Fix: Group invite links now sign the new member in and open My Account, and the welcome email links to the Account page set under Settings → Pages.
* Fix: A group owner with no plan of their own opens My Account on their group, without an empty subscriptions tab.
* Fix: Only the group owner can resend an invite, and only to someone still invited to that group. In wp-admin, an invite that couldn’t be sent now shows an error.
* Fix: The promo bar settings show on the Products page before you add your first product.
* Fix: The Renewal reminder email no longer lists the unused `{renewal_amount}` merge tag, and settings text fields no longer overflow on narrow screens.
