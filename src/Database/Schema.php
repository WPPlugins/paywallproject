<?php
/**
 * Database schema definitions for PaywallProject.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Database;

/**
 * Database schema definitions for PaywallProject.
 *
 * @package PaywallProjectAccess
 */
final class Schema {

	/**
	 * Get table schema definitions.
	 *
	 * @return array Table schemas.
	 */
	public function tables(): array {
		global $wpdb;
		$prefix           = $wpdb->prefix;
		$charset_collate  = $wpdb->get_charset_collate();
		$levels           = $prefix . TableRegistry::LEVELS;
		$transactions     = $prefix . TableRegistry::TRANSACTIONS;
		$coupons          = $prefix . TableRegistry::COUPONS;
		$gifts            = $prefix . TableRegistry::GIFT_SUBSCRIPTIONS;
		$article_gifts    = $prefix . TableRegistry::ARTICLE_GIFTS;
		$ip_exceptions    = $prefix . TableRegistry::IP_EXCEPTIONS;
		$ip_blocker       = $prefix . TableRegistry::IP_BLOCKER;
		$meter_events     = $prefix . TableRegistry::METER_EVENTS;
		$reading_history  = $prefix . TableRegistry::READING_HISTORY;
		$paywall_displays = $prefix . TableRegistry::PAYWALL_DISPLAYS;
		$event_log        = $prefix . TableRegistry::EVENT_LOG;
		$email_log        = $prefix . TableRegistry::EMAIL_LOG;
		$webhook_events   = $prefix . TableRegistry::WEBHOOK_EVENTS;
		$audit_log        = $prefix . TableRegistry::AUDIT_LOG;
		$abandoned        = $prefix . TableRegistry::ABANDONED_CHECKOUTS;
		$leads            = $prefix . TableRegistry::CHECKOUT_LEADS;
		$unsubscribes     = $prefix . TableRegistry::EMAIL_UNSUBSCRIBES;
		$addons           = $prefix . TableRegistry::ADDONS;
		$extras           = $prefix . TableRegistry::EXTRAS;
		$extra_orders     = $prefix . TableRegistry::EXTRA_ORDERS;

		return array(
			"CREATE TABLE {$levels} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				slug VARCHAR(100) NOT NULL,
				name VARCHAR(190) NOT NULL,
				description LONGTEXT NULL,
				price DECIMAL(12,2) NOT NULL DEFAULT 0,
				currency VARCHAR(8) NOT NULL DEFAULT 'USD',
				`interval` VARCHAR(16) NOT NULL DEFAULT 'month',
				interval_count SMALLINT UNSIGNED NOT NULL DEFAULT 1,
				trial_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				trial_type VARCHAR(16) NOT NULL DEFAULT 'none',
				trial_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
				trial_period_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				trial_period_unit VARCHAR(16) NOT NULL DEFAULT 'month',
				trial_discount_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
				post_types LONGTEXT NULL,
				taxonomies LONGTEXT NULL,
				access_rules LONGTEXT NULL,
				recurring TINYINT(1) NOT NULL DEFAULT 1,
				form_fields LONGTEXT NULL,
				checkout_form_layout VARCHAR(16) NOT NULL DEFAULT 'global',
				checkout_page_template VARCHAR(16) NOT NULL DEFAULT 'global',
				stripe_product_id VARCHAR(190) NULL,
				stripe_price_id VARCHAR(190) NULL,
				group_accounts TINYINT(1) NOT NULL DEFAULT 0,
				group_seats SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				article_gifts TINYINT(1) NOT NULL DEFAULT 0,
				article_gifts_quota SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				article_gifts_scope VARCHAR(16) NOT NULL DEFAULT 'all',
				article_gifts_terms LONGTEXT NULL,
				meter_opt_out TINYINT(1) NOT NULL DEFAULT 0,
				meter_opt_out_days SMALLINT UNSIGNED NOT NULL DEFAULT 1,
				meter_opt_out_label VARCHAR(190) NOT NULL DEFAULT '',
				free_signup_password TINYINT(1) NOT NULL DEFAULT 0,
				free_signup_otp TINYINT(1) NOT NULL DEFAULT 0,
				surcharge_enabled TINYINT(1) NOT NULL DEFAULT 0,
				surcharge_amount_cents INT UNSIGNED NOT NULL DEFAULT 0,
				surcharge_postal_codes LONGTEXT NULL,
				postal_codes_mode VARCHAR(8) NOT NULL DEFAULT 'any',
				postal_codes LONGTEXT NULL,
				postal_codes_notice LONGTEXT NULL,
				postal_codes_alt_level BIGINT UNSIGNED NOT NULL DEFAULT 0,
				tos_enabled TINYINT(1) NOT NULL DEFAULT 0,
				tos_text LONGTEXT NULL,
				hidden_from_subscribe TINYINT(1) NOT NULL DEFAULT 0,
				disable_direct_signup TINYINT(1) NOT NULL DEFAULT 0,
				addon TINYINT(1) NOT NULL DEFAULT 0,
				plan_change_billing VARCHAR(16) NOT NULL DEFAULT '',
				addon_included_in LONGTEXT NULL,
				offer_levels LONGTEXT NULL,
				offer_extras LONGTEXT NULL,
				include_levels LONGTEXT NULL,
				addons_account_only TINYINT(1) NOT NULL DEFAULT 0,
				addon_sale_price DECIMAL(12,2) NULL,
				addon_sale_starts DATETIME NULL,
				addon_sale_ends DATETIME NULL,
				free_email_domains LONGTEXT NULL,
				domain_notice LONGTEXT NULL,
				subscribe_button_label VARCHAR(190) NOT NULL DEFAULT '',
				custom_amount_enabled TINYINT(1) NOT NULL DEFAULT 0,
				custom_amount_min DECIMAL(12,2) NOT NULL DEFAULT 0,
				custom_amount_max DECIMAL(12,2) NOT NULL DEFAULT 0,
				custom_amount_default DECIMAL(12,2) NOT NULL DEFAULT 0,
				position INT NOT NULL DEFAULT 0,
				status VARCHAR(16) NOT NULL DEFAULT 'active',
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY slug (slug),
				KEY status_position (status, position)
			) {$charset_collate};",

			"CREATE TABLE {$transactions} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				level_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				gateway VARCHAR(32) NOT NULL DEFAULT 'stripe',
				gateway_txn_id VARCHAR(190) NULL,
				gateway_session_id VARCHAR(190) NULL,
				amount DECIMAL(12,2) NOT NULL DEFAULT 0,
				amount_refunded DECIMAL(12,2) NOT NULL DEFAULT 0,
				currency VARCHAR(8) NOT NULL DEFAULT 'USD',
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				metadata LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY user_id (user_id),
				KEY level_id (level_id),
				KEY status (status),
				KEY created_at (created_at),
				UNIQUE KEY gateway_txn (gateway, gateway_txn_id)
			) {$charset_collate};",

			"CREATE TABLE {$coupons} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				code VARCHAR(64) NOT NULL,
				type VARCHAR(16) NOT NULL DEFAULT 'percent',
				value DECIMAL(12,2) NOT NULL DEFAULT 0,
				currency VARCHAR(8) NULL,
				max_redemptions INT UNSIGNED NULL,
				redemptions INT UNSIGNED NOT NULL DEFAULT 0,
				expires_at DATETIME NULL,
				level_ids LONGTEXT NULL,
				duration VARCHAR(16) NOT NULL DEFAULT 'once',
				duration_in_months SMALLINT UNSIGNED NULL,
				stripe_coupon_id VARCHAR(190) NULL,
				stripe_promo_id VARCHAR(190) NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'active',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY code (code),
				KEY status (status)
			) {$charset_collate};",

			"CREATE TABLE {$gifts} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				sender_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				purchaser_first_name VARCHAR(100) NULL,
				purchaser_last_name VARCHAR(100) NULL,
				purchaser_email VARCHAR(190) NOT NULL DEFAULT '',
				recipient_first_name VARCHAR(100) NULL,
				recipient_last_name VARCHAR(100) NULL,
				recipient_email VARCHAR(190) NOT NULL,
				recipient_user_id BIGINT UNSIGNED NULL,
				level_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				amount DECIMAL(12,2) NOT NULL DEFAULT 0,
				currency VARCHAR(8) NOT NULL DEFAULT 'USD',
				coupon_id BIGINT UNSIGNED NULL,
				coupon_code VARCHAR(64) NULL,
				stripe_payment_intent_id VARCHAR(190) NULL,
				stripe_customer_id VARCHAR(190) NULL,
				delivery_at DATETIME NULL,
				delivered_at DATETIME NULL,
				redeemed_at DATETIME NULL,
				paid_at DATETIME NULL,
				reminder_sent_at DATETIME NULL,
				last_email_sent_at DATETIME NULL,
				transaction_id BIGINT UNSIGNED NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending_payment',
				message LONGTEXT NULL,
				redeem_token VARCHAR(64) NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY sender (sender_user_id),
				KEY purchaser_email (purchaser_email),
				KEY recipient (recipient_user_id),
				KEY recipient_email (recipient_email),
				KEY status (status),
				KEY delivery (status, delivery_at),
				KEY payment_intent (stripe_payment_intent_id),
				UNIQUE KEY redeem_token (redeem_token)
			) {$charset_collate};",

			// Gift links for individual articles. A subscriber gift (`kind` =
			// subscriber) is one link = one reader: `status` moves active ->
			// redeemed the first time the link is opened, and `claim_hash` records
			// which browser claimed it so that reader (and only that reader) can
			// reload the page until expires_at. A staff share link (`kind` = staff)
			// stays active and counts each new browser in `opens`, up to
			// `max_opens` (0 = no limit).
			"CREATE TABLE {$article_gifts} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				sender_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				token VARCHAR(64) NOT NULL,
				recipient_email VARCHAR(190) NOT NULL DEFAULT '',
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				claim_hash VARCHAR(64) NULL,
				kind VARCHAR(16) NOT NULL DEFAULT 'subscriber',
				max_opens INT UNSIGNED NOT NULL DEFAULT 0,
				opens INT UNSIGNED NOT NULL DEFAULT 0,
				expires_at DATETIME NOT NULL,
				redeemed_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY token (token),
				KEY sender_created (sender_user_id, created_at),
				KEY kind_created (kind, created_at),
				KEY post_id (post_id),
				KEY status (status),
				KEY expires_at (expires_at)
			) {$charset_collate};",

			"CREATE TABLE {$ip_exceptions} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				group_name VARCHAR(190) NOT NULL,
				cidr VARCHAR(64) NOT NULL,
				level_id BIGINT UNSIGNED NULL,
				notes LONGTEXT NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'active',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY status (status)
			) {$charset_collate};",

			"CREATE TABLE {$ip_blocker} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				ip VARBINARY(16) NOT NULL,
				ip_text VARCHAR(45) NOT NULL,
				post_id BIGINT UNSIGNED NOT NULL,
				viewed_at DATETIME NOT NULL,
				fingerprint VARCHAR(64) NULL,
				PRIMARY KEY (id),
				UNIQUE KEY ip_post (ip_text, post_id),
				KEY ip_text (ip_text),
				KEY post_id (post_id),
				KEY viewed_at (viewed_at)
			) {$charset_collate};",

			"CREATE TABLE {$meter_events} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NULL,
				session_hash VARCHAR(64) NOT NULL,
				post_id BIGINT UNSIGNED NOT NULL,
				viewed_at DATETIME NOT NULL,
				source VARCHAR(16) NOT NULL DEFAULT 'web',
				PRIMARY KEY (id),
				KEY session_hash (session_hash),
				KEY user_id (user_id),
				KEY post_id (post_id),
				KEY viewed_at (viewed_at)
			) {$charset_collate};",

			// One row per subscriber, per article, per day. view_date exists so
			// that uniqueness can be enforced in the index rather than checked
			// with a read before every insert: a subscriber re-opening the same
			// story ten times is one fact, not ten.
			//
			// Its own table rather than a couple of columns bolted onto
			// meter_events, which is what this started as. Adding a UNIQUE key to
			// a table that already holds rows means the ALTER fails on the first
			// duplicate, and dbDelta swallows that error — so on any site with
			// existing meter rows the index would silently not exist, INSERT
			// IGNORE would stop collapsing repeat views, and the table would grow
			// per page load instead of per article per day. A fresh table cannot
			// fail that way, and it keeps this feature's retention from quietly
			// changing the meter's.
			"CREATE TABLE {$reading_history} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				session_hash VARCHAR(64) NOT NULL DEFAULT '',
				post_id BIGINT UNSIGNED NOT NULL,
				viewed_at DATETIME NOT NULL,
				view_date DATE NOT NULL,
				source VARCHAR(16) NOT NULL DEFAULT 'web',
				PRIMARY KEY (id),
				UNIQUE KEY user_post_day (user_id, post_id, view_date),
				KEY user_id (user_id),
				KEY post_id (post_id),
				KEY viewed_at (viewed_at)
			) {$charset_collate};",

			"CREATE TABLE {$paywall_displays} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NULL,
				session_hash VARCHAR(64) NOT NULL,
				post_id BIGINT UNSIGNED NULL,
				display_type VARCHAR(32) NOT NULL,
				location VARCHAR(64) NULL,
				action VARCHAR(20) NOT NULL DEFAULT 'view',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY user_id (user_id),
				KEY session_hash (session_hash),
				KEY post_id (post_id),
				KEY display_type (display_type),
				KEY action (action),
				KEY created_at (created_at)
			) {$charset_collate};",

			"CREATE TABLE {$event_log} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NULL,
				level VARCHAR(16) NOT NULL DEFAULT 'info',
				type VARCHAR(64) NOT NULL,
				payload LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY type (type),
				KEY level (level),
				KEY user_id (user_id),
				KEY created_at (created_at)
			) {$charset_collate};",

			"CREATE TABLE {$email_log} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NULL,
				template VARCHAR(64) NOT NULL,
				subject VARCHAR(255) NULL,
				to_email VARCHAR(190) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'queued',
				error LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY template (template),
				KEY status (status),
				KEY user_id (user_id)
			) {$charset_collate};",

			"CREATE TABLE {$webhook_events} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				gateway VARCHAR(32) NOT NULL DEFAULT 'stripe',
				event_id VARCHAR(190) NOT NULL,
				event_type VARCHAR(190) NOT NULL,
				processed_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY gateway_event (gateway, event_id)
			) {$charset_collate};",

			"CREATE TABLE {$audit_log} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				created_at DATETIME NOT NULL,
				actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				app_password_uuid VARCHAR(36) NULL,
				channel VARCHAR(16) NOT NULL,
				operation VARCHAR(64) NOT NULL,
				target_type VARCHAR(32) NOT NULL DEFAULT '',
				target_id VARCHAR(190) NOT NULL DEFAULT '',
				input_json LONGTEXT NULL,
				result VARCHAR(16) NOT NULL DEFAULT 'pending',
				error LONGTEXT NULL,
				stripe_mode VARCHAR(8) NOT NULL DEFAULT '',
				stripe_object_ids LONGTEXT NULL,
				idempotency_key VARCHAR(64) NULL,
				PRIMARY KEY (id),
				KEY target (target_type, target_id),
				KEY actor_user_id (actor_user_id),
				KEY created_at (created_at),
				UNIQUE KEY idempotency_key (idempotency_key)
			) {$charset_collate};",

			"CREATE TABLE {$abandoned} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				email VARCHAR(190) NOT NULL,
				email_hash CHAR(64) NOT NULL,
				level_id BIGINT UNSIGNED NOT NULL,
				coupon_code VARCHAR(64) NOT NULL DEFAULT '',
				path VARCHAR(16) NOT NULL,
				session_id VARCHAR(255) NOT NULL DEFAULT '',
				session_ids TEXT NULL,
				checkout_key VARCHAR(40) NOT NULL DEFAULT '',
				generation VARCHAR(40) NOT NULL DEFAULT '',
				return_url TEXT NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'open',
				reminders_sent TINYINT UNSIGNED NOT NULL DEFAULT 0,
				send_state VARCHAR(16) NOT NULL DEFAULT '',
				send_claim VARCHAR(40) NOT NULL DEFAULT '',
				send_failures TINYINT UNSIGNED NOT NULL DEFAULT 0,
				started_at DATETIME NOT NULL,
				activity_at DATETIME NOT NULL,
				abandoned_at DATETIME NULL,
				last_reminded_at DATETIME NULL,
				closed_at DATETIME NULL,
				open_user_id BIGINT UNSIGNED NULL,
				PRIMARY KEY (id),
				UNIQUE KEY open_user_id (open_user_id),
				KEY user_status (user_id, status),
				KEY email_hash (email_hash),
				KEY status (status),
				KEY started_at (started_at),
				KEY abandoned_at (abandoned_at)
			) {$charset_collate};",

			"CREATE TABLE {$unsubscribes} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				email_hash CHAR(64) NOT NULL,
				topic VARCHAR(32) NOT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY email_topic (email_hash, topic)
			) {$charset_collate};",

			"CREATE TABLE {$leads} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				email VARCHAR(190) NOT NULL,
				email_hash CHAR(64) NOT NULL,
				level_id BIGINT UNSIGNED NOT NULL,
				return_url TEXT NULL,
				consent TINYINT UNSIGNED NOT NULL DEFAULT 0,
				ip_hash CHAR(64) NOT NULL DEFAULT '',
				user_agent_hash CHAR(64) NOT NULL DEFAULT '',
				status VARCHAR(16) NOT NULL DEFAULT 'open',
				reminders_sent TINYINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				last_reminded_at DATETIME NULL,
				PRIMARY KEY (id),
				UNIQUE KEY email_level (email_hash, level_id),
				KEY status_updated (status, updated_at),
				KEY created_at (created_at)
			) {$charset_collate};",

			// subscription_id is NULL for a one-time add-on: a unique key allows many NULLs.
			"CREATE TABLE {$addons} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				level_id BIGINT UNSIGNED NOT NULL,
				status VARCHAR(20) NOT NULL,
				expires_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
				subscription_id VARCHAR(190) NULL,
				customer_id VARCHAR(190) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY user_level (user_id, level_id),
				UNIQUE KEY subscription_id (subscription_id),
				KEY level_id (level_id)
			) {$charset_collate};",

			"CREATE TABLE {$extras} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL DEFAULT '',
				description TEXT NULL,
				image_ids TEXT NULL,
				price DECIMAL(12,2) NOT NULL DEFAULT 0,
				currency VARCHAR(3) NOT NULL DEFAULT 'USD',
				billing VARCHAR(8) NOT NULL DEFAULT 'once',
				physical TINYINT(1) NOT NULL DEFAULT 0,
				sizes TEXT NULL,
				stock INT NULL,
				included_in TEXT NULL,
				status VARCHAR(12) NOT NULL DEFAULT 'active',
				position INT NOT NULL DEFAULT 0,
				stripe_product_id VARCHAR(190) NOT NULL DEFAULT '',
				stripe_price_id VARCHAR(190) NOT NULL DEFAULT '',
				sale_price DECIMAL(12,2) NULL,
				sale_starts DATETIME NULL,
				sale_ends DATETIME NULL,
				level_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY status (status)
			) {$charset_collate};",

			"CREATE TABLE {$extra_orders} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				extra_id BIGINT UNSIGNED NOT NULL,
				status VARCHAR(20) NOT NULL,
				size VARCHAR(100) NOT NULL DEFAULT '',
				quantity INT NOT NULL DEFAULT 1,
				amount_cents BIGINT NOT NULL DEFAULT 0,
				currency VARCHAR(3) NOT NULL DEFAULT 'USD',
				subscription_id VARCHAR(190) NOT NULL DEFAULT '',
				payment_intent_id VARCHAR(190) NOT NULL DEFAULT '',
				ship_to TEXT NULL,
				carrier VARCHAR(40) NOT NULL DEFAULT '',
				tracking_number VARCHAR(190) NOT NULL DEFAULT '',
				shipped_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
				expires_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
				approve_url VARCHAR(500) NOT NULL DEFAULT '',
				gift_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY user_id (user_id),
				KEY gift_id (gift_id),
				KEY extra_status (extra_id, status),
				KEY status (status),
				KEY subscription_id (subscription_id),
				KEY payment_intent_id (payment_intent_id)
			) {$charset_collate};",
		);
	}

	/**
	 * @return string[]
	 */
	public function table_names(): array {
		return TableRegistry::names();
	}

	/**
	 * Column names each table declares, read from the CREATE TABLE statements
	 * so the list cannot drift from them.
	 *
	 * @return array<string,string[]> Full table name => lowercase column names.
	 */
	public function columns(): array {
		$columns = array();
		foreach ( $this->tables() as $sql ) {
			if ( ! preg_match( '/CREATE TABLE\s+(\S+)\s*\(/i', $sql, $head, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			$start = $head[0][1] + strlen( $head[0][0] );
			$body  = substr( $sql, $start, (int) strrpos( $sql, ')' ) - $start );
			foreach ( explode( "\n", $body ) as $line ) {
				if ( ! preg_match( '/^\s*`?([A-Za-z_][A-Za-z0-9_]*)`?\s+[A-Za-z]/', $line, $found ) ) {
					continue;
				}
				if ( in_array( strtoupper( $found[1] ), array( 'PRIMARY', 'KEY', 'UNIQUE', 'INDEX', 'FULLTEXT', 'SPATIAL', 'CONSTRAINT', 'FOREIGN', 'CHECK' ), true ) ) {
					continue;
				}
				$columns[ $head[1][0] ][] = strtolower( $found[1] );
			}
		}
		return $columns;
	}
}
