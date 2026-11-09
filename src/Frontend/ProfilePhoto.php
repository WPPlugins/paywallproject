<?php
/**
 * Subscriber profile photo: upload, removal, and avatar integration.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Support\HookArgs;
use WP_Error;

/**
 * Stores a subscriber's profile photo as a media attachment they own, keeps its
 * ID in user meta, and serves it through get_avatar() so the photo shows up
 * wherever the theme renders avatars (comments, author boxes, the account page).
 *
 * @package PaywallProjectAccess
 */
final class ProfilePhoto {

	/** User meta key holding the attachment ID of the current photo. */
	public const META_KEY = 'ppaccess_profile_photo_id';

	/** Post meta flag marking an attachment as a profile photo we created. */
	public const ATTACHMENT_FLAG = '_ppaccess_profile_photo';

	/** Largest accepted upload, in bytes (2 MB). */
	public const MAX_BYTES = 2097152;

	/** Accepted image types, as an extension regex => MIME map for WordPress. */
	public const ALLOWED_MIMES = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'gif'          => 'image/gif',
		'webp'         => 'image/webp',
	);

	/**
	 * Wire the avatar filter and clean-up on user deletion.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'pre_get_avatar_data', array( $this, 'filter_avatar_data' ), 10, 2 );
		add_action( 'delete_user', array( $this, 'remove' ) );
	}

	/**
	 * Attachment ID of the user's photo, or 0 when they have none.
	 *
	 * @param int $user_id User ID.
	 * @return int Attachment ID.
	 */
	public function attachment_id( int $user_id ): int {
		return $user_id > 0 ? (int) get_user_meta( $user_id, self::META_KEY, true ) : 0;
	}

	/**
	 * URL of the user's photo at roughly the given pixel size, or '' when unset.
	 *
	 * @param int $user_id User ID.
	 * @param int $size    Requested square size in pixels.
	 * @return string Image URL.
	 */
	public function url( int $user_id, int $size = 160 ): string {
		$attachment_id = $this->attachment_id( $user_id );
		if ( $attachment_id <= 0 ) {
			return '';
		}
		$url = wp_get_attachment_image_url( $attachment_id, array( $size, $size ) );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Check an uploaded file (one entry of $_FILES) before it is stored: it must
	 * have arrived intact, fit the size limit, and really be a JPEG, PNG, GIF or
	 * WebP image (content sniffed, not just the extension).
	 *
	 * @param array $file Uploaded file array (name, type, tmp_name, error, size).
	 * @return true|WP_Error True when acceptable.
	 */
	public function validate( array $file ): bool|WP_Error {
		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return $this->too_large_error();
		}
		if ( UPLOAD_ERR_OK !== $error || empty( $file['tmp_name'] ) ) {
			return new WP_Error( 'ppaccess_photo_missing', __( 'Please choose an image to upload.', 'paywallproject' ), array( 'status' => 400 ) );
		}
		if ( (int) ( $file['size'] ?? 0 ) > self::MAX_BYTES ) {
			return $this->too_large_error();
		}

		$checked = wp_check_filetype_and_ext( (string) $file['tmp_name'], (string) ( $file['name'] ?? '' ), self::ALLOWED_MIMES );
		$type    = (string) ( $checked['type'] ?? '' );
		if ( '' === $type || ! in_array( $type, self::ALLOWED_MIMES, true ) || ! wp_getimagesize( (string) $file['tmp_name'] ) ) {
			return new WP_Error( 'ppaccess_photo_type', __( 'Please upload a JPG, PNG, GIF or WebP image.', 'paywallproject' ), array( 'status' => 400 ) );
		}

		return true;
	}

	/**
	 * Validate and store a new photo for the user, replacing any previous one.
	 *
	 * @param int   $user_id User ID.
	 * @param array $file    Uploaded file array (one entry of $_FILES).
	 * @return int|WP_Error New attachment ID, or error.
	 */
	public function store( int $user_id, array $file ): int|WP_Error {
		$valid = $this->validate( $file );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// Don't publish the visitor's original filename in the uploads URL.
		$ext          = strtolower( (string) pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		$file['name'] = sprintf( 'profile-photo-%d-%s.%s', $user_id, strtolower( wp_generate_password( 8, false ) ), $ext );

		$uploaded = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => self::ALLOWED_MIMES,
			)
		);
		if ( ! empty( $uploaded['error'] ) || empty( $uploaded['file'] ) ) {
			return new WP_Error( 'ppaccess_photo_upload', (string) ( $uploaded['error'] ?? __( 'The image could not be uploaded.', 'paywallproject' ) ), array( 'status' => 500 ) );
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => (string) $uploaded['type'],
				'post_title'     => __( 'Profile photo', 'paywallproject' ),
				'post_status'    => 'inherit',
				'post_author'    => $user_id,
			),
			(string) $uploaded['file'],
			0,
			true
		);
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			wp_delete_file( (string) $uploaded['file'] );
			return new WP_Error( 'ppaccess_photo_upload', __( 'The image could not be saved.', 'paywallproject' ), array( 'status' => 500 ) );
		}

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, (string) $uploaded['file'] ) );
		update_post_meta( $attachment_id, self::ATTACHMENT_FLAG, $user_id );

		$this->remove( $user_id );
		update_user_meta( $user_id, self::META_KEY, $attachment_id );

		return (int) $attachment_id;
	}

	/**
	 * Remove the user's photo. The attachment itself is deleted only when it is
	 * one this class created for that same user, so a meta value pointing at
	 * some other media item can never cause it to be deleted.
	 *
	 * @param mixed $user_id User ID (`delete_user` passes an int).
	 * @return void
	 */
	public function remove( mixed $user_id ): void {
		$user_id = HookArgs::id( $user_id );
		if ( $user_id <= 0 ) {
			return;
		}
		$attachment_id = $this->attachment_id( $user_id );
		if ( $attachment_id > 0 && (int) get_post_meta( $attachment_id, self::ATTACHMENT_FLAG, true ) === $user_id ) {
			wp_delete_attachment( $attachment_id, true );
		}
		delete_user_meta( $user_id, self::META_KEY );
	}

	/**
	 * Swap in the uploaded photo wherever WordPress asks for a user's avatar.
	 *
	 * @param mixed $args        Avatar data arguments (core passes an array).
	 * @param mixed $id_or_email User ID, email, WP_User, WP_Post or WP_Comment.
	 * @return mixed Arguments, with url set when the user has a photo.
	 */
	public function filter_avatar_data( mixed $args, $id_or_email = 0 ): mixed {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$user_id = $this->resolve_user_id( $id_or_email );
		if ( $user_id <= 0 ) {
			return $args;
		}
		$size = (int) ( $args['size'] ?? 96 );
		$url  = $this->url( $user_id, $size > 0 ? $size : 96 );
		if ( '' !== $url ) {
			$args['url']          = $url;
			$args['found_avatar'] = true;
		}
		return $args;
	}

	/**
	 * One- or two-letter initials for the placeholder shown when there is no photo.
	 *
	 * @param string $first    First name.
	 * @param string $last     Last name.
	 * @param string $fallback Text to take a letter from when both names are empty (e.g. the email).
	 * @return string Uppercase initials, or '' when nothing usable is available.
	 */
	public static function initials( string $first, string $last, string $fallback = '' ): string {
		$letters = '';
		foreach ( array( $first, $last ) as $name ) {
			$name = trim( $name );
			if ( '' !== $name ) {
				$letters .= mb_substr( $name, 0, 1 );
			}
		}
		if ( '' === $letters ) {
			$fallback = trim( $fallback );
			$letters  = '' !== $fallback ? mb_substr( $fallback, 0, 1 ) : '';
		}
		return mb_strtoupper( $letters );
	}

	/**
	 * Resolve the user behind whatever get_avatar() was given.
	 *
	 * @param mixed $id_or_email User ID, email, WP_User, WP_Post or WP_Comment.
	 * @return int User ID, or 0.
	 */
	private function resolve_user_id( $id_or_email ): int {
		if ( is_numeric( $id_or_email ) ) {
			return (int) $id_or_email;
		}
		if ( $id_or_email instanceof \WP_User ) {
			return (int) $id_or_email->ID;
		}
		if ( $id_or_email instanceof \WP_Post ) {
			return (int) $id_or_email->post_author;
		}
		if ( $id_or_email instanceof \WP_Comment ) {
			return (int) $id_or_email->user_id;
		}
		if ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			$user = get_user_by( 'email', $id_or_email );
			return $user ? (int) $user->ID : 0;
		}
		return 0;
	}

	/**
	 * Error for an upload over the size limit.
	 *
	 * @return WP_Error
	 */
	private function too_large_error(): WP_Error {
		return new WP_Error( 'ppaccess_photo_size', __( 'Please choose an image under 2 MB.', 'paywallproject' ), array( 'status' => 400 ) );
	}
}
