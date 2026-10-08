<?php
/**
 * Logger that writes to ppaccess_event_log.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

/**
 * Logger that writes to ppaccess_event_log.
 *
 * @package PaywallProjectAccess
 */
final class Logger {

	public const LEVEL_DEBUG    = 'debug';
	public const LEVEL_INFO     = 'info';
	public const LEVEL_NOTICE   = 'notice';
	public const LEVEL_WARNING  = 'warning';
	public const LEVEL_ERROR    = 'error';
	public const LEVEL_CRITICAL = 'critical';

	/**
	 * Constructor.
	 *
	 * @param Settings|null $settings Settings instance.
	 */
	public function __construct( private readonly ?Settings $settings = null ) {}

	/**
	 * Log debug message.
	 *
	 * @param string   $type    Log type.
	 * @param array    $payload Log payload.
	 * @param int|null $user_id User ID.
	 */
	public function debug( string $type, array $payload = array(), ?int $user_id = null ): void {
		if ( ! $this->debug_enabled() ) {
			return;
		}

		$this->write( self::LEVEL_DEBUG, $type, $payload, $user_id );
	}

	/**
	 * Log info message.
	 *
	 * @param string   $type    Log type.
	 * @param array    $payload Log payload.
	 * @param int|null $user_id User ID.
	 */
	public function info( string $type, array $payload = array(), ?int $user_id = null ): void {
		$this->write( self::LEVEL_INFO, $type, $payload, $user_id );
	}

	/**
	 * Log warning message.
	 *
	 * @param string   $type    Log type.
	 * @param array    $payload Log payload.
	 * @param int|null $user_id User ID.
	 */
	public function warning( string $type, array $payload = array(), ?int $user_id = null ): void {
		$this->write( self::LEVEL_WARNING, $type, $payload, $user_id );
	}

	/**
	 * Log error message.
	 *
	 * @param string   $type    Log type.
	 * @param array    $payload Log payload.
	 * @param int|null $user_id User ID.
	 */
	public function error( string $type, array $payload = array(), ?int $user_id = null ): void {
		$this->write( self::LEVEL_ERROR, $type, $payload, $user_id );
	}

	/**
	 * Log event message.
	 *
	 * @param string   $type    Log type.
	 * @param array    $payload Log payload.
	 * @param int|null $user_id User ID.
	 */
	public function event( string $type, array $payload = array(), ?int $user_id = null ): void {
		$this->write( self::LEVEL_INFO, $type, $payload, $user_id );
	}

	/**
	 * Check if debug logging is enabled.
	 *
	 * @return bool
	 */
	private function debug_enabled(): bool {
		return null !== $this->settings && 1 === (int) $this->settings->get( 'debug_logging', 0 );
	}

	/**
	 * Write log entry.
	 *
	 * @param string   $level   Log level.
	 * @param string   $type    Log type.
	 * @param array    $payload Log payload.
	 * @param int|null $user_id User ID.
	 */
	private function write( string $level, string $type, array $payload, ?int $user_id ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ppaccess_event_log';
		$wpdb->insert(
			$table,
			array(
				'user_id'    => $user_id ?? get_current_user_id(),
				'level'      => $level,
				'type'       => $type,
				'payload'    => wp_json_encode( $payload ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
	}
}
