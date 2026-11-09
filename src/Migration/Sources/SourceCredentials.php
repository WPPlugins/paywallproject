<?php
/**
 * API keys for hosted import sources, kept for one admin for an hour.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

use Closure;

/**
 * Holds the address and API key an admin pasted for Ghost or Memberful while
 * they import, so each page can be read without asking again.
 *
 * The key is encrypted with a key derived from this site's salts and kept in
 * a transient for that admin only, for an hour after they last used it. It
 * is never sent back to the browser, never put in an option, and never
 * logged.
 *
 * @package PaywallProjectAccess
 */
final class SourceCredentials {

	public const TTL = HOUR_IN_SECONDS;

	private const PREFIX = 'ppaccess_import_key_';

	/**
	 * @param Closure|null $clock `fn(): int`, for tests.
	 */
	public function __construct( private readonly ?Closure $clock = null ) {}

	/**
	 * Keep an admin's credentials for a source.
	 *
	 * @param int                  $user_id Admin.
	 * @param string               $source  Source ID.
	 * @param array<string,string> $values  Such as url and key.
	 * @return void
	 */
	public function put( int $user_id, string $source, array $values ): void {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( (string) wp_json_encode( $values ), $nonce, $this->key() );
		set_transient(
			$this->name( $user_id, $source ),
			array(
				'box' => base64_encode( $nonce . $box ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Stores encrypted bytes.
				'at'  => $this->now(),
			),
			self::TTL
		);
	}

	/**
	 * An admin's credentials for a source, or null when there are none or
	 * they are older than an hour. Reading them keeps them another hour.
	 *
	 * @param int    $user_id Admin.
	 * @param string $source  Source ID.
	 * @return array<string,string>|null
	 */
	public function get( int $user_id, string $source ): ?array {
		$stored = get_transient( $this->name( $user_id, $source ) );
		if ( ! is_array( $stored ) || $this->now() - (int) ( $stored['at'] ?? 0 ) > self::TTL ) {
			return null;
		}
		$raw = base64_decode( (string) ( $stored['box'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reads encrypted bytes.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key() );
		$value = false === $plain ? null : json_decode( $plain, true );
		if ( ! is_array( $value ) ) {
			return null;
		}
		$values = array_map( 'strval', $value );
		$this->put( $user_id, $source, $values );
		return $values;
	}

	/**
	 * Whether an admin has credentials for a source that are under an hour
	 * old, without reading or extending them.
	 *
	 * @param int    $user_id Admin.
	 * @param string $source  Source ID.
	 */
	public function has( int $user_id, string $source ): bool {
		$stored = get_transient( $this->name( $user_id, $source ) );
		return is_array( $stored ) && $this->now() - (int) ( $stored['at'] ?? 0 ) <= self::TTL;
	}

	/**
	 * Forget an admin's credentials for a source.
	 *
	 * @param int    $user_id Admin.
	 * @param string $source  Source ID.
	 * @return void
	 */
	public function forget( int $user_id, string $source ): void {
		delete_transient( $this->name( $user_id, $source ) );
	}

	/**
	 * @param int    $user_id Admin.
	 * @param string $source  Source ID.
	 */
	private function name( int $user_id, string $source ): string {
		return self::PREFIX . md5( $user_id . '|' . $source );
	}

	/**
	 * The encryption key, derived from this site's salts.
	 */
	private function key(): string {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . '|ppaccess-import-source-keys', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Now, or the test clock.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}
}
