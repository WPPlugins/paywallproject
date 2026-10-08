<?php
/**
 * AJAX handler for the subscribers level-filter presets.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Admin\ListTables\SubscriberLevelPresets;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Saves and deletes the shared level-filter presets used by the Subscribers
 * list table dropdown. Both endpoints return the updated preset list.
 *
 * @package PaywallProjectAccess
 */
final class LevelPresetsHandler {

	/**
	 * Nonce action shared with the localized admin script.
	 *
	 * @var string
	 */
	public const NONCE = 'ppaccess_level_presets';

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Register the wp_ajax actions.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_ajax_ppaccess_save_level_preset', array( $this, 'handle_save' ) );
		add_action( 'wp_ajax_ppaccess_delete_level_preset', array( $this, 'handle_delete' ) );
	}

	/**
	 * Save (create or overwrite) a preset.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		$name = isset( $_POST['name'] ) && is_scalar( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$ids  = isset( $_POST['level_ids'] ) ? array_filter( map_deep( (array) wp_unslash( $_POST['level_ids'] ), 'absint' ), 'is_int' ) : array();

		$updated = SubscriberLevelPresets::add( get_option( SubscriberLevelPresets::OPTION, array() ), $name, $ids );
		if ( null === $updated ) {
			wp_send_json_error(
				array( 'message' => __( 'Could not save the preset. Check the name, select at least one level, and note the preset limit.', 'paywallproject' ) ),
				400
			);
		}

		update_option( SubscriberLevelPresets::OPTION, $updated, false );
		wp_send_json_success( array( 'presets' => $updated ) );
	}

	/**
	 * Delete a preset by name.
	 *
	 * @return void
	 */
	public function handle_delete(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		$name = isset( $_POST['name'] ) && is_scalar( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';

		$updated = SubscriberLevelPresets::remove( get_option( SubscriberLevelPresets::OPTION, array() ), $name );
		update_option( SubscriberLevelPresets::OPTION, $updated, false );
		wp_send_json_success( array( 'presets' => $updated ) );
	}
}
