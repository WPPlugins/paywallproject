<?php
/**
 * Save custom registration field handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Support\Capabilities;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

/**
 * Save custom field handler.
 */
final class SaveCustomFieldHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_custom_field';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_save_custom_field' );
		$post = wp_unslash( $_POST );
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Registration custom fields store admin-selected user meta keys.
		$fields   = (array) get_option( 'ppaccess_registration_fields', array() );
		$fields[] = array(
			'label'        => sanitize_text_field( (string) ( $post['label'] ?? '' ) ),
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- This is a custom registration-field meta key setting, not a query.
				'meta_key' => sanitize_key( (string) ( $post['meta_key'] ?? '' ) ),
			'type'         => sanitize_key( (string) ( $post['type'] ?? 'text' ) ),
			'required'     => ! empty( $post['required'] ),
			'locations'    => array_values( array_filter( array_map( 'sanitize_key', (array) ( $post['locations'] ?? array() ) ) ) ),
		);
		update_option( 'ppaccess_registration_fields', $fields, false );
		$this->redirect_with_notice( 'ppaccess-settings', __( 'Field added.', 'paywallproject' ), 'success', array( 'tab' => 'registration-fields' ) );
	}
}
