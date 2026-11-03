<?php
/**
 * Durable record of every support write.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Support;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table, written through wpdb with bound values.

use Closure;
use PaywallProjectAccess\Database\TableRegistry;
use Throwable;

/**
 * Writes one row per operation to ppaccess_audit_log.
 *
 * @package PaywallProjectAccess
 */
final class AuditLog {

	public const RESULT_PENDING   = 'pending';
	public const RESULT_SUCCEEDED = 'succeeded';
	public const RESULT_FAILED    = 'failed';
	public const RESULT_PARTIAL   = 'partial';

	public const KEY_PREFIX = 'ppaccess-';

	private const REDACTED = '[redacted]';

	private const SECRET_KEY_PARTS = array( 'secret', 'password', 'token', 'card', 'cvc', 'api_key', 'apikey', 'authorization' );

	/**
	 * Open a pending row and return its idempotency key.
	 *
	 * @param ActorContext        $actor       Who is acting.
	 * @param string              $target_type Target kind, such as `subscriber` or `transaction`.
	 * @param string              $target_id   Target identifier.
	 * @param array<string,mixed> $input       Operation input. Secret-shaped keys are redacted.
	 * @param string              $stripe_mode `test` or `live`.
	 * @return string Idempotency key, `ppaccess-<uuid>`. Unique across every site that shares a Stripe account.
	 * @throws AuditUnavailableException When the row cannot be written, so no Stripe call runs unrecorded.
	 */
	public function begin( ActorContext $actor, string $target_type, string $target_id, array $input, string $stripe_mode ): string {
		global $wpdb;
		$key      = self::KEY_PREFIX . wp_generate_uuid4();
		$inserted = $wpdb->insert(
			$this->table(),
			array(
				'idempotency_key'   => $key,
				'created_at'        => current_time( 'mysql', true ),
				'actor_user_id'     => $actor->user_id,
				'app_password_uuid' => $actor->app_password_uuid,
				'channel'           => $actor->channel,
				'operation'         => $actor->operation,
				'target_type'       => $target_type,
				'target_id'         => $target_id,
				'input_json'        => wp_json_encode( self::redact( $input ) ),
				'result'            => self::RESULT_PENDING,
				'stripe_mode'       => $stripe_mode,
			)
		);
		if ( false === $inserted || (int) $wpdb->insert_id <= 0 ) {
			throw new AuditUnavailableException();
		}
		return $key;
	}

	/**
	 * Point an open row at its target once the target exists, such as an
	 * account created after the row was opened.
	 *
	 * @param string $key       Key returned by begin().
	 * @param string $target_id Target identifier.
	 * @return void
	 * @throws AuditUnavailableException When no pending row with this key was updated.
	 */
	public function retarget( string $key, string $target_id ): void {
		global $wpdb;
		$updated = $wpdb->update(
			$this->table(),
			array( 'target_id' => $target_id ),
			array(
				'idempotency_key' => $key,
				'result'          => self::RESULT_PENDING,
			)
		);
		if ( ! $updated ) {
			throw new AuditUnavailableException();
		}
	}

	/**
	 * Close a row as succeeded.
	 *
	 * @param string   $key               Key returned by begin().
	 * @param string[] $stripe_object_ids Stripe objects the operation touched.
	 * @param string   $note              Why it succeeded without Stripe, stored in the error column.
	 * @return void
	 */
	public function succeed( string $key, array $stripe_object_ids = array(), string $note = '' ): void {
		$columns = array( 'stripe_object_ids' => wp_json_encode( array_values( $stripe_object_ids ) ) );
		if ( '' !== $note ) {
			$columns['error'] = $note;
		}
		$this->close( $key, self::RESULT_SUCCEEDED, $columns );
	}

	/**
	 * Close a row as partial: Stripe changed, a local write after it threw.
	 * A client must not retry the Stripe step.
	 *
	 * @param string   $key               Key returned by begin().
	 * @param string[] $stripe_object_ids Stripe objects the operation touched.
	 * @param string   $error             What the local write threw.
	 * @return void
	 */
	public function partial( string $key, array $stripe_object_ids, string $error ): void {
		$this->close(
			$key,
			self::RESULT_PARTIAL,
			array(
				'stripe_object_ids' => wp_json_encode( array_values( $stripe_object_ids ) ),
				'error'             => $error,
			)
		);
	}

	/**
	 * Close a row as failed.
	 *
	 * @param string   $key               Key returned by begin().
	 * @param string   $error             Error message.
	 * @param string[] $stripe_object_ids Stripe objects created before the failure.
	 * @return void
	 */
	public function fail( string $key, string $error, array $stripe_object_ids = array() ): void {
		$extra = array( 'error' => $error );
		if ( array() !== $stripe_object_ids ) {
			$extra['stripe_object_ids'] = wp_json_encode( array_values( $stripe_object_ids ) );
		}
		$this->close( $key, self::RESULT_FAILED, $extra );
	}

	/**
	 * Run a local write that calls no Stripe API under its own row, closed as
	 * succeeded when the write returns and failed when it throws. When the
	 * row cannot be opened, begin() throws AuditUnavailableException and the
	 * write does not run.
	 *
	 * @param ActorContext        $actor       Who is acting.
	 * @param string              $target_type Target kind.
	 * @param string              $target_id   Target identifier.
	 * @param array<string,mixed> $input       Operation input. Secret-shaped keys are redacted.
	 * @param Closure             $write       The write. Its return value is returned.
	 * @return mixed
	 * @throws Throwable What the write threw, after the row is closed as failed.
	 */
	public function record( ActorContext $actor, string $target_type, string $target_id, array $input, Closure $write ): mixed {
		$key = $this->begin( $actor, $target_type, $target_id, $input, '' );
		try {
			$result = $write();
		} catch ( Throwable $e ) {
			$this->fail( $key, $e->getMessage() );
			throw $e;
		}
		$this->succeed( $key );
		return $result;
	}

	/**
	 * Newest rows about one target.
	 *
	 * @param string $target_type Target kind, such as `subscriber`.
	 * @param string $target_id   Target identifier.
	 * @param int    $limit       Most rows to return.
	 * @return list<array<string,string|null>>
	 */
	public function for_target( string $target_type, string $target_id, int $limit ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT created_at, actor_user_id, app_password_uuid, channel, operation, input_json, result, error FROM %i WHERE target_type = %s AND target_id = %s ORDER BY id DESC LIMIT %d',
				$this->table(),
				$target_type,
				$target_id,
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Replace secret-shaped values with a marker, at any depth.
	 *
	 * @param array<string|int,mixed> $input Operation input.
	 * @return array<string|int,mixed>
	 */
	public static function redact( array $input ): array {
		$out = array();
		foreach ( $input as $key => $value ) {
			if ( is_string( $key ) && self::is_secret_key( $key ) ) {
				$out[ $key ] = self::REDACTED;
			} elseif ( is_array( $value ) ) {
				$out[ $key ] = self::redact( $value );
			} else {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * @param string $key Input key.
	 * @return bool
	 */
	private static function is_secret_key( string $key ): bool {
		$lower = strtolower( $key );
		foreach ( self::SECRET_KEY_PARTS as $part ) {
			if ( false !== strpos( $lower, $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string              $key    Idempotency key.
	 * @param string              $result Final result.
	 * @param array<string,mixed> $extra  Extra columns.
	 * @return void
	 */
	private function close( string $key, string $result, array $extra ): void {
		global $wpdb;
		$wpdb->update( $this->table(), array( 'result' => $result ) + $extra, array( 'idempotency_key' => $key ) );
	}

	/**
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . TableRegistry::AUDIT_LOG;
	}
}
