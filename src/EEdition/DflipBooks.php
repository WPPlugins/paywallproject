<?php
/**
 * Reads what dFlip stores about its books.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

/**
 * The dFlip plugin (Lite 2.4 and the full version) keeps each book as a `dflip` post
 * whose `_dflip_data` meta holds `source_type` and, for PDF books, the PDF's
 * URL in `pdf_source`. The `[dflip]` shortcode takes either `id` (a book) or
 * `source` (a PDF URL). dFlip has no filters for the URL, so the integration
 * works from these.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class DflipBooks {

	public const POST_TYPE = 'dflip';

	/**
	 * Whether dFlip is installed and active.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return class_exists( 'DFlip' ) || post_type_exists( self::POST_TYPE );
	}

	/**
	 * The PDF URL a book shows, or '' for image books and unknown IDs.
	 *
	 * @param int $book_id dflip post.
	 * @return string
	 */
	public static function pdf_url( int $book_id ): string {
		$data = get_post_meta( $book_id, '_dflip_data', true );
		if ( ! is_array( $data ) ) {
			return '';
		}
		$type = (string) ( $data['source_type'] ?? 'pdf' );
		return 'pdf' === $type ? (string) ( $data['pdf_source'] ?? '' ) : '';
	}

	/**
	 * The PDF URLs a [dflip] shortcode would load.
	 *
	 * @param array<string,mixed>|string $attr Shortcode attributes.
	 * @return list<string>
	 */
	public static function shortcode_urls( array|string $attr ): array {
		$attr = is_array( $attr ) ? $attr : array();
		$urls = array();
		if ( ! empty( $attr['source'] ) ) {
			$urls[] = (string) $attr['source'];
		}
		if ( isset( $attr['id'] ) && is_numeric( $attr['id'] ) ) {
			$urls[] = self::pdf_url( (int) $attr['id'] );
		}
		return array_values( array_filter( $urls ) );
	}

	/**
	 * The attachment behind a PDF URL: a protected URL or an uploads URL.
	 *
	 * @param string         $url   URL as stored or printed.
	 * @param ProtectedFiles $files Protected attachments.
	 * @return int Attachment ID, 0 when the URL is not a media-library file.
	 */
	public static function attachment_for_url( string $url, ProtectedFiles $files ): int {
		$query = (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY );
		if ( '' !== $query ) {
			parse_str( $query, $args );
			if ( isset( $args[ ProtectedFiles::QUERY_VAR ] ) ) {
				return $files->find_by_token( (string) $args[ ProtectedFiles::QUERY_VAR ] );
			}
		}
		$uploads = wp_upload_dir( null, false );
		$base    = (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH );
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' !== $base && str_starts_with( $path, trailingslashit( $base ) ) ) {
			$relative  = rawurldecode( substr( $path, strlen( trailingslashit( $base ) ) ) );
			$protected = $files->find_by_upload_path( $relative );
			if ( $protected > 0 ) {
				return $protected;
			}
		}
		return (int) attachment_url_to_postid( $url );
	}

	/**
	 * The newest dFlip book that shows a given PDF, or 0.
	 *
	 * The dFlip plugin stores the uploads URL, which keeps the attachment's
	 * `_wp_attached_file` path even when the file is protected, so a match on
	 * that path finds the book. Each candidate is checked properly afterwards,
	 * because `a.pdf` is also inside `2026/10/la.pdf`.
	 *
	 * @param int            $attachment_id PDF attachment.
	 * @param ProtectedFiles $files         Protected attachments.
	 * @return int dflip post ID.
	 */
	public static function book_for_attachment( int $attachment_id, ProtectedFiles $files ): int {
		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $relative || ! self::active() ) {
			return 0;
		}
		$books = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'any',
				'fields'           => 'ids',
				'numberposts'      => 5,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => true,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs only on the access-denied page.
					array(
						'key'     => '_dflip_data',
						'value'   => $relative,
						'compare' => 'LIKE',
					),
				),
			)
		);
		foreach ( $books as $book_id ) {
			$url = self::pdf_url( (int) $book_id );
			if ( '' !== $url && self::attachment_for_url( $url, $files ) === $attachment_id ) {
				return (int) $book_id;
			}
		}
		return 0;
	}

	/**
	 * A book's cover image URL: its featured image, else dFlip's own thumbnail.
	 *
	 * @param int $book_id dflip post.
	 * @return string URL, '' when the book has none.
	 */
	public static function cover_url( int $book_id ): string {
		$thumb_id = (int) get_post_meta( $book_id, '_thumbnail_id', true );
		if ( $thumb_id > 0 ) {
			$url = wp_get_attachment_image_url( $thumb_id, 'medium' );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		$data = get_post_meta( $book_id, '_dflip_data', true );
		return is_array( $data ) ? (string) ( $data['pdf_thumb'] ?? '' ) : '';
	}

	/**
	 * Every media-library PDF used by a dFlip book.
	 *
	 * @param ProtectedFiles $files Protected attachments.
	 * @return list<int>
	 */
	public static function all_pdf_attachments( ProtectedFiles $files ): array {
		$books = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'any',
				'fields'           => 'ids',
				'numberposts'      => -1,
				'suppress_filters' => true,
			)
		);
		$ids   = array();
		foreach ( $books as $book_id ) {
			$url = self::pdf_url( (int) $book_id );
			$id  = '' === $url ? 0 : self::attachment_for_url( $url, $files );
			if ( $id > 0 && 'application/pdf' === get_post_mime_type( $id ) ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}
}
