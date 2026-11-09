<?php
/**
 * Writes one imported subscriber row.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\PaymentHistory;
use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
use WP_Error;
use WP_User;

/**
 * The one way an imported row reaches an account, shared by the CSV import
 * on the Tools screen and the import-subscribers MCP tool.
 *
 * It writes meta directly and fires no subscriber hooks, so an import sends
 * no welcome email and calls nothing in Stripe. A row is an array with these
 * keys, where null leaves the field alone:
 *
 * - email           string, required.
 * - first_name      ?string, written when not empty.
 * - last_name       ?string, written when not empty.
 * - level_id        ?int.
 * - status          ?string.
 * - expires         ?int Unix time.
 * - customer_id     ?string.
 * - subscription_id ?string.
 * - gateway         ?string.
 * - shipping        array<string,string> name, line1, line2, city, state, postal_code, country. A line is
 *                   written only when it is set and differs from the account's (see shipping_changes()), so
 *                   an empty line never clears a stored one.
 * - phone           ?string, written when not empty.
 * - resubscribe     ?bool, true marks a reader whose old system keeps the billing (META_RESUBSCRIBE).
 *
 * @package PaywallProjectAccess
 */
final class SubscriberImporter {

	public const SHIPPING_LINES = array( 'name', 'line1', 'line2', 'city', 'state', 'postal_code', 'country' );

	/**
	 * When the old system keeps a reader's billing (Memberful, or PayPal through
	 * a WordPress membership plugin), the import marks them with the time. A
	 * marked reader with no subscription here gets the renewal reminder even on
	 * a renewing level, so they subscribe again before their access ends.
	 */
	public const META_RESUBSCRIBE = '_ppaccess_resubscribe';

	/**
	 * The account with this email, created when there is none. A new account
	 * gets a random password and no email.
	 *
	 * @param string $email Valid email.
	 * @return array{user_id:int,created:bool}|WP_Error
	 */
	public function ensure_user( string $email ): array|WP_Error {
		$user = get_user_by( 'email', $email );
		if ( $user instanceof WP_User ) {
			return array(
				'user_id' => (int) $user->ID,
				'created' => false,
			);
		}
		$user_id = wp_create_user( SubscriberAdminService::login_for( $email ), wp_generate_password( 16, true ), $email );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		return array(
			'user_id' => (int) $user_id,
			'created' => true,
		);
	}

	/**
	 * Write a row to an account.
	 *
	 * @param int                 $user_id Account.
	 * @param array<string,mixed> $row     Row; see the class comment.
	 * @param string              $source  Import path, such as csv_import or mcp_import.
	 * @return void
	 */
	public function write( int $user_id, array $row, string $source ): void {
		// An imported reader may have paid somewhere this site never saw.
		PaymentHistory::mark_outside_checkout( $user_id, $source );

		$first_name = (string) ( $row['first_name'] ?? '' );
		$last_name  = (string) ( $row['last_name'] ?? '' );
		if ( '' !== $first_name || '' !== $last_name ) {
			$name_update = array( 'ID' => $user_id );
			if ( '' !== $first_name ) {
				$name_update['first_name'] = $first_name;
			}
			if ( '' !== $last_name ) {
				$name_update['last_name'] = $last_name;
			}
			$display = trim( $first_name . ' ' . $last_name );
			if ( '' !== $display ) {
				$name_update['display_name'] = $display;
			}
			wp_update_user( $name_update );
		}

		$meta = array(
			Subscriber::META_LEVEL_ID        => isset( $row['level_id'] ) ? (int) $row['level_id'] : null,
			Subscriber::META_STATUS          => isset( $row['status'] ) ? (string) $row['status'] : null,
			Subscriber::META_EXPIRES         => isset( $row['expires'] ) ? (int) $row['expires'] : null,
			Subscriber::META_CUSTOMER_ID     => isset( $row['customer_id'] ) ? (string) $row['customer_id'] : null,
			Subscriber::META_SUBSCRIPTION    => isset( $row['subscription_id'] ) ? (string) $row['subscription_id'] : null,
			Subscriber::META_PAYMENT_GATEWAY => isset( $row['gateway'] ) ? (string) $row['gateway'] : null,
		);
		foreach ( $meta as $key => $value ) {
			if ( null !== $value ) {
				update_user_meta( $user_id, $key, $value );
			}
		}

		$stored  = get_user_meta( $user_id, SubscriberAdminService::META_SHIPPING, true );
		$stored  = is_array( $stored ) ? $stored : array();
		$changes = self::shipping_changes( $stored, (array) ( $row['shipping'] ?? array() ) );
		if ( array() !== $changes ) {
			foreach ( $changes as $line => $change ) {
				$stored[ $line ] = $change['new'];
			}
			update_user_meta( $user_id, SubscriberAdminService::META_SHIPPING, $stored );
		}
		$phone = (string) ( $row['phone'] ?? '' );
		if ( '' !== $phone ) {
			update_user_meta( $user_id, '_ppaccess_phone', $phone );
		}
		if ( ! empty( $row['resubscribe'] ) ) {
			update_user_meta( $user_id, self::META_RESUBSCRIBE, time() );
		}
	}

	/**
	 * A CSV record as a row, read the way the Tools import always has: a
	 * present column is written even when empty, except subscription_id.
	 *
	 * @param array<string,mixed> $record Columns by lowercase header.
	 * @return array<string,mixed>|null Null when the email is not valid.
	 */
	public static function from_csv( array $record ): ?array {
		$email = isset( $record['email'] ) ? sanitize_email( (string) $record['email'] ) : '';
		if ( ! is_email( $email ) ) {
			return null;
		}
		$expires = null;
		if ( isset( $record['expires'] ) ) {
			$ts      = is_numeric( $record['expires'] ) ? (int) $record['expires'] : strtotime( (string) $record['expires'] );
			$expires = $ts ? (int) $ts : null;
		}
		$text            = static fn( string $key ): ?string => isset( $record[ $key ] ) ? sanitize_text_field( (string) $record[ $key ] ) : null;
		$subscription_id = (string) $text( 'subscription_id' );
		$shipping        = array();
		foreach ( self::SHIPPING_LINES as $line ) {
			$shipping[ $line ] = (string) $text( 'shipping_' . $line );
		}
		return array(
			'email'           => $email,
			'first_name'      => $text( 'first_name' ),
			'last_name'       => $text( 'last_name' ),
			'level_id'        => isset( $record['level_id'] ) ? (int) $record['level_id'] : null,
			'status'          => isset( $record['status'] ) ? sanitize_key( (string) $record['status'] ) : null,
			'expires'         => $expires,
			'customer_id'     => $text( 'customer_id' ),
			'subscription_id' => '' !== $subscription_id ? $subscription_id : null,
			'gateway'         => $text( 'gateway' ),
			'shipping'        => $shipping,
			'phone'           => $text( 'phone' ),
		);
	}

	/**
	 * Read a CSV stream into records keyed by lowercase header. The header may
	 * start with a UTF-8 byte order mark, as Excel's "CSV UTF-8" writes it,
	 * and the file may use commas, semicolons, or tabs. Blank lines are
	 * skipped. A short row has only the columns it reaches. A long row is cut
	 * back when the extra values are empty, and refused otherwise.
	 *
	 * @param resource $handle Readable stream.
	 * @return array{records:list<array{line:int,record:array<string,string>}>,errors:list<array{line:int,message:string}>}
	 */
	public static function read_csv( $handle ): array {
		$records = array();
		$errors  = array();
		$first   = (string) fgets( $handle );
		$first   = str_starts_with( $first, "\xEF\xBB\xBF" ) ? substr( $first, 3 ) : $first;
		$counts  = array(
			','  => substr_count( $first, ',' ),
			';'  => substr_count( $first, ';' ),
			"\t" => substr_count( $first, "\t" ),
		);
		arsort( $counts );
		$delimiter = (string) array_key_first( $counts );
		$header    = str_getcsv( rtrim( $first, "\r\n" ), $delimiter, '"', '' );
		$header    = array_map( static fn( mixed $name ): string => strtolower( trim( (string) $name ) ), $header );
		$width     = count( $header );
		$line      = 1;
		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Standard CSV reading pattern.
		while ( false !== ( $row = fgetcsv( $handle, null, $delimiter, '"', '' ) ) ) {
			++$line;
			if ( array( null ) === $row || ( 1 === count( $row ) && '' === trim( (string) $row[0] ) ) ) {
				continue;
			}
			$row = array_map( static fn( mixed $value ): string => (string) $value, $row );
			if ( count( $row ) > $width ) {
				if ( '' !== trim( implode( '', array_slice( $row, $width ) ) ) ) {
					$errors[] = array(
						'line'    => $line,
						/* translators: 1: values in the row, 2: columns in the header. */
						'message' => sprintf( __( 'It has %1$d values, but the header has %2$d columns.', 'paywallproject' ), count( $row ), $width ),
					);
					continue;
				}
				$row = array_slice( $row, 0, $width );
			}
			$records[] = array(
				'line'   => $line,
				// A short row leaves its missing columns out, so their fields keep their values.
				'record' => array_combine( array_slice( $header, 0, count( $row ) ), $row ),
			);
		}
		return array(
			'records' => $records,
			'errors'  => $errors,
		);
	}

	/**
	 * Every shipping line, sanitized, with the country upper-cased.
	 *
	 * @param array<string,mixed> $lines Lines by name.
	 * @return array<string,string>
	 */
	public static function shipping( array $lines ): array {
		$shipping = array();
		foreach ( self::SHIPPING_LINES as $line ) {
			$shipping[ $line ] = sanitize_text_field( (string) ( $lines[ $line ] ?? '' ) );
		}
		$shipping['country'] = strtoupper( $shipping['country'] );
		return $shipping;
	}

	/**
	 * The shipping lines a row would change on an account.
	 *
	 * Lines are compared after trimming, collapsing whitespace and ignoring
	 * case, and a missing line counts as empty. Checkout stores only the lines
	 * it was given, so "no line2 key" and "line2 is empty" are the same. A line
	 * the row leaves empty is not a change: an import never clears a stored
	 * line.
	 *
	 * @param array<string,mixed> $stored The account's _ppaccess_shipping_address.
	 * @param array<string,mixed> $source The row's shipping lines.
	 * @return array<string,array{old:string,new:string}> By line, in SHIPPING_LINES order.
	 */
	public static function shipping_changes( array $stored, array $source ): array {
		$source  = self::shipping( $source );
		$changes = array();
		foreach ( self::SHIPPING_LINES as $line ) {
			$new = self::squash( $source[ $line ] );
			if ( '' === $new ) {
				continue;
			}
			$old = self::squash( is_scalar( $stored[ $line ] ?? null ) ? (string) $stored[ $line ] : '' );
			if ( mb_strtolower( $old ) !== mb_strtolower( $new ) ) {
				$changes[ $line ] = array(
					'old' => $old,
					'new' => $new,
				);
			}
		}
		return $changes;
	}

	/**
	 * A value trimmed, with each run of whitespace made one space.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function squash( string $value ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}
}
