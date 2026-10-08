<?php
/**
 * Saved level-filter presets for the Subscribers list.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\ListTables;

/**
 * Pure validation/sanitization helpers for the shared level-filter presets
 * stored in the `ppaccess_subscriber_level_presets` option. Each preset is
 * an array with a `name` (string) and `level_ids` (int[]). All methods are
 * side-effect free; option reads/writes live in the AJAX handler.
 *
 * @package PaywallProjectAccess
 */
final class SubscriberLevelPresets {

	/**
	 * Option name holding the site-wide preset list.
	 *
	 * @var string
	 */
	public const OPTION = 'ppaccess_subscriber_level_presets';

	/**
	 * Maximum number of presets kept.
	 *
	 * @var int
	 */
	public const MAX_PRESETS = 20;

	/**
	 * Maximum preset name length (characters).
	 *
	 * @var int
	 */
	public const MAX_NAME_LENGTH = 50;

	/**
	 * Sanitize a raw preset name.
	 *
	 * @param mixed $raw Raw name.
	 * @return string Sanitized, length-capped name ('' when unusable).
	 */
	public static function sanitize_name( $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$name = sanitize_text_field( (string) $raw );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $name, 0, self::MAX_NAME_LENGTH );
		}
		return substr( $name, 0, self::MAX_NAME_LENGTH );
	}

	/**
	 * Normalize a stored (or incoming) preset list: drops malformed entries,
	 * sanitizes names and level ids, dedupes names (first wins), and caps
	 * the list at MAX_PRESETS.
	 *
	 * @param mixed $raw Raw preset list (e.g. from get_option()).
	 * @return array<int,array{name:string,level_ids:int[]}>
	 */
	public static function sanitize_list( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$name = self::sanitize_name( $entry['name'] ?? '' );
			$ids  = SubscriberLevelFilter::parse_ids( $entry['level_ids'] ?? array() );
			if ( '' === $name || empty( $ids ) || isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ] = true;
			$out[]         = array(
				'name'      => $name,
				'level_ids' => $ids,
			);
			if ( count( $out ) >= self::MAX_PRESETS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Add (or overwrite by name) a preset in the given list.
	 *
	 * @param mixed $presets   Current preset list.
	 * @param mixed $name      Raw preset name.
	 * @param mixed $level_ids Raw level ids (scalar or array).
	 * @return array<int,array{name:string,level_ids:int[]}>|null Updated list,
	 *         or null when the name/ids are unusable or the cap is reached.
	 */
	public static function add( $presets, $name, $level_ids ): ?array {
		$presets = self::sanitize_list( $presets );
		$name    = self::sanitize_name( $name );
		$ids     = SubscriberLevelFilter::parse_ids( $level_ids );
		if ( '' === $name || empty( $ids ) ) {
			return null;
		}

		foreach ( $presets as $i => $preset ) {
			if ( $preset['name'] === $name ) {
				$presets[ $i ]['level_ids'] = $ids;
				return $presets;
			}
		}

		if ( count( $presets ) >= self::MAX_PRESETS ) {
			return null;
		}

		$presets[] = array(
			'name'      => $name,
			'level_ids' => $ids,
		);
		return $presets;
	}

	/**
	 * Resolve a preset name to its level ids.
	 *
	 * @param mixed $presets Current preset list.
	 * @param mixed $name    Raw preset name.
	 * @return int[]|null Level ids, or null when the preset does not exist.
	 */
	public static function find_level_ids( $presets, $name ): ?array {
		$name = self::sanitize_name( $name );
		if ( '' === $name ) {
			return null;
		}
		foreach ( self::sanitize_list( $presets ) as $preset ) {
			if ( $preset['name'] === $name ) {
				return $preset['level_ids'];
			}
		}
		return null;
	}

	/**
	 * Remove a preset by name.
	 *
	 * @param mixed $presets Current preset list.
	 * @param mixed $name    Raw preset name.
	 * @return array<int,array{name:string,level_ids:int[]}> Updated list
	 *         (unchanged when the name is not found).
	 */
	public static function remove( $presets, $name ): array {
		$presets = self::sanitize_list( $presets );
		$name    = self::sanitize_name( $name );
		$out     = array();
		foreach ( $presets as $preset ) {
			if ( $preset['name'] !== $name ) {
				$out[] = $preset;
			}
		}
		return $out;
	}
}
