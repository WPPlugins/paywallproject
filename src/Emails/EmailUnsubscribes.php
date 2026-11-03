<?php
/**
 * Emails that opted out of a kind of marketing email.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Emails;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.

use PaywallProjectAccess\Database\TableRegistry;

/**
 * Emails that opted out of a kind of marketing email ("topic").
 *
 * Stores a site-keyed hash of the address, never the address itself, and is
 * never pruned: an opt-out has to outlive the records that prompted it.
 *
 * @package PaywallProjectAccess\Emails
 */
final class EmailUnsubscribes {

	/**
	 * Keyed hash of an email address, the same for any capitalisation.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	public static function hash( string $email ): string {
		return hash_hmac( 'sha256', strtolower( trim( $email ) ), wp_salt( 'auth' ) );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . TableRegistry::EMAIL_UNSUBSCRIBES;
	}

	/**
	 * Whether an address opted out of a topic.
	 *
	 * @param string $email_hash Keyed email hash.
	 * @param string $topic      Topic key.
	 * @return bool
	 */
	public function has( string $email_hash, string $topic ): bool {
		global $wpdb;
		return null !== $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE email_hash = %s AND topic = %s LIMIT 1', $this->table(), $email_hash, $topic )
		);
	}

	/**
	 * Record an opt-out. Repeating it is harmless.
	 *
	 * @param string $email_hash Keyed email hash.
	 * @param string $topic      Topic key.
	 * @return void
	 */
	public function add( string $email_hash, string $topic ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i ( email_hash, topic, created_at ) VALUES ( %s, %s, %s )',
				$this->table(),
				$email_hash,
				$topic,
				current_time( 'mysql', true )
			)
		);
	}
}
