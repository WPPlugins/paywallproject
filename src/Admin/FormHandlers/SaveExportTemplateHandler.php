<?php
/**
 * Saves a subscriber export template.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Export\ExportTemplates;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Saves a subscriber export template from the Tools → Export subscribers editor.
 */
final class SaveExportTemplateHandler extends FormHandler {

	/**
	 * Returns the admin-post action name.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_export_template';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		$tpl    = $this->save();
		$parsed = ExportTemplates::parse_recipients( wp_unslash( (string) ( $_POST['email_recipients'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- save() checked the nonce; parse_recipients() sanitizes each address.
		$left   = count( $parsed['invalid'] ) + count( $parsed['over'] );
		if ( $left > 0 ) {
			// The count, not the addresses: a notice travels in the redirect URL.
			// The editor shows the addresses that were kept.
			$this->redirect_with_notice(
				'ppaccess-tools',
				sprintf(
					/* translators: 1: number of addresses left out, 2: most email addresses allowed. */
					_n( 'Export template saved. %1$d address was left out: only valid email addresses are kept, up to %2$d.', 'Export template saved. %1$d addresses were left out: only valid email addresses are kept, up to %2$d.', $left, 'paywallproject' ),
					$left,
					ExportTemplates::MAX_RECIPIENTS
				),
				'warning',
				array( 'export_template' => $tpl['id'] )
			);
			return;
		}
		$this->redirect_with_notice(
			'ppaccess-tools',
			__( 'Export template saved.', 'paywallproject' ),
			'success',
			array( 'export_template' => $tpl['id'] )
		);
	}

	/**
	 * Check the request and save the template. Split from handle() so tests
	 * can reach it without the redirect and exit.
	 *
	 * @return array<string,mixed> The saved template.
	 */
	public function save(): array {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_save_export_template' );
		$post     = wp_unslash( $_POST );
		$id       = sanitize_key( (string) ( $post['id'] ?? '' ) );
		$existing = '' !== $id ? ExportTemplates::find( $id ) : null;
		$keys     = array_map( 'sanitize_key', (array) ( $post['column_key'] ?? array() ) );
		$labels   = array_map( 'sanitize_text_field', (array) ( $post['column_label'] ?? array() ) );
		$columns  = array();
		foreach ( $keys as $i => $key ) {
			$columns[] = array(
				'key'   => $key,
				'label' => (string) ( $labels[ $i ] ?? '' ),
			);
		}
		return ExportTemplates::save(
			array(
				'id'               => null !== $existing ? $id : '',
				'name'             => sanitize_text_field( (string) ( $post['name'] ?? '' ) ),
				'levels'           => array_map( 'absint', (array) ( $post['levels'] ?? array() ) ),
				'statuses'         => array_map( 'sanitize_key', (array) ( $post['statuses'] ?? array() ) ),
				'columns'          => $columns,
				'date_format'      => sanitize_text_field( (string) ( $post['date_format'] ?? '' ) ),
				'zip_plus4'        => ! empty( $post['zip_plus4'] ),
				'bom'              => ! empty( $post['bom'] ),
				'format'           => sanitize_key( (string) ( $post['format'] ?? 'csv' ) ),
				'name_fallback'    => ! empty( $post['name_fallback'] ),
				'address_source'   => sanitize_key( (string) ( $post['address_source'] ?? '' ) ),
				'require_address'  => ! empty( $post['require_address'] ),
				'sort'             => sanitize_key( (string) ( $post['sort'] ?? '' ) ),
				'pinned'           => ! empty( $post['pinned'] ),
				'button_style'     => sanitize_key( (string) ( $post['button_style'] ?? 'default' ) ),
				'email_recipients' => (string) ( $post['email_recipients'] ?? '' ),
				'email_weekday'    => (int) ( $post['email_weekday'] ?? ExportTemplates::NO_EMAIL ),
			)
		);
	}
}
