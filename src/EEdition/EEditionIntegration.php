<?php
/**
 * Protected e-edition PDFs: WordPress and dFlip hooks.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

use PaywallProjectAccess\Frontend\FrontendUrlResolver;
use PaywallProjectAccess\Restrictions\RestrictionEngine;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\HookArgs;
use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\Settings;
use Throwable;
use WP_Post;

/**
 * Keeps protected PDFs working everywhere WordPress shows them.
 *
 * What a protected file looks like to readers depends on the file, not on the
 * switch: turning protection off stops new uploads being protected, but files
 * already protected stay private (and keep working) until they are
 * unprotected from the settings tab.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class EEditionIntegration {

	/**
	 * Attachments automatic protection failed on.
	 */
	public const FAILED_OPTION = 'ppaccess_e_edition_protect_failed';

	/**
	 * Constructor.
	 *
	 * @param Settings          $settings Site settings.
	 * @param ProtectedFiles    $files    Protected attachments.
	 * @param FileAccessPolicy  $policy   Who may read them.
	 * @param FileEndpoint      $endpoint File delivery.
	 * @param Migrator          $migrator Protect/unprotect with audit.
	 * @param RestrictionEngine $engine   For the paywall card.
	 * @param Logger            $logger   Logger.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly ProtectedFiles $files,
		private readonly FileAccessPolicy $policy,
		private readonly FileEndpoint $endpoint,
		private readonly Migrator $migrator,
		private readonly RestrictionEngine $engine,
		private readonly Logger $logger
	) {}

	/**
	 * Whether new PDFs should be protected.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return 1 === (int) $this->settings->get( 'e_edition_protect', 0 );
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		$this->endpoint->register();

		add_filter( 'get_attached_file', array( $this, 'attached_file' ), 10, 2 );
		add_filter( 'wp_get_attachment_url', array( $this, 'attachment_url' ), 10, 2 );
		add_filter( 'image_downsize', array( $this, 'image_downsize' ), 10, 3 );
		add_action( 'delete_attachment', array( $this, 'delete_files' ) );
		add_action( 'template_redirect', array( $this, 'redirect_old_url' ), 0 );

		add_filter( 'pre_do_shortcode_tag', array( $this, 'gate_shortcode' ), 10, 3 );
		add_filter( 'do_shortcode_tag', array( $this, 'rewrite_shortcode' ), 10, 2 );
		add_filter( 'the_content', array( $this, 'rewrite_html' ), 999 );
		add_filter( 'render_block', array( $this, 'gate_file_block' ), 10, 2 );

		add_filter( 'wp_generate_attachment_metadata', array( $this, 'protect_new_upload' ), 99, 3 );
		add_action( 'added_post_meta', array( $this, 'protect_book_pdf' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'protect_book_pdf' ), 10, 4 );

		// Always on: a protected file's old name must stay taken even when protection is off.
		add_filter( 'wp_unique_filename', array( $this->files, 'reserve_filename' ), 10, 3 );

		add_action( 'admin_notices', array( $this, 'fallback_notice' ) );
		add_action( 'admin_notices', array( $this, 'protect_failed_notice' ) );
	}

	/**
	 * Point WordPress at the private copy.
	 *
	 * Themes and plugins call `get_attached_file()` with a WP_Post or a
	 * numeric string, and core passes that straight to this filter, so the
	 * ID is read loosely; anything that isn't an attachment ID is left alone.
	 *
	 * @param string|false $file          Path WordPress built.
	 * @param mixed        $attachment_id Attachment ID (core passes an int).
	 * @return string|false
	 */
	public function attached_file( $file, mixed $attachment_id = 0 ) {
		$id = HookArgs::id( $attachment_id );
		if ( $id <= 0 ) {
			return $file;
		}
		$private = $this->files->private_path( $id );
		return null === $private ? $file : $private;
	}

	/**
	 * Hand out the protected URL instead of the uploads one.
	 *
	 * @param string $url           URL WordPress built.
	 * @param mixed  $attachment_id Attachment ID (core passes an int).
	 * @return string
	 */
	public function attachment_url( $url, mixed $attachment_id = 0 ) {
		$id = HookArgs::id( $attachment_id );
		return $id > 0 && $this->files->is_protected( $id ) ? $this->files->url( $id ) : $url;
	}

	/**
	 * Serve a protected PDF's preview images from uploads, where they stay.
	 *
	 * Without this WordPress would build them from the protected URL and
	 * every thumbnail in the media library would break.
	 *
	 * @param array<int,mixed>|false $out           Earlier result.
	 * @param mixed                  $attachment_id Attachment ID (core passes an int).
	 * @param string|int[]           $size          Requested size.
	 * @return array<int,mixed>|false
	 */
	public function image_downsize( $out, mixed $attachment_id = 0, $size = 'medium' ) {
		$attachment_id = HookArgs::id( $attachment_id );
		if ( false !== $out || $attachment_id <= 0 || ! $this->files->is_protected( $attachment_id ) ) {
			return $out;
		}
		$meta  = wp_get_attachment_metadata( $attachment_id );
		$sizes = is_array( $meta ) && isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array();
		if ( array() === $sizes ) {
			return false;
		}
		$name = is_string( $size ) && isset( $sizes[ $size ] ) ? $size : ( isset( $sizes['full'] ) ? 'full' : (string) array_key_first( $sizes ) );
		$file = (string) ( $sizes[ $name ]['file'] ?? '' );
		if ( '' === $file ) {
			return false;
		}
		$uploads = wp_upload_dir( null, false );
		$dir     = dirname( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );
		$url     = $uploads['baseurl'] . '/' . ( '.' === $dir ? '' : $dir . '/' ) . $file;
		return array( $url, (int) ( $sizes[ $name ]['width'] ?? 0 ), (int) ( $sizes[ $name ]['height'] ?? 0 ), true );
	}

	/**
	 * Delete the private file and the public previews with the attachment.
	 *
	 * WordPress looks for the previews next to the file it is given, which for
	 * a protected PDF is the private folder.
	 *
	 * @param mixed $attachment_id Attachment ID (core passes an int).
	 */
	public function delete_files( mixed $attachment_id ): void {
		$attachment_id = HookArgs::id( $attachment_id );
		$private       = $attachment_id > 0 ? $this->files->private_path( $attachment_id ) : null;
		if ( null === $private ) {
			return;
		}
		$uploads = wp_upload_dir( null, false );
		$dir     = $uploads['basedir'] . '/' . dirname( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) );
		$meta    = wp_get_attachment_metadata( $attachment_id );
		foreach ( (array) ( is_array( $meta ) ? ( $meta['sizes'] ?? array() ) : array() ) as $size ) {
			$file = PrivateStorage::safe_relative( (string) ( $size['file'] ?? '' ) );
			if ( null !== $file && ! str_contains( $file, '/' ) ) {
				wp_delete_file( $dir . '/' . $file );
			}
		}
		if ( is_file( $private ) ) {
			wp_delete_file( $private );
		}
	}

	/**
	 * Send an old uploads URL to the access check.
	 *
	 * Only reached when the web server hands missing files to WordPress, which
	 * most do; otherwise the old URL is a plain 404, which is also closed.
	 */
	public function redirect_old_url(): void {
		if ( ! is_404() || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path    = (string) wp_parse_url( esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$uploads = wp_upload_dir( null, false );
		$base    = trailingslashit( (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH ) );
		if ( '/' === $base || ! str_starts_with( $path, $base ) || ! str_ends_with( strtolower( $path ), '.pdf' ) ) {
			return;
		}
		$id = $this->files->find_by_upload_path( rawurldecode( substr( $path, strlen( $base ) ) ) );
		if ( $id <= 0 ) {
			return;
		}
		header( 'X-Robots-Tag: noindex, nofollow', true );
		wp_safe_redirect( $this->files->url( $id ), 302, 'PaywallProject' );
		exit;
	}

	/**
	 * Show the paywall in place of a flipbook the reader can't open.
	 *
	 * @param false|string               $out  Earlier short-circuit.
	 * @param mixed                      $tag  Shortcode tag (core passes a string).
	 * @param array<string,mixed>|string $attr Attributes.
	 * @return false|string
	 */
	public function gate_shortcode( $out, mixed $tag = '', $attr = array() ) {
		if ( false !== $out || 'dflip' !== $tag ) {
			return $out;
		}
		foreach ( DflipBooks::shortcode_urls( is_array( $attr ) ? $attr : array() ) as $url ) {
			$id = DflipBooks::attachment_for_url( $url, $this->files );
			if ( $id > 0 && $this->files->is_protected( $id ) && FileAccessPolicy::ALLOW !== $this->decision( $id ) ) {
				return $this->paywall_html();
			}
		}
		return $out;
	}

	/**
	 * Point a shortcode's output at protected URLs.
	 *
	 * @param string $output Shortcode HTML.
	 * @param mixed  $tag    Shortcode tag (core passes a string).
	 * @return string
	 */
	public function rewrite_shortcode( $output, mixed $tag = '' ) {
		return 'dflip' === $tag ? $this->rewrite_html( (string) $output ) : $output;
	}

	/**
	 * Point any uploads link to a protected PDF at its protected URL.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	public function rewrite_html( $html ) {
		$html = (string) $html;
		if ( false === stripos( $html, '.pdf' ) ) {
			return $html;
		}
		$uploads = wp_upload_dir( null, false );
		return UrlRewriter::rewrite(
			$html,
			(string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH ),
			(string) wp_parse_url( home_url(), PHP_URL_HOST ),
			function ( string $relative ): ?string {
				$id = $this->files->find_by_upload_path( $relative );
				return $id > 0 ? $this->files->url( $id ) : null;
			}
		);
	}

	/**
	 * Show the paywall in place of a File block that embeds a protected PDF.
	 *
	 * A File block without the embedded preview is only a link, which the
	 * protected URL already guards, so it is left as it is.
	 *
	 * @param string              $html  Block HTML.
	 * @param array<string,mixed> $block Parsed block.
	 * @return string
	 */
	public function gate_file_block( $html, $block ) {
		if ( ! is_array( $block ) || 'core/file' !== ( $block['blockName'] ?? '' ) ) {
			return $html;
		}
		$id = (int) ( $block['attrs']['id'] ?? 0 );
		if ( $id <= 0 || ! $this->files->is_protected( $id ) || empty( $block['attrs']['displayPreview'] ) ) {
			return $html;
		}
		return FileAccessPolicy::ALLOW === $this->decision( $id ) ? $html : $this->paywall_html();
	}

	/**
	 * Protect a new PDF once WordPress has made its preview images.
	 *
	 * Later than `add_attachment` on purpose: the previews are written next
	 * to the file, and they belong in uploads.
	 *
	 * @param array<string,mixed> $metadata      Attachment metadata.
	 * @param mixed               $attachment_id Attachment ID (core passes an int).
	 * @param mixed               $context       'create' or 'update'.
	 * @return array<string,mixed>
	 */
	public function protect_new_upload( $metadata, mixed $attachment_id = 0, mixed $context = 'create' ) {
		$attachment_id = HookArgs::id( $attachment_id );
		if ( $attachment_id <= 0 || 'create' !== $context || ! $this->enabled() || 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return $metadata;
		}
		$parent = (int) wp_get_post_parent_id( $attachment_id );
		$scope  = (string) $this->settings->get( 'e_edition_scope', 'dflip' );
		if ( 'all' === $scope || ( $parent > 0 && DflipBooks::POST_TYPE === get_post_type( $parent ) ) ) {
			// WordPress saves this metadata after the filter returns; ours lives in other keys.
			$this->protect_quietly( $attachment_id );
		}
		return $metadata;
	}

	/**
	 * Protect the PDF a dFlip book points at, whenever the book is saved.
	 *
	 * @param int    $meta_id   Meta row.
	 * @param int    $object_id Post.
	 * @param string $meta_key  Meta key.
	 * @param mixed  $value     Meta value.
	 */
	public function protect_book_pdf( $meta_id, $object_id, $meta_key, $value ): void {
		unset( $meta_id );
		if ( '_dflip_data' !== $meta_key || ! $this->enabled() || ! is_array( $value ) ) {
			return;
		}
		if ( 'pdf' !== (string) ( $value['source_type'] ?? 'pdf' ) || empty( $value['pdf_source'] ) ) {
			return;
		}
		$id = DflipBooks::attachment_for_url( (string) $value['pdf_source'], $this->files );
		if ( $id > 0 && 'application/pdf' === get_post_mime_type( $id ) ) {
			$this->protect_quietly( $id );
		}
		unset( $object_id );
	}

	/**
	 * Warn while the private folder is reachable from the web.
	 */
	public function fallback_notice(): void {
		if ( ! $this->enabled() || ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$storage = new PrivateStorage();
		if ( ! $storage->reachable_from_web() ) {
			return;
		}
		$fallback = PrivateStorage::MODE_FALLBACK === $storage->location()['mode'];
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'PaywallProject: e-edition PDFs are in a less safe folder.', 'paywallproject' ),
			$fallback
				? esc_html__( 'The folder outside your web root isn’t writable, so protected PDFs are in a randomly named folder inside wp-content. Anyone who learns that name can download them, because .htaccess rules don’t apply on nginx.', 'paywallproject' )
				: esc_html__( 'The private folder is inside your web root (the document root is a symlink), so anyone who guesses a file’s path can download it. Set PPACCESS_PRIVATE_DIR to a folder outside the web root, or deny /ppaccess-private/ in the web server.', 'paywallproject' ),
			esc_url( admin_url( 'admin.php?page=ppaccess-settings&tab=e-edition' ) ),
			esc_html__( 'See how to fix it', 'paywallproject' )
		);
	}

	/**
	 * Warn about PDFs that automatic protection couldn't move. They are
	 * still public until someone protects them.
	 */
	public function protect_failed_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$failed = array_values( array_filter( array_map( 'intval', (array) get_option( self::FAILED_OPTION, array() ) ) ) );
		$failed = array_values( array_filter( $failed, fn( int $id ): bool => ! $this->files->is_protected( $id ) && 'application/pdf' === get_post_mime_type( $id ) ) );
		if ( array() === $failed ) {
			delete_option( self::FAILED_OPTION );
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'PaywallProject: some PDFs could not be protected and are still public.', 'paywallproject' ),
			/* translators: %s: attachment IDs. */
			esc_html( sprintf( __( 'Attachment IDs: %s. Protect them from the media library; the audit log has the reason.', 'paywallproject' ), implode( ', ', $failed ) ) )
		);
	}

	/**
	 * What the current reader may do with a file.
	 *
	 * @param int $attachment_id The PDF.
	 * @return string FileAccessPolicy constant.
	 */
	private function decision( int $attachment_id ): string {
		return (string) apply_filters( 'ppaccess_e_edition_file_access', $this->policy->decide( get_current_user_id(), $attachment_id ), $attachment_id );
	}

	/**
	 * The paywall card, or a plain prompt where there's no post to hang it on.
	 *
	 * @return string
	 */
	private function paywall_html(): string {
		$post = get_post();
		if ( $post instanceof WP_Post ) {
			$card = $this->engine->paywall_card_html(
				$post,
				array(
					'action'         => 'block',
					'reason'         => 'e_edition',
					'required_level' => null,
				)
			);
			if ( '' !== trim( $card ) ) {
				return '<div class="ppaccess-e-edition-paywall">' . $card . '</div>';
			}
		}
		$subscribe = ( new FrontendUrlResolver( $this->settings ) )->subscribe_page_url();
		return sprintf(
			'<div class="ppaccess-e-edition-paywall"><p>%1$s</p><p><a href="%2$s">%3$s</a> &middot; <a href="%4$s">%5$s</a></p></div>',
			esc_html__( 'The e-edition is for subscribers.', 'paywallproject' ),
			esc_url( $subscribe ),
			esc_html__( 'Subscribe', 'paywallproject' ),
			esc_url( wp_login_url( get_permalink() ? (string) get_permalink() : home_url( '/' ) ) ),
			esc_html__( 'Log in', 'paywallproject' )
		);
	}

	/**
	 * Protect a file, logging instead of breaking the upload or the save.
	 *
	 * @param int $attachment_id Attachment.
	 */
	private function protect_quietly( int $attachment_id ): void {
		$failed = array_map( 'intval', (array) get_option( self::FAILED_OPTION, array() ) );
		try {
			$this->migrator->one( Migrator::OP_PROTECT, $attachment_id );
			if ( in_array( $attachment_id, $failed, true ) ) {
				update_option( self::FAILED_OPTION, array_values( array_diff( $failed, array( $attachment_id ) ) ), false );
			}
		} catch ( Throwable $e ) {
			// The PDF stays public; tell an admin rather than only the log.
			$failed[] = $attachment_id;
			update_option( self::FAILED_OPTION, array_slice( array_values( array_unique( $failed ) ), -50 ), false );
			$this->logger->error(
				'e_edition_protect_failed',
				array(
					'attachment_id' => $attachment_id,
					'error'         => $e->getMessage(),
				)
			);
		}
	}
}
