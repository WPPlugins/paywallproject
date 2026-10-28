<?php
/**
 * Schema migrator. Runs dbDelta on activation and version bumps.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Database;

/**
 * Schema migrator. Runs dbDelta on activation and version bumps.
 *
 * @package PaywallProjectAccess
 */
final class Migrator {

	public const OPTION  = 'ppaccess_db_version';
	public const VERSION = '1.10.0';

	/**
	 * Constructor.
	 *
	 * @param Schema $schema Schema instance.
	 */
	public function __construct( private readonly Schema $schema ) {}

	/**
	 * Run migration.
	 */
	public function run(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( $this->schema->tables() as $sql ) {
			dbDelta( $sql );
		}
		update_option( self::OPTION, self::VERSION, false );
	}

	/**
	 * Run migration if version is different.
	 */
	public function maybe_run(): void {
		$current = get_option( self::OPTION, '' );
		if ( self::VERSION !== $current ) {
			$this->run();
		}
	}
}
