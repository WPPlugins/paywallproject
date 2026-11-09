<?php
/**
 * Downloads a subscriber export built from a saved template.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Export\ExportFileWriter;
use PaywallProjectAccess\Export\ExportTemplateBuilder;
use PaywallProjectAccess\Export\ExportTemplates;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Streams a template export as CSV or XLSX. The template picks the file
 * type; the request names only the template.
 *
 * Used by Tools → Export subscribers and by the quick buttons on the
 * Subscribers page, so both give the same file.
 */
final class RunExportTemplateHandler extends FormHandler {

	/**
	 * Returns the admin-post action name.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_run_export_template';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		$file = $this->prepare();
		nocache_headers();
		header( 'Content-Type: ' . $file['type'] );
		header( 'Content-Disposition: attachment; filename=' . $file['name'] );
		echo $file['bytes']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- File download body.
		exit;
	}

	/**
	 * Check the request and build the file. Split from handle() so tests can
	 * reach it without the headers and exit.
	 *
	 * @return array{name: string, type: string, bytes: string, total: int}
	 */
	public function prepare(): array {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_run_export_template' );
		$tpl = ExportTemplates::find( isset( $_POST['template'] ) ? sanitize_key( wp_unslash( (string) $_POST['template'] ) ) : '' );
		if ( null === $tpl ) {
			wp_die( esc_html__( 'That export template no longer exists. Reload the page and try again.', 'paywallproject' ), 404 );
		}
		return self::file( $this->container->get( ExportTemplateBuilder::class ), $tpl );
	}

	/**
	 * Build the file for a template.
	 *
	 * @param ExportTemplateBuilder $builder Builder.
	 * @param array<string,mixed>   $tpl     Template.
	 * @return array{name: string, type: string, bytes: string, total: int}
	 */
	public static function file( ExportTemplateBuilder $builder, array $tpl ): array {
		$list = $builder->build( $tpl );
		if ( 'xlsx' === $tpl['format'] && ExportFileWriter::xlsx_available() ) {
			return array(
				'name'  => ExportFileWriter::filename( $tpl, 'xlsx' ),
				'type'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
				'bytes' => ExportFileWriter::xlsx( $list['header'], $list['rows'], $list['counts'] ),
				'total' => $list['total'],
			);
		}
		return array(
			'name'  => ExportFileWriter::filename( $tpl, 'csv' ),
			'type'  => 'text/csv; charset=utf-8',
			'bytes' => ExportFileWriter::csv( $list['header'], $list['rows'], (bool) $tpl['bom'] ),
			'total' => $list['total'],
		);
	}
}
