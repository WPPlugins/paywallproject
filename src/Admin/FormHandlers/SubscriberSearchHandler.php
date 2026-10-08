<?php
/**
 * AJAX handler for the subscriber quick-jump autocomplete.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Admin\SubscriberSearch;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Returns matching subscribers as JSON for the detail-page quick-jump field,
 * so admins can hop straight from one subscriber to another.
 *
 * @package PaywallProjectAccess
 */
final class SubscriberSearchHandler {

	/**
	 * Nonce action shared with the localized admin script.
	 *
	 * @var string
	 */
	public const NONCE = 'ppaccess_subscriber_search';

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Register the wp_ajax action.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_ajax_ppaccess_subscriber_search', array( $this, 'handle' ) );
	}

	/**
	 * Handle the AJAX request.
	 *
	 * @return void
	 */
	public function handle(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$term = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['term'] ) ) : '';
		if ( strlen( $term ) < 2 ) {
			wp_send_json_success( array( 'results' => array() ) );
		}

		wp_send_json_success( array( 'results' => SubscriberSearch::search( $term, 10 ) ) );
	}
}
