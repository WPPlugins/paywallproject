=== PaywallProject ===
Contributors: paywall
Tags: paywall, subscriptions, stripe, memberships, publishers
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 4.8.0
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

Stripe processes all payments. The plugin calls the Stripe API (api.stripe.com) when a reader checks out, buys a gift, changes or cancels a subscription, when tax is calculated at checkout, and when an administrator manages subscribers or coupons. It sends the reader's email address, name, billing and shipping address, the plan and price, and for tax estimates without an address, the reader's IP address. Checkout pages load Stripe.js from js.stripe.com, which collects card details directly; card numbers never reach your site.

* Terms: https://stripe.com/legal/ssa
* Privacy: https://stripe.com/privacy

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

Yes. Stripe is the supported payment gateway for this version.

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

= 4.8.0 =
* Feature: Newsletter Glue ESP (Beta): on sites that send with Newsletter Glue’s new ESP, each reader’s status (free, active, payment failed, expired or canceled), plan and expiry date are kept on their Newsletter Glue profile, so paying members join “Paying members only” newsletters and leave them when they stop paying. No list or segments to set up. Sites without it work as before.
* Fix: Group invite links now sign the new member in and open My Account, and the welcome email links to the Account page set under Settings → Pages.
* Fix: A group owner with no plan of their own opens My Account on their group, without an empty subscriptions tab.
* Fix: Only the group owner can resend an invite, and only to someone still invited to that group. In wp-admin, an invite that couldn’t be sent now shows an error.
* Fix: The promo bar settings show on the Products page before you add your first product.
* Fix: The Renewal reminder email no longer lists the unused `{renewal_amount}` merge tag, and settings text fields no longer overflow on narrow screens.

= 4.7.0 =
* Feature: Upcoming renewal notice: an optional email before Stripe charges a renewal, with the date and the amount Stripe will charge (coupons, add-ons and tax included). Pick the levels and the days before renewal under Emails → Upcoming renewal notice. No level gets it until you tick it, so leave a level unticked if Stripe already sends its own renewal emails.
* Feature: Sale prices for one-time products and for levels sold as add-ons, with optional start and end times. Readers see the regular price crossed out at checkout, in My Account and on gifts. A one-time product charges the sale price; an add-on level charges it for the first payment, then renews at the regular price.
* Feature: Promo bar: an optional bar at the top of every page with a message, button, dates and featured items, set under Products. For subscribers the button opens My Account’s add box. Signed-out visitors can get their own message, with a link to sign in.
* Feature: The “Cancellation confirmation” email now sends when a reader’s plan is set to end, with the date their access ends. It’s off until you turn it on.
* Feature: The subscriber RSS feed includes each post’s featured image.
* Improvement: My Account’s Group account tab has the new design: a seat meter, a row per member with Resend invite and Remove, and Add a member in a dialog. Group members and owners without a plan of their own get the tabbed page too.
* Improvement: Readers with a plan but no card on file can buy add-ons in My Account. The add box asks for a card and keeps it for next time.
* Improvement: A subscriber who opens checkout for the plan they already have goes to My Account’s “Add to your subscription” instead of an error when they pay.
* Improvement: Monthly and yearly products renew on the day they were bought, and the first charge is the full price the add box shows.
* Improvement: The plans grid shows “From $min” or “Pay what you want” for pay-what-you-want levels, and “Free” with a “Sign up” button for free levels.
* Improvement: Subscriber history shows readable labels, and the Products list says “Active” instead of “On sale”.
* Improvement: Tested up to WordPress 7.2.
* Fix: My Account: a shipping note that uses {email} with no email set says “contact us”, hidden controls such as the photo Remove button stay hidden under themes, and tabs keep their colours under theme link styles.
* Fix: The Shipping screen shows “Email the gift buyer” only for unclaimed gifts and hides Mark shipped once it’s used.

= 4.6.1 =
* Improvement: Stripe Tax now covers products, one-time and recurring, and gifts. Products have their own tax codes under Settings → Stripe: “Tax code for products you mail” and “Tax code for contributions”. Every one-off payment is recorded in Stripe Tax, the checkout estimate includes ticked add-ons and products, and My Account and the gift form say “Plus sales tax, worked out when you pay.”
* Improvement: The unused Customer Portal setting is gone from Settings → Stripe. Billing history is its own tab in My Account.
* Fix: With Stripe Tax on, one-time plans and one-time add-ons bought on the page couldn’t be paid. They’re now taxed and charged.
* Fix: Switching plans through checkout ends an add-on the new plan includes right away, with credit for the unused time, as checkout says.
* Fix: My Account no longer leaves empty space under a short tab, such as Billing history.

Older releases are listed in changelog.txt.
