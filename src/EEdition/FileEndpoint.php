<?php
/**
 * Serves protected PDFs at ?ppaccess_file=<token>.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

/**
 * The only way to a protected PDF.
 *
 * Every request, each range request included, is checked against the
 * reader's own login cookie. That is why the URL carries no expiry: a link
 * pasted somewhere else opens nothing without a session that has access, and
 * an expiring link would break a flipbook left open, because pdf.js keeps
 * asking for byte ranges for as long as the reader turns pages.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class FileEndpoint {

	private const CHUNK = 1048576;

	/**
	 * Constructor.
	 *
	 * @param ProtectedFiles   $files  Protected attachments.
	 * @param FileAccessPolicy $policy Who may read them.
	 * @param AccessPage       $page   What a refused reader sees.
	 */
	public function __construct(
		private readonly ProtectedFiles $files,
		private readonly FileAccessPolicy $policy,
		private readonly AccessPage $page
	) {}

	/**
	 * Hook in. Runs on every request, so the file is served whether or not
	 * protection is currently switched on: turning the switch off must not
	 * make protected files public.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_serve' ), 99 );
	}

	/**
	 * Serve the file when the request asks for one.
	 */
	public function maybe_serve(): void {
		$this->maybe_preview();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read; access is checked per request below.
		if ( ! isset( $_GET[ ProtectedFiles::QUERY_VAR ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
		$token = sanitize_key( wp_unslash( (string) $_GET[ ProtectedFiles::QUERY_VAR ] ) );

		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Cache-Control: private, no-store, max-age=0', true );

		$attachment_id = $this->files->find_by_token( $token );
		$public        = $this->public_url( $attachment_id );
		if ( null !== $public ) {
			// Unprotected since the link was saved: the file is public again.
			wp_safe_redirect( $public, 302, 'PaywallProject' );
			exit;
		}
		$path = $attachment_id > 0 ? $this->files->private_path( $attachment_id ) : null;
		if ( null === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			$this->deny( 404, 0 );
			return;
		}

		$decision = $this->policy->decide( get_current_user_id(), $attachment_id );
		/**
		 * Filters whether the current visitor may open a protected PDF.
		 *
		 * @param string $decision      FileAccessPolicy::ALLOW, ::LOGIN or ::FORBIDDEN.
		 * @param int    $attachment_id The PDF.
		 */
		$decision = (string) apply_filters( 'ppaccess_e_edition_file_access', $decision, $attachment_id );
		if ( FileAccessPolicy::LOGIN === $decision ) {
			$this->deny( 401, $attachment_id );
			return;
		}
		if ( FileAccessPolicy::ALLOW !== $decision ) {
			$this->deny( 403, $attachment_id );
			return;
		}

		$this->stream( $path );
	}

	/**
	 * Where a token for an unprotected file now points, or null.
	 *
	 * @param int $attachment_id Attachment from the token, 0 when none.
	 * @return string|null
	 */
	public function public_url( int $attachment_id ): ?string {
		if ( $attachment_id <= 0 || $this->files->is_protected( $attachment_id ) ) {
			return null;
		}
		$url = (string) wp_get_attachment_url( $attachment_id );
		return '' === $url || str_contains( $url, ProtectedFiles::QUERY_VAR . '=' ) ? null : $url;
	}

	/**
	 * Show an admin the access page in one state, with a sample issue and
	 * no real file. Anyone else falls through to the normal request.
	 */
	private function maybe_preview(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- preview_status() checks the nonce.
		$status = AccessPage::preview_status( wp_unslash( $_GET ) );
		if ( 0 === $status ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Cache-Control: private, no-store, max-age=0', true );
		$data          = $this->page->content( $status, 0, home_url( '/' ) );
		$data['issue'] = __( 'Sample issue', 'paywallproject' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		add_action( 'template_redirect', fn() => $this->page->render( $data ), -1000 );
	}

	/**
	 * Send the file or the requested span of it, then stop.
	 *
	 * @param string $path Absolute path.
	 * @return never
	 */
	private function stream( string $path ): never {
		$size  = (int) filesize( $path );
		$range = RangeHeader::parse( isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_RANGE'] ) ) : '', $size );
		$name  = sanitize_file_name( basename( $path ) );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'session_write_close' ) ) {
			session_write_close();
		}

		header( 'Content-Type: application/pdf' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Disposition: inline; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Vary: Cookie, Range' );

		if ( 416 === $range['status'] ) {
			status_header( 416 );
			header( 'Content-Range: bytes */' . $size );
			header( 'Content-Length: 0' );
			exit;
		}
		$length = $range['end'] - $range['start'] + 1;
		status_header( $range['status'] );
		if ( 206 === $range['status'] ) {
			header( 'Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $size );
		}
		header( 'Content-Length: ' . $length );

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'HEAD' === $method || $size <= 0 ) {
			exit;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions -- Streaming a local file in chunks; WP_Filesystem has no partial read.
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			exit;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		fseek( $handle, $range['start'] );
		$left = $length;
		while ( $left > 0 && ! feof( $handle ) && ! connection_aborted() ) {
			$chunk = fread( $handle, (int) min( self::CHUNK, $left ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file body.
			$left -= strlen( $chunk );
			flush();
		}
		fclose( $handle );
		// phpcs:enable
		exit;
	}

	/**
	 * Refuse with the access page.
	 *
	 * The page renders inside the theme, which is not loaded yet at `init`,
	 * so it waits for `template_redirect`, ahead of canonical redirects and
	 * other plugins. The no-cache and noindex headers are already sent.
	 *
	 * @param int $status        HTTP status.
	 * @param int $attachment_id The PDF, 0 when unknown.
	 */
	private function deny( int $status, int $attachment_id ): void {
		$pdf_url = 0 < $attachment_id ? $this->files->url( $attachment_id ) : home_url( '/' );
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['HTTP_REFERER'] ) ) : '';
		$data    = $this->page->content( $status, $attachment_id, AccessPage::return_url( $pdf_url, $referer ) );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		status_header( $status );
		add_action( 'template_redirect', fn() => $this->page->render( $data ), -1000 );
	}
}
