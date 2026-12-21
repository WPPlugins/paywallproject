<?php
/**
 * Schema migrator. Runs dbDelta on activation and version bumps.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Database;

use PaywallProjectAccess\Subscriptions\AbandonedCheckoutRepository;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Schema migrator. Runs dbDelta on activation and version bumps.
 *
 * @package PaywallProjectAccess
 */
final class Migrator {

	public const OPTION  = 'ppaccess_db_version';
	public const VERSION = '1.24.7';

	public const LOCK     = 'ppaccess_db_migrating';
	public const LOCK_TTL = 60;

	/**
	 * A table of Checkout Sessions that unreleased builds kept (DB 1.14.4).
	 * Abandoned-checkout recovery asks Stripe which sessions exist instead.
	 */
	public const RETIRED_SESSIONS_TABLE = 'ppaccess_checkout_sessions';

	/** Options and the cron event that went with that table. */
	public const RETIRED_OPTIONS = array( 'ppaccess_checkout_sessions_since', 'ppaccess_checkout_sessions_key' );
	public const RETIRED_EVENT   = 'ppaccess_heartbeat';

	/**
	 * Constructor.
	 *
	 * @param Schema       $schema       Schema instance.
	 * @param Capabilities $capabilities Capability and role registration.
	 */
	public function __construct( private readonly Schema $schema, private readonly Capabilities $capabilities ) {}

	/**
	 * Run pending migrations on every request, not only in wp-admin, so a
	 * REST or front-end write after an auto-update never meets a missing table.
	 * maybe_run() is one autoloaded option read once the version matches.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_run' ) );
	}

	/**
	 * Run migration. The version is stored only once every table exists, so a
	 * host that cannot CREATE keeps retrying instead of recording success.
	 *
	 * @return bool Whether every table exists afterwards.
	 */
	public function run(): bool {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		foreach ( $this->schema->tables() as $sql ) {
			dbDelta( $sql );
		}
		if ( ! $this->tables_exist() || ! $this->columns_exist() ) {
			return false;
		}
		( new AbandonedCheckoutRepository() )->close_legacy( gmdate( 'Y-m-d H:i:s' ) );
		( new LevelRepository() )->refresh_addon_index();
		( new LevelRepository() )->move_included_in();
		$this->drop_retired();
		\PaywallProjectAccess\Emails\EmailService::turn_off_cancellation_once();
		$this->capabilities->add_support_role();
		update_option( self::OPTION, self::VERSION, true );
		return true;
	}

	/**
	 * Remove what unreleased builds kept for the retired session table. Every
	 * step is a no-op once done, and nothing reads any of it, so one that
	 * fails is left for the next migration rather than holding this one.
	 *
	 * @return void
	 */
	private function drop_retired(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . self::RETIRED_SESSIONS_TABLE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops a retired plugin table.
		foreach ( self::RETIRED_OPTIONS as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( self::RETIRED_EVENT );
	}

	/**
	 * Run migration if version is different. One request at a time: the lock
	 * is one INSERT IGNORE on the options table, as WP_Upgrader::create_lock()
	 * does, so exactly one request wins. A lock older than LOCK_TTL is taken
	 * over. A run that could not create its tables keeps the lock, so the
	 * retry waits for LOCK_TTL instead of hitting every request.
	 *
	 * @throws \Throwable Whatever run() threw, after the lock is released.
	 */
	public function maybe_run(): void {
		if ( self::VERSION === get_option( self::OPTION, '' ) ) {
			return;
		}
		$lock = $this->claim_lock();
		if ( null === $lock ) {
			return;
		}
		if ( self::VERSION === $this->stored( self::OPTION ) ) {
			// The request that held the lock before us finished the job.
			$this->release_lock( $lock );
			return;
		}
		try {
			$done = $this->run();
		} catch ( \Throwable $e ) {
			$this->release_lock( $lock );
			throw $e;
		}
		if ( $done ) {
			$this->release_lock( $lock );
		}
	}

	/**
	 * @return string|null The lock value this request owns, or null when another holds it.
	 */
	private function claim_lock(): ?string {
		$value = time() . ':' . wp_generate_uuid4();
		if ( $this->insert_lock( $value ) ) {
			return $value;
		}
		$held = $this->stored( self::LOCK );
		if ( '' === $held || (int) strtok( $held, ':' ) > time() - self::LOCK_TTL ) {
			return null;
		}
		$this->release_lock( $held );
		return $this->insert_lock( $value ) ? $value : null;
	}

	/**
	 * @param string $value Lock value.
	 * @return bool Whether this call created the row.
	 */
	private function insert_lock( string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The row is the lock; add_option() reads then writes and cannot be exclusive.
		$rows = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::LOCK, $value, 'off' ) );
		return 1 === (int) $rows;
	}

	/**
	 * An option's value straight from the table. The options cache can hold a
	 * stale value, or remember a name as missing, for as long as the cache lives.
	 *
	 * @param string $name Option name.
	 * @return string Value, or '' when there is no row.
	 */
	private function stored( string $name ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cache is what this read avoids.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
	}

	/**
	 * Delete the lock only when it still holds this value.
	 *
	 * @param string $value Lock value.
	 * @return void
	 */
	private function release_lock( string $value ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matching on the value keeps one request from deleting another's lock.
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::LOCK,
				'option_value' => $value,
			)
		);
	}

	/**
	 * Whether every column the schema declares exists. dbDelta can create a
	 * table yet fail its ALTER on an older one, and storing the version then
	 * would leave later writes failing on a missing column.
	 *
	 * @return bool
	 */
	private function columns_exist(): bool {
		global $wpdb;
		foreach ( $this->schema->columns() as $table => $declared ) {
			$present = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check right after dbDelta.
			if ( array() !== array_diff( $declared, $present ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @return bool
	 */
	private function tables_exist(): bool {
		global $wpdb;
		foreach ( TableRegistry::names() as $name ) {
			$table = $wpdb->prefix . $name;
			$found = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check right after dbDelta.
			if ( strtolower( $found ) !== strtolower( $table ) ) {
				return false;
			}
		}
		return true;
	}
}
