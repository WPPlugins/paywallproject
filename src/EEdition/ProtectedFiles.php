<?php
/**
 * Protects and unprotects PDF attachments.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

/**
 * The attachment side of protection.
 *
 * A protected attachment keeps its `_wp_attached_file` (the old uploads path),
 * so lookups by URL, the media library and other plugins still find it. Two
 * metas mark it:
 * - `_ppaccess_private`: its path inside private storage;
 * - `_ppaccess_file_token`: the opaque ID used in its URL. It survives
 *   unprotecting, so a link handed out stays the same if it is protected again.
 *
 * The PDF's preview images (the `-pdf.jpg` sizes) stay in uploads: they show
 * the cover, which the flipbook and the media library both need.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class ProtectedFiles {

	public const META_PRIVATE = '_ppaccess_private';
	public const META_TOKEN   = '_ppaccess_file_token';
	public const QUERY_VAR    = 'ppaccess_file';

	public const PROTECTED   = 'protected';
	public const UNPROTECTED = 'unprotected';
	public const SKIPPED     = 'skipped';

	/**
	 * Lookups by uploads path made in this request.
	 *
	 * @var array<string,int>
	 */
	private array $by_path = array();

	/**
	 * Constructor.
	 *
	 * @param PrivateStorage $storage Private folder.
	 */
	public function __construct( private readonly PrivateStorage $storage ) {}

	/**
	 * Whether an attachment is protected.
	 *
	 * @param int $attachment_id Attachment.
	 * @return bool
	 */
	public function is_protected( int $attachment_id ): bool {
		return '' !== (string) get_post_meta( $attachment_id, self::META_PRIVATE, true );
	}

	/**
	 * Absolute path of a protected file.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string|null
	 */
	public function private_path( int $attachment_id ): ?string {
		$relative = (string) get_post_meta( $attachment_id, self::META_PRIVATE, true );
		return '' === $relative ? null : $this->storage->path( $relative );
	}

	/**
	 * The protected URL.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string
	 */
	public function url( int $attachment_id ): string {
		return add_query_arg( self::QUERY_VAR, $this->token( $attachment_id ), home_url( '/' ) );
	}

	/**
	 * The attachment's token, made on first use.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string
	 */
	public function token( int $attachment_id ): string {
		$token = (string) get_post_meta( $attachment_id, self::META_TOKEN, true );
		if ( ! self::valid_token( $token ) ) {
			$token = strtolower( wp_generate_password( 32, false, false ) );
			update_post_meta( $attachment_id, self::META_TOKEN, $token );
		}
		return $token;
	}

	/**
	 * Whether a string has the shape of a token.
	 *
	 * @param string $token Candidate.
	 * @return bool
	 */
	public static function valid_token( string $token ): bool {
		return 1 === preg_match( '/^[a-z0-9]{32}$/', $token );
	}

	/**
	 * The protected attachment a token belongs to.
	 *
	 * @param string $token Token from the URL.
	 * @return int Attachment ID, 0 when none.
	 */
	public function find_by_token( string $token ): int {
		if ( ! self::valid_token( $token ) ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'fields'           => 'ids',
				'numberposts'      => 1,
				'suppress_filters' => true,
				'meta_key'         => self::META_TOKEN, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One indexed meta_key lookup per file request.
				'meta_value'       => $token, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
			)
		);
		// Unprotected files keep their token, so links saved while protected
		// (dFlip stores the URL the media picker gave it) still find the file.
		return (int) ( $ids[0] ?? 0 );
	}

	/**
	 * Keep a protected file's uploads name taken.
	 *
	 * WordPress checks the uploads folder for clashes, and the protected
	 * file has left it, so a new `edition.pdf` would get the old name: its
	 * public URL, and a clash in private storage when it is protected.
	 * Filter for `wp_unique_filename`.
	 *
	 * @param string $filename Name WordPress chose.
	 * @param string $ext      Extension with its dot.
	 * @param string $dir      Absolute folder.
	 * @return string
	 */
	public function reserve_filename( $filename, $ext = '', $dir = '' ) {
		$filename = (string) $filename;
		$uploads  = wp_upload_dir( null, false );
		$base     = rtrim( str_replace( '\\', '/', (string) ( $uploads['basedir'] ?? '' ) ), '/' );
		$dir      = rtrim( str_replace( '\\', '/', (string) $dir ), '/' );
		if ( '' === $base || ( $dir !== $base && ! str_starts_with( $dir . '/', $base . '/' ) ) ) {
			return $filename;
		}
		$sub  = ltrim( substr( $dir, strlen( $base ) ), '/' );
		$ext  = (string) $ext;
		$ext  = '' !== $ext && str_ends_with( strtolower( $filename ), strtolower( $ext ) ) ? substr( $filename, -strlen( $ext ) ) : '';
		$stem = substr( $filename, 0, strlen( $filename ) - strlen( $ext ) );
		$name = $filename;
		$n    = 1;
		while ( $n < 1000 && $this->name_taken( $sub, $name, $dir ) ) {
			$name = $stem . '-' . $n . $ext;
			++$n;
		}
		return $name;
	}

	/**
	 * Whether an uploads name is used by a protected file or a public one.
	 *
	 * @param string $sub  Folder inside uploads, '' for the top.
	 * @param string $name File name.
	 * @param string $dir  Absolute uploads folder.
	 * @return bool
	 */
	private function name_taken( string $sub, string $name, string $dir ): bool {
		$relative = ( '' === $sub ? '' : $sub . '/' ) . $name;
		$private  = $this->storage->path( $relative );
		if ( ( null !== $private && file_exists( $private ) ) || $this->find_by_upload_path( $relative ) > 0 ) {
			return true;
		}
		// WordPress checked its own choice; a renamed one may clash with a public file.
		return file_exists( $dir . '/' . $name );
	}

	/**
	 * The protected attachment stored at an uploads path.
	 *
	 * @param string $relative Path inside uploads, such as `2026/02/a.pdf`.
	 * @return int Attachment ID, 0 when none or not protected.
	 */
	public function find_by_upload_path( string $relative ): int {
		$relative = PrivateStorage::safe_relative( $relative );
		if ( null === $relative ) {
			return 0;
		}
		if ( ! array_key_exists( $relative, $this->by_path ) ) {
			$ids                        = get_posts(
				array(
					'post_type'        => 'attachment',
					'post_status'      => 'any',
					'fields'           => 'ids',
					'numberposts'      => 1,
					'suppress_filters' => true,
					'meta_key'         => self::META_PRIVATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only protected files carry it.
					'meta_value'       => $relative, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
				)
			);
			$this->by_path[ $relative ] = (int) ( $ids[0] ?? 0 );
		}
		return $this->by_path[ $relative ];
	}

	/**
	 * Move a PDF into private storage.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string PROTECTED or SKIPPED.
	 * @throws \RuntimeException When the file can't be moved.
	 */
	public function protect( int $attachment_id ): string {
		if ( 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			throw new \RuntimeException( esc_html__( 'Not a PDF.', 'paywallproject' ) );
		}
		if ( $this->is_protected( $attachment_id ) ) {
			return self::SKIPPED;
		}
		$relative = PrivateStorage::safe_relative( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );
		$uploads  = wp_upload_dir( null, false );
		if ( null === $relative || ! empty( $uploads['error'] ) ) {
			throw new \RuntimeException( esc_html__( 'The file’s uploads path is missing or unsafe.', 'paywallproject' ) );
		}
		$source = $uploads['basedir'] . '/' . $relative;
		if ( ! is_file( $source ) ) {
			throw new \RuntimeException( esc_html__( 'The file is missing from the uploads folder.', 'paywallproject' ) );
		}
		if ( null === $this->storage->move_in( $source, $relative ) ) {
			throw new \RuntimeException( esc_html__( 'The file could not be moved to private storage.', 'paywallproject' ) );
		}
		update_post_meta( $attachment_id, self::META_PRIVATE, $relative );
		$this->token( $attachment_id );
		unset( $this->by_path[ $relative ] );
		return self::PROTECTED;
	}

	/**
	 * Move a PDF back to its uploads path.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string UNPROTECTED or SKIPPED.
	 * @throws \RuntimeException When the file can't be moved.
	 */
	public function unprotect( int $attachment_id ): string {
		$relative = (string) get_post_meta( $attachment_id, self::META_PRIVATE, true );
		if ( '' === $relative ) {
			return self::SKIPPED;
		}
		$uploads = wp_upload_dir( null, false );
		$dest    = $uploads['basedir'] . '/' . $relative;
		if ( file_exists( $dest ) ) {
			throw new \RuntimeException( esc_html__( 'A different file already sits at the public path.', 'paywallproject' ) );
		}
		if ( ! $this->storage->move_out( $relative, $dest ) ) {
			throw new \RuntimeException( esc_html__( 'The file could not be moved back to the uploads folder.', 'paywallproject' ) );
		}
		delete_post_meta( $attachment_id, self::META_PRIVATE );
		unset( $this->by_path[ $relative ] );
		return self::UNPROTECTED;
	}
}
