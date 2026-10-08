<?php
/**
 * Reset content restriction settings to defaults.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Reset restrictions handler.
 */
final class ResetRestrictionsHandler extends FormHandler {

	private const KEYS = array(
		'meter_count',
		'meter_post_types',
		'restricted_post_types',
		'restricted_categories',
		'restricted_tags',
		'restriction_rules',
		'content_restrictions',
		'block_level_marker',
		'lead_in_words',
		'js_post_container',
		'js_page_container',
		'meter_period_value',
		'meter_period_unit',
	);

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_reset_restrictions';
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
		check_admin_referer( 'ppaccess_reset_restrictions' );

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		$defaults = $settings->defaults();
		$reset    = array();
		foreach ( self::KEYS as $key ) {
			if ( array_key_exists( $key, $defaults ) ) {
				$reset[ $key ] = $defaults[ $key ];
			}
		}
		$current = $settings->all();
		if ( isset( $current['bypass_restriction_roles'] ) ) {
			$reset['bypass_restriction_roles'] = array( 'administrator', 'editor' );
		}
		$settings->update( $reset );

		$this->redirect_with_notice( 'ppaccess-restrictions', __( 'Restrictions reset.', 'paywallproject' ) );
	}
}
