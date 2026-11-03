<?php
/**
 * Per-PDF protection from the media library.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\EEdition;

use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Settings;
use Throwable;
use WP_Post;

/**
 * A "Protect this PDF" checkbox on each PDF, plus bulk actions and a column
 * in the media list.
 *
 * A file protected here follows the same e-edition rules as any other
 * protected PDF; there is one kind of protected file. The checkbox needs the
 * "Protect e-edition PDFs" switch on, so the access rules have been set.
 * Under the "Every PDF" scope every PDF is protected already, so the box
 * shows ticked and can't be changed.
 *
 * @package PaywallProjectAccess\EEdition
 */
final class MediaControl {

	public const FIELD = 'ppaccess_protect';

	public const BULK_PROTECT   = 'ppaccess_protect_pdfs';
	public const BULK_UNPROTECT = 'ppaccess_unprotect_pdfs';

	private const NOTICE_ARG = 'ppaccess_pdfs';

	/**
	 * Constructor.
	 *
	 * @param Settings       $settings Site settings.
	 * @param ProtectedFiles $files    Protected attachments.
	 * @param Migrator       $migrator Protect/unprotect with audit.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly ProtectedFiles $files,
		private readonly Migrator $migrator
	) {}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'attachment_fields_to_edit', array( $this, 'fields_to_edit' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( $this, 'fields_to_save' ), 10, 2 );
		add_filter( 'bulk_actions-upload', array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk' ), 10, 3 );
		add_filter( 'manage_media_columns', array( $this, 'columns' ) );
		add_action( 'manage_media_custom_column', array( $this, 'column' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'bulk_notice' ) );
	}

	/**
	 * Why the checkbox can't be changed, or '' when it can.
	 *
	 * @return string `off`, `all` or ''.
	 */
	public function locked_reason(): string {
		if ( 1 !== (int) $this->settings->get( 'e_edition_protect', 0 ) ) {
			return 'off';
		}
		return 'all' === (string) $this->settings->get( 'e_edition_scope', 'dflip' ) ? 'all' : '';
	}

	/**
	 * Whether the current user may protect or unprotect this file.
	 *
	 * @param int $attachment_id Attachment.
	 * @return bool
	 */
	public function can_change( int $attachment_id ): bool {
		return current_user_can( Capabilities::MANAGE ) && current_user_can( 'edit_post', $attachment_id );
	}

	/**
	 * Apply the checkbox.
	 *
	 * @param int  $attachment_id Attachment.
	 * @param bool $protect       Ticked.
	 * @return string ProtectedFiles result; SKIPPED when nothing may or needs to change.
	 * @throws \RuntimeException When the file can't be moved.
	 */
	public function apply( int $attachment_id, bool $protect ): string {
		if ( 'application/pdf' !== get_post_mime_type( $attachment_id ) || '' !== $this->locked_reason() || ! $this->can_change( $attachment_id ) ) {
			return ProtectedFiles::SKIPPED;
		}
		return $this->migrator->one( $protect ? Migrator::OP_PROTECT : Migrator::OP_UNPROTECT, $attachment_id );
	}

	/**
	 * Add the checkbox to a PDF's edit screen and the media modal.
	 *
	 * @param array<string,mixed> $fields Fields.
	 * @param WP_Post             $post   Attachment.
	 * @return array<string,mixed>
	 */
	public function fields_to_edit( $fields, $post ) {
		if ( ! $post instanceof WP_Post || 'application/pdf' !== get_post_mime_type( $post->ID ) ) {
			return $fields;
		}
		$id      = (int) $post->ID;
		$reason  = $this->locked_reason();
		$checked = $this->files->is_protected( $id ) || 'all' === $reason;
		$locked  = '' !== $reason || ! $this->can_change( $id );
		$name    = 'attachments[' . $id . '][' . self::FIELD . ']';

		$html = sprintf(
			'<input type="hidden" name="%1$s" value="0" /><label><input type="checkbox" id="%2$s" name="%1$s" value="1" %3$s %4$s /> %5$s</label>',
			esc_attr( $name ),
			esc_attr( self::FIELD . '-' . $id ),
			checked( $checked, true, false ),
			$locked ? 'disabled="disabled"' : '',
			esc_html__( 'Protect this PDF (subscribers only)', 'paywallproject' )
		);

		$settings = '<a href="' . esc_url( admin_url( 'admin.php?page=ppaccess-settings&tab=e-edition' ) ) . '">' . esc_html__( 'Settings → E-edition', 'paywallproject' ) . '</a>';
		if ( 'off' === $reason ) {
			/* translators: %s: link to the e-edition settings. */
			$help = sprintf( esc_html__( 'Turn on "Protect e-edition PDFs" in %s first. That is where you choose who can read protected PDFs.', 'paywallproject' ), $settings );
		} elseif ( 'all' === $reason ) {
			/* translators: %s: link to the e-edition settings. */
			$help = sprintf( esc_html__( 'Every PDF is protected, because %s is set to protect every PDF in the media library.', 'paywallproject' ), $settings );
		} else {
			/* translators: %s: link to the e-edition settings. */
			$help = sprintf( esc_html__( 'Moves the file to private storage. Readers then need the access set in %s. Untick to make it public again.', 'paywallproject' ), $settings );
		}

		$fields[ self::FIELD ] = array(
			'label' => __( 'E-edition', 'paywallproject' ),
			'input' => 'html',
			'html'  => $html,
			'helps' => $help,
		);
		return $fields;
	}

	/**
	 * Save the checkbox, from the edit screen or the media modal.
	 *
	 * @param array<string,mixed> $post       Post data.
	 * @param array<string,mixed> $attachment Submitted fields.
	 * @return array<string,mixed>
	 */
	public function fields_to_save( $post, $attachment ) {
		if ( ! is_array( $attachment ) || ! array_key_exists( self::FIELD, $attachment ) ) {
			return $post;
		}
		$id = (int) ( $post['ID'] ?? 0 );
		if ( $id <= 0 ) {
			return $post;
		}
		try {
			$this->apply( $id, '1' === (string) $attachment[ self::FIELD ] );
		} catch ( Throwable $e ) {
			$post['errors'][ self::FIELD ]['errors'][] = $e->getMessage();
		}
		return $post;
	}

	/**
	 * Bulk actions in the media list.
	 *
	 * @param array<string,string> $actions Actions.
	 * @return array<string,string>
	 */
	public function bulk_actions( $actions ) {
		if ( '' === $this->locked_reason() && current_user_can( Capabilities::MANAGE ) ) {
			$actions[ self::BULK_PROTECT ]   = __( 'Protect PDFs', 'paywallproject' );
			$actions[ self::BULK_UNPROTECT ] = __( 'Unprotect PDFs', 'paywallproject' );
		}
		return $actions;
	}

	/**
	 * Run a bulk action; other files than PDFs are skipped.
	 *
	 * @param string    $redirect Where to go next.
	 * @param string    $action   Chosen action.
	 * @param list<int> $ids      Attachments.
	 * @return string
	 */
	public function handle_bulk( $redirect, $action, $ids ) {
		if ( ! in_array( $action, array( self::BULK_PROTECT, self::BULK_UNPROTECT ), true ) ) {
			return $redirect;
		}
		$changed = 0;
		$failed  = 0;
		foreach ( (array) $ids as $id ) {
			try {
				if ( ProtectedFiles::SKIPPED !== $this->apply( (int) $id, self::BULK_PROTECT === $action ) ) {
					++$changed;
				}
			} catch ( Throwable $e ) {
				++$failed;
			}
		}
		return add_query_arg( self::NOTICE_ARG, $changed . '-' . $failed, $redirect );
	}

	/**
	 * Report a bulk action.
	 */
	public function bulk_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$raw = isset( $_GET[ self::NOTICE_ARG ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ self::NOTICE_ARG ] ) ) : '';
		if ( 1 !== preg_match( '/^(\d+)-(\d+)$/', $raw, $m ) ) {
			return;
		}
		/* translators: 1: files changed, 2: files that failed. */
		$text = sprintf( __( 'PaywallProject: %1$d PDF(s) changed, %2$d failed. Failures are in the audit log.', 'paywallproject' ), (int) $m[1], (int) $m[2] );
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', (int) $m[2] > 0 ? 'warning' : 'success', esc_html( $text ) );
	}

	/**
	 * Add the "Protected" column.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public function columns( $columns ) {
		$columns[ self::FIELD ] = __( 'Protected', 'paywallproject' );
		return $columns;
	}

	/**
	 * Fill the "Protected" column.
	 *
	 * @param string $column        Column.
	 * @param int    $attachment_id Attachment.
	 */
	public function column( $column, $attachment_id ): void {
		if ( self::FIELD === $column && $this->files->is_protected( (int) $attachment_id ) ) {
			echo '<span class="dashicons dashicons-lock" aria-hidden="true"></span> ' . esc_html__( 'Subscribers only', 'paywallproject' );
		}
	}
}
