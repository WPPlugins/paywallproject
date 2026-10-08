<?php
/**
 * WooCommerce product-to-level mappings.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\WooCommerce;

/**
 * Stores the WooCommerce catalog IDs assigned to Paywall Project levels.
 *
 * The option deliberately lives outside the levels table. WooCommerce is an
 * optional dependency and keeping its IDs in a non-autoloaded option means a
 * disabled integration has no schema or runtime coupling to it.
 */
final class MappingRepository {

	/** Option key containing level mappings. */
	public const OPTION_KEY = 'ppaccess_woocommerce_level_mappings';

	/**
	 * Return all normalized mappings, keyed by level ID.
	 *
	 * @return array<int,array{product_ids:array<int,int>,disable_welcome_email:bool}>
	 */
	public function all(): array {
		$raw = get_option( self::OPTION_KEY, array() );
		return $this->sanitize_all( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Get one level mapping.
	 *
	 * @param int $level_id Paywall Project level ID.
	 * @return array{product_ids:array<int,int>,disable_welcome_email:bool}|null
	 */
	public function for_level( int $level_id ): ?array {
		$level_id = absint( $level_id );
		$all      = $this->all();
		return $level_id > 0 && isset( $all[ $level_id ] ) ? $all[ $level_id ] : null;
	}

	/**
	 * Save a level mapping.
	 *
	 * @param int        $level_id              Paywall Project level ID.
	 * @param array<int> $product_ids           Woo product/variation IDs.
	 * @param bool       $disable_welcome_email Whether to suppress the PP welcome email.
	 * @return void
	 */
	public function save( int $level_id, array $product_ids, bool $disable_welcome_email = false ): void {
		$level_id = absint( $level_id );
		if ( $level_id <= 0 ) {
			return;
		}

		$all = $this->all();
		$ids = $this->sanitize_ids( $product_ids );
		if ( empty( $ids ) && ! $disable_welcome_email ) {
			unset( $all[ $level_id ] );
		} else {
			$all[ $level_id ] = array(
				'product_ids'           => $ids,
				'disable_welcome_email' => $disable_welcome_email,
			);
		}
		$this->persist( $all );
	}

	/**
	 * Remove one level mapping.
	 *
	 * @param int $level_id Paywall Project level ID.
	 * @return void
	 */
	public function delete( int $level_id ): void {
		$all = $this->all();
		unset( $all[ absint( $level_id ) ] );
		$this->persist( $all );
	}

	/**
	 * Find a mapped level for a Woo line item.
	 *
	 * A variation is intentionally checked before its parent product. If the
	 * same ID is assigned to more than one level, the lowest numeric level ID
	 * wins so the result is stable rather than dependent on option insertion
	 * order. Callers pass zero for IDs that are not present on a line item.
	 *
	 * @param int $variation_id Variation ID, if any.
	 * @param int $product_id   Parent/simple product ID, if any.
	 * @return int|null Matched level ID.
	 */
	public function find_level( int $variation_id, int $product_id ): ?int {
		$variation_id = absint( $variation_id );
		$product_id   = absint( $product_id );
		$all          = $this->all();
		ksort( $all, SORT_NUMERIC );

		if ( $variation_id > 0 ) {
			foreach ( $all as $level_id => $mapping ) {
				if ( in_array( $variation_id, $mapping['product_ids'], true ) ) {
					return (int) $level_id;
				}
			}
		}
		if ( $product_id > 0 ) {
			foreach ( $all as $level_id => $mapping ) {
				if ( in_array( $product_id, $mapping['product_ids'], true ) ) {
					return (int) $level_id;
				}
			}
		}

		return null;
	}

	/**
	 * Whether a level mapping suppresses the welcome email.
	 *
	 * @param int $level_id Paywall Project level ID.
	 * @return bool
	 */
	public function disables_welcome_email( int $level_id ): bool {
		$mapping = $this->for_level( $level_id );
		return is_array( $mapping ) && ! empty( $mapping['disable_welcome_email'] );
	}

	/**
	 * Persist the option with autoload disabled.
	 *
	 * @param array<int,array<string,mixed>> $mappings Normalized mappings.
	 * @return void
	 */
	private function persist( array $mappings ): void {
		update_option( self::OPTION_KEY, $this->sanitize_all( $mappings ), false );
	}

	/**
	 * Normalize potentially old/manual option data.
	 *
	 * Both `product_ids` and the reference plugin's `products` key are accepted
	 * on read so an administrator can migrate an existing option safely.
	 *
	 * @param array<mixed> $raw Raw option value.
	 * @return array<int,array{product_ids:array<int,int>,disable_welcome_email:bool}>
	 */
	private function sanitize_all( array $raw ): array {
		$out = array();
		foreach ( $raw as $level_id => $mapping ) {
			$level_id = absint( $level_id );
			if ( $level_id <= 0 || ! is_array( $mapping ) ) {
				continue;
			}
			$ids              = $mapping['product_ids'] ?? ( $mapping['products'] ?? array() );
			$out[ $level_id ] = array(
				'product_ids'           => $this->sanitize_ids( is_array( $ids ) ? $ids : array() ),
				'disable_welcome_email' => ! empty( $mapping['disable_welcome_email'] ?? $mapping['woocommerce_disable_email'] ?? false ),
			);
		}
		ksort( $out, SORT_NUMERIC );
		return $out;
	}

	/**
	 * Sanitize IDs to unique positive integers.
	 *
	 * @param array<int,mixed> $ids Raw IDs.
	 * @return array<int,int>
	 */
	private function sanitize_ids( array $ids ): array {
		$normalized = array();
		foreach ( $ids as $raw_id ) {
			$id = (int) $raw_id;
			if ( $id > 0 ) {
				$normalized[] = $id;
			}
		}
		$ids = array_values( array_unique( $normalized ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}
}
