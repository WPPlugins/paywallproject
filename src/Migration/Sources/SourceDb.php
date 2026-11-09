<?php
/**
 * Read-only access to another plugin's tables on this site.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Migration\Sources;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Reads another plugin's tables; every value goes through wpdb::prepare().

/**
 * A thin wrapper around wpdb for the same-site import sources.
 *
 * It only reads. Queries use plain SQL that MySQL and SQLite both accept, so
 * the unit tests run them for real against fixture tables.
 *
 * @package PaywallProjectAccess
 */
final class SourceDb {

	/**
	 * Tables already checked in this request, by name.
	 *
	 * @var array<string,bool>
	 */
	private array $exists = array();

	/**
	 * @param object $wpdb wpdb, or a stand-in with the same methods.
	 */
	public function __construct( private readonly object $wpdb ) {}

	/**
	 * The site's database.
	 */
	public static function site(): self {
		global $wpdb;
		return new self( $wpdb );
	}

	/**
	 * A table name with this site's prefix.
	 *
	 * @param string $name Table name without the prefix.
	 */
	public function table( string $name ): string {
		return (string) $this->wpdb->prefix . $name;
	}

	/**
	 * A WordPress core table, such as users or postmeta.
	 *
	 * @param string $name Core table property.
	 */
	public function core( string $name ): string {
		$table = $this->wpdb->{$name} ?? '';
		return is_string( $table ) && '' !== $table ? $table : $this->table( $name );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	public function exists( string $table ): bool {
		if ( ! isset( $this->exists[ $table ] ) ) {
			$found                  = $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $this->wpdb->esc_like( $table ) ) );
			$this->exists[ $table ] = is_string( $found ) && strtolower( $found ) === strtolower( $table );
		}
		return $this->exists[ $table ];
	}

	/**
	 * Rows as associative arrays.
	 *
	 * @param string            $sql  SQL with wpdb placeholders.
	 * @param array<int,scalar> $args Values for the placeholders.
	 * @return list<array<string,mixed>>
	 */
	public function rows( string $sql, array $args = array() ): array {
		$rows = $this->wpdb->get_results( $this->prepare( $sql, $args ), ARRAY_A );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}

	/**
	 * One column.
	 *
	 * @param string            $sql  SQL with wpdb placeholders.
	 * @param array<int,scalar> $args Values for the placeholders.
	 * @return list<string>
	 */
	public function col( string $sql, array $args = array() ): array {
		$col = $this->wpdb->get_col( $this->prepare( $sql, $args ) );
		return is_array( $col ) ? array_values( array_map( 'strval', $col ) ) : array();
	}

	/**
	 * One value.
	 *
	 * @param string            $sql  SQL with wpdb placeholders.
	 * @param array<int,scalar> $args Values for the placeholders.
	 */
	public function value( string $sql, array $args = array() ): string {
		return (string) $this->wpdb->get_var( $this->prepare( $sql, $args ) );
	}

	/**
	 * `%d, %d, …` for an IN list of this many integers.
	 *
	 * @param int $count Values.
	 */
	public static function ints( int $count ): string {
		return implode( ', ', array_fill( 0, max( 1, $count ), '%d' ) );
	}

	/**
	 * `%s, %s, …` for an IN list of this many strings.
	 *
	 * @param int $count Values.
	 */
	public static function strings( int $count ): string {
		return implode( ', ', array_fill( 0, max( 1, $count ), '%s' ) );
	}

	/**
	 * Every listed user meta value for some users, as user ID → key → value.
	 *
	 * @param int[]    $user_ids Users.
	 * @param string[] $keys     Meta keys.
	 * @return array<int,array<string,string>>
	 */
	public function user_meta( array $user_ids, array $keys ): array {
		if ( array() === $user_ids || array() === $keys ) {
			return array();
		}
		$rows = $this->rows(
			'SELECT user_id, meta_key, meta_value FROM %i WHERE user_id IN (' . self::ints( count( $user_ids ) ) . ') AND meta_key IN (' . self::strings( count( $keys ) ) . ')',
			array_merge( array( $this->core( 'usermeta' ) ), array_map( 'intval', $user_ids ), array_values( $keys ) )
		);
		$meta = array();
		foreach ( $rows as $row ) {
			$meta[ (int) $row['user_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}
		return $meta;
	}

	/**
	 * User meta whose key starts with a prefix, as user ID → key → value.
	 * The prefix is matched with LIKE, so callers check the keys they get.
	 *
	 * @param int[]  $user_ids Users.
	 * @param string $prefix   Key prefix.
	 * @return array<int,array<string,string>>
	 */
	public function user_meta_like( array $user_ids, string $prefix ): array {
		if ( array() === $user_ids ) {
			return array();
		}
		$rows = $this->rows(
			'SELECT user_id, meta_key, meta_value FROM %i WHERE user_id IN (' . self::ints( count( $user_ids ) ) . ') AND meta_key LIKE %s',
			array_merge( array( $this->core( 'usermeta' ) ), array_map( 'intval', $user_ids ), array( $prefix . '%' ) )
		);
		$meta = array();
		foreach ( $rows as $row ) {
			if ( str_starts_with( (string) $row['meta_key'], $prefix ) ) {
				$meta[ (int) $row['user_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
			}
		}
		return $meta;
	}

	/**
	 * Email, login, and display name for some users, by ID.
	 *
	 * @param int[] $user_ids Users.
	 * @return array<int,array{email:string,display_name:string}>
	 */
	public function users( array $user_ids ): array {
		if ( array() === $user_ids ) {
			return array();
		}
		$rows  = $this->rows(
			'SELECT ID, user_email, display_name FROM %i WHERE ID IN (' . self::ints( count( $user_ids ) ) . ')',
			array_merge( array( $this->core( 'users' ) ), array_map( 'intval', $user_ids ) )
		);
		$users = array();
		foreach ( $rows as $row ) {
			$users[ (int) $row['ID'] ] = array(
				'email'        => (string) $row['user_email'],
				'display_name' => (string) $row['display_name'],
			);
		}
		return $users;
	}

	/**
	 * @param string            $sql  SQL.
	 * @param array<int,scalar> $args Values.
	 */
	private function prepare( string $sql, array $args ): string {
		return array() === $args ? $sql : (string) $this->wpdb->prepare( $sql, $args );
	}
}
