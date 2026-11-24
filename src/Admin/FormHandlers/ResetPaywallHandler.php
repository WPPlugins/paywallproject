<?php
/**
 * Reset paywall settings to defaults.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Reset paywall handler.
 */
final class ResetPaywallHandler extends FormHandler {

	private const KEYS = array(
		'paywall_preset',
		'paywall_layout',
		'paywall_fade_color',
		'paywall_box_bg',
		'paywall_box_text',
		'paywall_box_button_bg',
		'paywall_box_button_text',
		'paywall_box_terms_text',
		'paywall_show_plans',
		'paywall_plan_ids',
		'paywall_modal_trigger',
		'paywall_modal_delay',
		'paywall_modal_inline_checkout',
		'paywall_free_registration_enabled',
		'paywall_free_registration_level',
		'paywall_subscribe_heading',
		'paywall_subscribe_subhead',
		'paywall_subscribe_cta_label',
		'paywall_subscribe_cta_url',
		'paywall_subscribe_show_login',
		'paywall_category_copy_overrides',
		'paywall_past_due_heading',
		'paywall_past_due_subhead',
		'paywall_past_due_cta_label',
		'paywall_upgrade_heading',
		'paywall_upgrade_subhead',
		'paywall_upgrade_cta_label',
		'paywall_upgrade_cta_url',
		'print_button_enabled',
		'print_hide_selectors',
	);

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_reset_paywall';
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
		check_admin_referer( 'ppaccess_reset_paywall' );

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		$defaults = $settings->defaults();
		$reset    = array();
		foreach ( self::KEYS as $key ) {
			if ( array_key_exists( $key, $defaults ) ) {
				$reset[ $key ] = $defaults[ $key ];
			}
		}
		$settings->update( $reset );

		$this->redirect_with_notice( 'ppaccess-paywall', __( 'Paywall reset.', 'paywallproject' ) );
	}
}
