=== PaywallProject ===
Contributors: paywall
Tags: paywall, subscriptions, stripe, memberships, publishers
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 4.2.1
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

= 4.2.1 =
* Fix: Gift and staff share links open the full story on block themes such as Twenty Twenty-Five, with no change to the container setting.
* Fix: The Print button lines up with the story on block themes, and the printed byline keeps its “Written by” and “in”.
* Fix: Changing an export column’s field updates its heading, and default headings and the Mailing list name stay in the site’s language after you save a template.
* Fix: The Staff share links tab has its own title and description.
* Fix: Spanish: the one-off export’s Status options and the MCP guide title are translated.
* Fix: Reconcile Stripe payments shows only when Stripe is connected.
* Fix: The checkout form leaves space between the price and its first heading.

= 4.2.0 =
* Feature: Import subscribers from another platform with a step-by-step wizard in Tools → Import subscribers — straight from MemberPress, Paid Memberships Pro, Restrict Content Pro, WooCommerce Subscriptions, Leaky Paywall, Stripe, Ghost or Memberful, or from an export file. Nothing changes until you confirm on the last step, and AI assistants can preview and run an import over MCP.
* Feature: Saved subscriber export templates in Tools → Export subscribers, with optional quick buttons on the Subscribers page. Excel exports keep the leading zeros in ZIP codes.
* Feature: Staff share links — editors can create a free link to a paywalled article, with an expiry and an optional limit on opens. Off until an admin turns it on in Settings → Advanced.
* Feature: Articles print cleanly — headline, byline, photo and story, without menus, ads or the paywall — with an optional Print button.
* Feature: A Spanish translation, and every reader-facing script can now be translated.
* Feature: `ppaccess_is_active_subscriber()` and `ppaccess_get_subscriber_level_id()` let themes and plugins check whether a reader is a subscriber, group-plan members included.
* Improvement: On the free-registration paywall, a reader who already has an account goes straight to sign-in instead of being emailed a code.
* Improvement: The wordpress.org banner matches the new paywallproject.com look.
* Fix: Free sign-up on the paywall works with reCAPTCHA v2 and Turnstile again, and the code field stays inside the sheet on phones.
* Fix: Changing a subscriber's status to Canceled asks before cancelling in Stripe; before, it cancelled at once.
* Fix: The Stripe reconciliation switch now also hides the canceled-subscriptions reconcile tool.
* Fix: The plugin stays active when an updater such as WPKeeper updates and reactivates it in one request.
* Fix: Saving a post no longer fails on sites whose theme passes a post object to WordPress's file functions.

= 4.1.0 =
* Feature: Connect AI assistants over MCP — set it up in one click (installs the MCP Adapter, connects, copies the config and tests it), then let Claude or another assistant look up and manage subscribers, subscriptions, levels, coupons, groups, gifts, post access, settings and emails, with a write limit and an audit log of every change.
* Feature: Refund a Stripe charge from the transaction page — in full or in part, with a required reason and a preview of the amount before it goes through.
* Feature: Staff can cancel, resume and reactivate a reader's subscription from wp-admin. A plan change, made on the reader's account page or through MCP, now charges exactly the price shown in its preview; partial refunds now show as partially refunded.
* Feature: Abandoned-checkout reminders — readers who leave checkout, even before an account exists, get reminder emails that can each carry their own coupon and a secure link back to their checkout. A reader is only reminded when Stripe shows they never paid.
* Feature: Protect e-edition PDFs and dFlip flipbooks behind the paywall, or protect a single PDF from the media library. Refused readers see an on-brand access page whose wording, links and cover you can edit.
* Feature: A level can limit gift articles to some categories, or to all categories except some.
* Improvement: Reconcile with Stripe now also fixes subscribers whose Stripe subscription has ended, pages through large Stripe accounts and skips lifetime levels.
* Improvement: On the default and hosted checkout layouts, a reader who enters an existing account's email now gets a sign-in step right under the email field, as the stepped layout already did. A sign-in link is emailed only when the reader asks for one, and sign-in attempts are throttled.
* Improvement: The abandoned-checkout notice is hidden by default, with a setting to show it.
* Improvement: The email editor says who gets each template, and when.
* Improvement: New wordpress.org banner.

Older releases are listed in changelog.txt.
