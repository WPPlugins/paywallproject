<?php
/**
 * Where protected PDFs live, and moving them there and back.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

use Closure;

/**
 * A folder that no URL reaches, without any server configuration.
 *
 * In order of preference:
 * 1. the PPACCESS_PRIVATE_DIR constant, or the ppaccess_private_storage_dir filter;
 * 2. `ppaccess-private` next to the WordPress folder, when that is outside the
 *    web root and writable ("outside");
 * 3. a folder in wp-content with a random name ("fallback"). The web server can
 *    still serve it to anyone who learns the name, and .htaccess does nothing
 *    on nginx, so the settings screen warns about it.
 *
 * The folder chosen first is remembered, so a later permissions change can't
 * quietly point the site at an empty folder while the PDFs sit in the old one.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class PrivateStorage {

	public const OPTION = 'ppaccess_private_storage';

	public const MODE_CONSTANT = 'constant';
	public const MODE_OUTSIDE  = 'outside';
	public const MODE_FALLBACK = 'fallback';

	/**
	 * The folder and how it was chosen.
	 *
	 * @return array{root:string, mode:string}
	 */
	public function location(): array {
		if ( defined( 'PPACCESS_PRIVATE_DIR' ) && '' !== (string) PPACCESS_PRIVATE_DIR ) {
			return array(
				'root' => untrailingslashit( (string) PPACCESS_PRIVATE_DIR ),
				'mode' => self::MODE_CONSTANT,
			);
		}
		$filtered = (string) apply_filters( 'ppaccess_private_storage_dir', '' );
		if ( '' !== $filtered ) {
			return array(
				'root' => untrailingslashit( $filtered ),
				'mode' => self::MODE_CONSTANT,
			);
		}

		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && ! empty( $stored['root'] ) && ! empty( $stored['mode'] ) ) {
			return array(
				'root' => (string) $stored['root'],
				'mode' => (string) $stored['mode'],
			);
		}

		$server_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		return self::choose(
			ABSPATH,
			$server_root,
			WP_CONTENT_DIR,
			self::fallback_slug(),
			static fn( string $dir ): bool => wp_is_writable( $dir )
		);
	}

	/**
	 * Pick a folder from the facts about this server.
	 *
	 * @param string  $abspath       WordPress folder.
	 * @param string  $document_root Web server's document root, '' when unknown.
	 * @param string  $content_dir   wp-content folder.
	 * @param string  $slug          Random fallback folder name.
	 * @param Closure $writable      Whether a folder can be written: fn( string $dir ): bool.
	 * @return array{root:string, mode:string}
	 */
	public static function choose( string $abspath, string $document_root, string $content_dir, string $slug, Closure $writable ): array {
		$parent    = dirname( untrailingslashit( $abspath ) );
		$candidate = $parent . '/ppaccess-private';
		$web_root  = untrailingslashit( '' !== $document_root ? $document_root : $abspath );

		// WordPress in a subfolder (docroot/wp/) puts its parent inside the web root.
		// Compare real paths: a symlinked document root must not hide that.
		$inside_web = self::is_within( self::canonical( $candidate ), self::canonical( $web_root ) );
		if ( ! $inside_web && ( $writable( $candidate ) || $writable( $parent ) ) ) {
			return array(
				'root' => $candidate,
				'mode' => self::MODE_OUTSIDE,
			);
		}
		return array(
			'root' => untrailingslashit( $content_dir ) . '/ppaccess-private-' . $slug,
			'mode' => self::MODE_FALLBACK,
		);
	}

	/**
	 * Whether the web server can reach the folder in use.
	 *
	 * True for the fallback folder, and for a remembered "outside" folder that
	 * really sits inside the document root (a symlinked root fooled an older
	 * check). The folder isn't moved, so existing files keep working; the
	 * settings screen warns instead.
	 *
	 * @return bool
	 */
	public function reachable_from_web(): bool {
		$location = $this->location();
		if ( self::MODE_FALLBACK === $location['mode'] ) {
			return true;
		}
		if ( self::MODE_OUTSIDE !== $location['mode'] ) {
			return false;
		}
		$server_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		$web_root    = '' !== $server_root ? $server_root : ABSPATH;
		return self::is_within( self::canonical( $location['root'] ), self::canonical( $web_root ) );
	}

	/**
	 * Create the folder and remember it.
	 *
	 * @return string|null The folder, or null when it can't be created.
	 */
	public function ensure(): ?string {
		$location = $this->location();
		$root     = $location['root'];
		if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			return null;
		}
		// Harmless where the server ignores them; they stop Apache and directory listings.
		if ( ! file_exists( $root . '/.htaccess' ) ) {
			file_put_contents( $root . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local file in our own folder.
		}
		if ( ! file_exists( $root . '/index.php' ) ) {
			file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local file in our own folder.
		}
		if ( self::MODE_CONSTANT !== $location['mode'] ) {
			update_option( self::OPTION, $location, false );
		}
		return $root;
	}

	/**
	 * Absolute path for a stored file, or null when the relative path is unsafe.
	 *
	 * @param string $relative Path inside the folder, such as `2026/02/edition.pdf`.
	 * @return string|null
	 */
	public function path( string $relative ): ?string {
		$relative = self::safe_relative( $relative );
		return null === $relative ? null : $this->location()['root'] . '/' . $relative;
	}

	/**
	 * Clean a relative path, or reject it.
	 *
	 * Uploads paths are plain `YYYY/MM/name.pdf`; anything that climbs out,
	 * starts at the root or carries a NUL is refused rather than repaired.
	 *
	 * @param string $relative Candidate path.
	 * @return string|null
	 */
	public static function safe_relative( string $relative ): ?string {
		$relative = str_replace( '\\', '/', $relative );
		if ( '' === $relative || str_contains( $relative, "\0" ) || str_starts_with( $relative, '/' ) || preg_match( '#^[a-z]+:#i', $relative ) ) {
			return null;
		}
		$parts = array();
		foreach ( explode( '/', $relative ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				return null;
			}
			$parts[] = $part;
		}
		return array() === $parts ? null : implode( '/', $parts );
	}

	/**
	 * Move a file into the folder.
	 *
	 * @param string $source   Absolute path of the public file.
	 * @param string $relative Where it goes inside the folder.
	 * @return string|null The new absolute path, or null on failure.
	 */
	public function move_in( string $source, string $relative ): ?string {
		$root = $this->ensure();
		$dest = $this->path( $relative );
		if ( null === $root || null === $dest || ! is_file( $source ) ) {
			return null;
		}
		if ( file_exists( $dest ) ) {
			// Same name already protected: never overwrite a different edition.
			if ( filesize( $dest ) !== filesize( $source ) || md5_file( $dest ) !== md5_file( $source ) ) {
				return null;
			}
			return self::delete( $source ) ? $dest : null;
		}
		return self::move( $source, $dest ) ? $dest : null;
	}

	/**
	 * Move a file from the folder back to a public path.
	 *
	 * @param string $relative Path inside the folder.
	 * @param string $dest     Absolute public path.
	 * @return bool
	 */
	public function move_out( string $relative, string $dest ): bool {
		$source = $this->path( $relative );
		if ( null === $source || ! is_file( $source ) || file_exists( $dest ) ) {
			return false;
		}
		return self::move( $source, $dest );
	}

	/**
	 * Rename, or copy and delete across filesystems.
	 *
	 * @param string $source Absolute source.
	 * @param string $dest   Absolute destination.
	 * @return bool
	 */
	private static function move( string $source, string $dest ): bool {
		if ( ! wp_mkdir_p( dirname( $dest ) ) ) {
			return false;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Moving a local file; WP_Filesystem may need credentials we don't have.
		if ( @rename( $source, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Falls back to copy below.
			return true;
		}
		if ( ! copy( $source, $dest ) ) {
			return false;
		}
		if ( filesize( $dest ) !== filesize( $source ) ) {
			wp_delete_file( $dest );
			return false;
		}
		// phpcs:enable
		if ( ! self::delete( $source ) ) {
			// The public copy is still there, so the file isn't protected: undo.
			wp_delete_file( $dest );
			return false;
		}
		return true;
	}

	/**
	 * Delete a file and confirm it is gone. wp_delete_file() reports nothing.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	private static function delete( string $path ): bool {
		wp_delete_file( $path );
		clearstatcache( true, $path );
		return ! file_exists( $path );
	}

	/**
	 * A path with symlinks resolved, even when its last parts don't exist yet.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function canonical( string $path ): string {
		$path   = rtrim( str_replace( '\\', '/', $path ), '/' );
		$suffix = '';
		while ( '' !== $path ) {
			$real = realpath( $path );
			if ( false !== $real ) {
				return rtrim( str_replace( '\\', '/', $real ), '/' ) . $suffix;
			}
			$parent = dirname( $path );
			if ( $parent === $path ) {
				break;
			}
			$suffix = '/' . basename( $path ) . $suffix;
			$path   = $parent;
		}
		return $path . $suffix;
	}

	/**
	 * Whether a path is the same as, or inside, another.
	 *
	 * @param string $path   Candidate.
	 * @param string $folder Folder.
	 * @return bool
	 */
	private static function is_within( string $path, string $folder ): bool {
		$path   = rtrim( str_replace( '\\', '/', $path ), '/' ) . '/';
		$folder = rtrim( str_replace( '\\', '/', $folder ), '/' ) . '/';
		return str_starts_with( $path, $folder );
	}

	/**
	 * Random folder name for the fallback, made once.
	 *
	 * @return string
	 */
	private static function fallback_slug(): string {
		$slug = (string) get_option( 'ppaccess_private_storage_slug', '' );
		if ( ! preg_match( '/^[a-z0-9]{24}$/', $slug ) ) {
			$slug = strtolower( wp_generate_password( 24, false, false ) );
			update_option( 'ppaccess_private_storage_slug', $slug, false );
		}
		return $slug;
	}
}
