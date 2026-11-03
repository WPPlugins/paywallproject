<?php
/**
 * Whether a reader has ever paid, by this site's own records.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Subscriptions;

use PaywallProjectAccess\Database\TableRegistry;
use PaywallProjectAccess\Domain\Subscriber;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Read past every cache on purpose; the error must be seen.

/**
 * Whether a reader may have paid, ever.
 *
 * Abandoned-checkout reminders go only to readers who never have. A reader
 * who has paid may still have a subscription at Stripe that this site can no
 * longer see (its customer ID lost, their address changed since), and a
 * reminder could then lead to a second one.
 *
 * So the burden of proof is on "never paid". It holds only when the site has
 * positive evidence: this plugin's checkout made the account, and every
 * status the account has had since is one that checkout and Stripe's
 * webhooks give an unpaid attempt. Anything else, including an import, a
 * staff edit, a missing or broken history or a source this doesn't know,
 * counts as paid.
 *
 * Each read goes straight to the database, past the object cache, and a
 * failed read is reported as unknown, never as "no".
 *
 * Checkout writes some things before the reader pays, so they aren't signs
 * here: the Stripe customer and subscription IDs, the level, the expiry.
 *
 * @package PaywallProjectAccess\Subscriptions
 */
final class PaymentHistory {

	/**
	 * Written when this plugin's checkout creates the account, before anything
	 * else can touch it. Nothing else writes it.
	 */
	public const META_CHECKOUT_ACCOUNT = '_ppaccess_checkout_account';

	/**
	 * Written by every path that gives an account a plan, a status or Stripe
	 * IDs other than checkout: imports, migrations, staff and MCP tools. The
	 * value names the path.
	 */
	public const META_OUTSIDE_CHECKOUT = '_ppaccess_billing_outside_checkout';

	/** Where an unpaid first payment can take a checkout account. */
	private const UNPAID_STATUSES = array( Subscriber::STATUS_PAST_DUE, Subscriber::STATUS_EXPIRED, Subscriber::STATUS_CANCELED );

	/** What moves an unpaid checkout account there: Stripe's webhooks. */
	private const UNPAID_SOURCES = array( 'webhook', 'gateway' );

	/**
	 * User meta written only once a reader has a plan, a payment, a gift, a
	 * group seat, or billing set up outside checkout. Any value is a sign.
	 */
	private const SIGN_META = array(
		Subscriber::META_PAYMENT_GATEWAY,
		self::META_OUTSIDE_CHECKOUT,
		'_ppaccess_gift_id',
		'_ppaccess_group_id',
		'_ppaccess_group_role',
		'_ppaccess_group_member_status',
		'_ppaccess_renewal_reminder_sent',
		'_ppaccess_renewal_reminders_sent',
	);

	/** Prefix of the WooCommerce integration's access meta. Any value is a sign. */
	private const WOOCOMMERCE_META = '_ppaccess_woocommerce_';

	/**
	 * Record that this plugin's checkout created the account. Call it right
	 * after the account is made, before ppaccess_subscriber_created fires.
	 *
	 * @param int $user_id Reader.
	 */
	public static function mark_checkout_account( int $user_id ): void {
		update_user_meta( $user_id, self::META_CHECKOUT_ACCOUNT, time() );
	}

	/**
	 * Record that the account got a plan, a status or Stripe IDs some way
	 * other than checkout. It then never counts as never-paid.
	 *
	 * @param int    $user_id Reader.
	 * @param string $source  The path, such as csv_import or relink.
	 */
	public static function mark_outside_checkout( int $user_id, string $source ): void {
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::META_OUTSIDE_CHECKOUT, '' !== $source ? $source : 'unknown' );
		}
	}

	/**
	 * Whether the account may have paid. False only for an account this
	 * plugin's checkout made, with no transaction that didn't fail, no gift,
	 * no plan, group seat or WooCommerce access, nothing set up outside
	 * checkout, and a status history that runs unbroken from checkout's
	 * pending account to its status now through Stripe's webhooks alone.
	 *
	 * @param int $user_id Reader.
	 * @return bool|null Null when a read failed.
	 */
	public function paid_before( int $user_id ): ?bool {
		global $wpdb;

		$transaction = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND status <> %s LIMIT 1', $wpdb->prefix . TableRegistry::TRANSACTIONS, $user_id, 'failed' ) );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		if ( null !== $transaction ) {
			return true;
		}

		$gift = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE sender_user_id = %d OR recipient_user_id = %d LIMIT 1', $wpdb->prefix . TableRegistry::GIFT_SUBSCRIPTIONS, $user_id, $user_id ) );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		if ( null !== $gift ) {
			return true;
		}

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE user_id = %d AND meta_key LIKE %s', $wpdb->usermeta, $user_id, '\_ppaccess\_%' ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}
		$checkout_account = false;
		$statuses         = array();
		$histories        = array();
		foreach ( $rows as $row ) {
			$key   = (string) ( $row['meta_key'] ?? '' );
			$value = (string) ( $row['meta_value'] ?? '' );
			if ( '' === $value ) {
				continue;
			}
			if ( in_array( $key, self::SIGN_META, true ) || str_starts_with( $key, self::WOOCOMMERCE_META ) ) {
				return true;
			}
			if ( self::META_CHECKOUT_ACCOUNT === $key ) {
				$checkout_account = true;
			} elseif ( Subscriber::META_STATUS === $key ) {
				$statuses[] = $value;
			} elseif ( Subscriber::META_STATUS_HISTORY === $key ) {
				$histories[] = maybe_unserialize( $value );
			}
		}

		// Only an account checkout made can be shown never to have paid. One
		// made any other way, or by a release before the mark, may have paid
		// somewhere this site can't see.
		if ( ! $checkout_account || 1 !== count( $statuses ) || count( $histories ) > 1 ) {
			return true;
		}
		$history = $histories[0] ?? array();
		if ( ! is_array( $history ) ) {
			return true;
		}

		// Checkout writes pending straight to the meta, with no history entry.
		// From there, each entry must pick up where the last one left off, so
		// no status was written around the history, and the last must be the
		// status now.
		$at = Subscriber::STATUS_PENDING;
		foreach ( $history as $entry ) {
			if ( ! self::unpaid_step( $entry, $at ) ) {
				return true;
			}
			$at = (string) $entry['to'];
		}
		return $at !== $statuses[0];
	}

	/**
	 * Whether a status-history entry is one an unpaid checkout can have: from
	 * the status before it to past_due, expired or canceled, by Stripe's
	 * webhooks. Never a renewal or anything paid by invoice.
	 *
	 * @param mixed  $entry History entry.
	 * @param string $at    Status the account had before it.
	 * @return bool
	 */
	private static function unpaid_step( mixed $entry, string $at ): bool {
		if ( ! is_array( $entry ) || isset( $entry['invoice'] ) || ! is_string( $entry['from'] ?? null ) ) {
			return false;
		}
		return $entry['from'] === $at
			&& in_array( $entry['to'] ?? null, self::UNPAID_STATUSES, true )
			&& in_array( $entry['source'] ?? null, self::UNPAID_SOURCES, true );
	}
}
