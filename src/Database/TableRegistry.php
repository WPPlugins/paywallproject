<?php
/**
 * Canonical custom table names.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Database;

/**
 * Canonical custom table names.
 *
 * @package PaywallProjectAccess
 */
final class TableRegistry {

	public const LEVELS              = 'ppaccess_levels';
	public const TRANSACTIONS        = 'ppaccess_transactions';
	public const COUPONS             = 'ppaccess_coupons';
	public const GIFT_SUBSCRIPTIONS  = 'ppaccess_gift_subscriptions';
	public const ARTICLE_GIFTS       = 'ppaccess_article_gifts';
	public const IP_EXCEPTIONS       = 'ppaccess_ip_exceptions';
	public const IP_BLOCKER          = 'ppaccess_ip_blocker';
	public const METER_EVENTS        = 'ppaccess_meter_events';
	public const READING_HISTORY     = 'ppaccess_reading_history';
	public const PAYWALL_DISPLAYS    = 'ppaccess_paywall_displays';
	public const EVENT_LOG           = 'ppaccess_event_log';
	public const EMAIL_LOG           = 'ppaccess_email_log';
	public const WEBHOOK_EVENTS      = 'ppaccess_webhook_events';
	public const AUDIT_LOG           = 'ppaccess_audit_log';
	public const ABANDONED_CHECKOUTS = 'ppaccess_abandoned_checkouts';
	public const EMAIL_UNSUBSCRIBES  = 'ppaccess_email_unsubscribes';
	public const CHECKOUT_LEADS      = 'ppaccess_checkout_leads';
	public const ADDONS              = 'ppaccess_addons';
	public const EXTRAS              = 'ppaccess_extras';
	public const EXTRA_ORDERS        = 'ppaccess_extra_orders';

	private const NAMES = array(
		self::LEVELS,
		self::TRANSACTIONS,
		self::COUPONS,
		self::GIFT_SUBSCRIPTIONS,
		self::ARTICLE_GIFTS,
		self::IP_EXCEPTIONS,
		self::IP_BLOCKER,
		self::METER_EVENTS,
		self::READING_HISTORY,
		self::PAYWALL_DISPLAYS,
		self::EVENT_LOG,
		self::EMAIL_LOG,
		self::WEBHOOK_EVENTS,
		self::AUDIT_LOG,
		self::ABANDONED_CHECKOUTS,
		self::EMAIL_UNSUBSCRIBES,
		self::CHECKOUT_LEADS,
		self::ADDONS,
		self::EXTRAS,
		self::EXTRA_ORDERS,
	);

	/**
	 * @return string[]
	 */
	public static function names(): array {
		return self::NAMES;
	}
}
