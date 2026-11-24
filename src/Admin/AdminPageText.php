<?php
/**
 * Translations for admin page titles, intros and tab names.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin;

/**
 * Admin pages declare their title, intro and Settings tab names as English
 * constants, which cannot call __(). They pass through here on output.
 */
final class AdminPageText {

	/**
	 * The translated text, or the text unchanged when it is not a known label
	 * (a group name used as a page title, for example).
	 *
	 * @param string $text English label.
	 * @return string
	 */
	public static function translate( string $text ): string {
		$map = array(
			'Analytics'            => __( 'Analytics', 'paywallproject' ),
			'Revenue, funnel, churn, plan mix, paywall displays, and top content over a date range.' => __( 'Revenue, funnel, churn, plan mix, paywall displays, and top content over a date range.', 'paywallproject' ),
			'Checkout'             => __( 'Checkout', 'paywallproject' ),
			'Configure checkout style, form flow, and page templates.' => __( 'Configure checkout style, form flow, and page templates.', 'paywallproject' ),
			'Products'             => __( 'Products', 'paywallproject' ),
			'Things readers add on top of their plan: a print edition, a mug, a supporter contribution. Products never open content; levels do.' => __( 'Things readers add on top of their plan: a print edition, a mug, a supporter contribution. Products never open content; levels do.', 'paywallproject' ),
			'Shipping'             => __( 'Shipping', 'paywallproject' ),
			'Everything that goes in the post: one-time orders to ship, and the mailing list for each print run.' => __( 'Everything that goes in the post: one-time orders to ship, and the mailing list for each print run.', 'paywallproject' ),
			'Coupons'              => __( 'Coupons', 'paywallproject' ),
			'Create discount codes, set redemption limits, and scope them to specific levels.' => __( 'Create discount codes, set redemption limits, and scope them to specific levels.', 'paywallproject' ),
			'Dashboard'            => __( 'Dashboard', 'paywallproject' ),
			'The last 30 days at a glance. Analytics has the same reports over a date range you choose.' => __( 'The last 30 days at a glance. Analytics has the same reports over a date range you choose.', 'paywallproject' ),
			'Email templates'      => __( 'Email templates', 'paywallproject' ),
			'Customize the emails sent to subscribers — welcome, renewal reminders, payment failures, and more.' => __( 'Customize the emails sent to subscribers — welcome, renewal reminders, payment failures, and more.', 'paywallproject' ),
			'Gift subscriptions'   => __( 'Gift subscriptions', 'paywallproject' ),
			'Inspect purchased gifts, delivery status, redemption status, and resend recipient emails.' => __( 'Inspect purchased gifts, delivery status, redemption status, and resend recipient emails.', 'paywallproject' ),
			'Inspect purchased gifts, delivery status, redemption status, and resend recipient emails. Staff share links are on their own tab.' => __( 'Inspect purchased gifts, delivery status, redemption status, and resend recipient emails. Staff share links are on their own tab.', 'paywallproject' ),
			'Staff share links'    => __( 'Staff share links', 'paywallproject' ),
			'Free links to paywalled articles that editors created with Share free link. Revoke a link here to lock the article again.' => __( 'Free links to paywalled articles that editors created with Share free link. Revoke a link here to lock the article again.', 'paywallproject' ),
			'Group Accounts'       => __( 'Group Accounts', 'paywallproject' ),
			'Manage subscriber teams and track seat usage across all groups.' => __( 'Manage subscriber teams and track seat usage across all groups.', 'paywallproject' ),
			'IP Protection'        => __( 'IP Protection', 'paywallproject' ),
			'IP-based metering — the sole gate for anonymous and free-registered visitors.' => __( 'IP-based metering — the sole gate for anonymous and free-registered visitors.', 'paywallproject' ),
			'Subscription levels'  => __( 'Subscription levels', 'paywallproject' ),
			'Define the plans readers can subscribe to — pricing, billing intervals, and access rules.' => __( 'Define the plans readers can subscribe to — pricing, billing intervals, and access rules.', 'paywallproject' ),
			'Setup wizard'         => __( 'Setup wizard', 'paywallproject' ),
			'Paywall'              => __( 'Paywall', 'paywallproject' ),
			'Style the paywall card readers see — preset, layout, copy, plan tiles, and live preview.' => __( 'Style the paywall card readers see — preset, layout, copy, plan tiles, and live preview.', 'paywallproject' ),
			'Content restrictions' => __( 'Content restrictions', 'paywallproject' ),
			'Decide which post types, taxonomies, and visitors hit the paywall.' => __( 'Decide which post types, taxonomies, and visitors hit the paywall.', 'paywallproject' ),
			'Settings'             => __( 'Settings', 'paywallproject' ),
			'General preferences, Stripe keys, captcha, and other plugin-wide configuration.' => __( 'General preferences, Stripe keys, captcha, and other plugin-wide configuration.', 'paywallproject' ),
			'Subscriber detail'    => __( 'Subscriber detail', 'paywallproject' ),
			'Subscribers'          => __( 'Subscribers', 'paywallproject' ),
			'Browse, filter, and manage every reader account in one place.' => __( 'Browse, filter, and manage every reader account in one place.', 'paywallproject' ),
			'Tools'                => __( 'Tools', 'paywallproject' ),
			'Import, export, inspect system events, and migrate from Leaky Paywall.' => __( 'Import, export, inspect system events, and migrate from Leaky Paywall.', 'paywallproject' ),
			'Import subscribers from another platform, export them, and inspect system events.' => __( 'Import subscribers from another platform, export them, and inspect system events.', 'paywallproject' ),
			'Transaction'          => __( 'Transaction', 'paywallproject' ),
			'Transactions'         => __( 'Transactions', 'paywallproject' ),
			'Every Stripe charge, refund, and free claim — searchable and filterable.' => __( 'Every Stripe charge, refund, and free claim — searchable and filterable.', 'paywallproject' ),
			'General'              => __( 'General', 'paywallproject' ),
			'Pages'                => __( 'Pages', 'paywallproject' ),
			'Stripe'               => __( 'Stripe', 'paywallproject' ),
			'WooCommerce'          => __( 'WooCommerce', 'paywallproject' ),
			'Captcha'              => __( 'Captcha', 'paywallproject' ),
			'Slack'                => __( 'Slack', 'paywallproject' ),
			'Newsletter Glue'      => __( 'Newsletter Glue', 'paywallproject' ),
			'E-edition'            => __( 'E-edition', 'paywallproject' ),
			'Webhooks'             => __( 'Webhooks', 'paywallproject' ),
			'Abandoned checkout'   => __( 'Abandoned checkout', 'paywallproject' ),
			'Email defaults'       => __( 'Email defaults', 'paywallproject' ),
			'Registration fields'  => __( 'Registration fields', 'paywallproject' ),
			'AI Shield'            => __( 'AI Shield', 'paywallproject' ),
			'Advanced'             => __( 'Advanced', 'paywallproject' ),
			'AI and MCP'           => __( 'AI and MCP', 'paywallproject' ),
		);
		return $map[ $text ] ?? $text;
	}
}
