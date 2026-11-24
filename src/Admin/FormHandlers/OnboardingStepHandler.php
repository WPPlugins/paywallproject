<?php
/**
 * Saves one step of the setup wizard.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Setup\DonationSetup;
use PaywallProjectAccess\Setup\PageInstaller;
use PaywallProjectAccess\Setup\RecommendedSettings;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Handles a wizard step submission.
 *
 * Each case is written to be safe to run twice, because someone will refresh
 * the page after submitting it.
 *
 * @package PaywallProjectAccess
 */
final class OnboardingStepHandler extends FormHandler {

	/**
	 * The admin-post action.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_onboarding_step';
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
		check_admin_referer( 'ppaccess_onboarding_step' );

		$post = wp_unslash( $_POST );
		$step = max( 1, (int) ( $post['step'] ?? 1 ) );

		$this->save_step( $step, $post );

		$this->redirect_to_step( min( 6, $step + 1 ), 6 === $step );
	}

	/**
	 * Save what one step submitted.
	 *
	 * Apart from handle() so a test can run a step without the redirect that
	 * ends the request.
	 *
	 * @param int                 $step Step number.
	 * @param array<string,mixed> $post Unslashed form values.
	 * @return void
	 */
	public function save_step( int $step, array $post ): void {
		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );

		switch ( $step ) {
			case 2:
				// A form without the choice is the subscription form.
				if ( 'donation' === ( $post['setup_type'] ?? '' ) ) {
					( new DonationSetup( $this->container->get( LevelRepository::class ), $settings ) )->run( $post );
				} else {
					$this->create_first_level( $post );
				}
				break;

			case 3:
				( new PageInstaller( $settings ) )->install();
				break;

			case 4:
				$free  = max( 0, min( 100, (int) ( $post['free_articles'] ?? 1 ) ) );
				$rules = (array) $settings->get( 'content_restrictions', array() );

				// A donation site keeps at least one free article. With none,
				// readers get no link to keep reading.
				$values = DonationSetup::applies_to( $settings )
					? RecommendedSettings::donation_access_for( $rules, $free )
					: RecommendedSettings::access_for( $rules, $free );

				// The checkbox is absent when unticked, and a publisher who
				// unticked it meant it.
				if ( empty( $post['ip_metering'] ) ) {
					$values['ip_blocker_enabled'] = 0;
				}

				$settings->update( $values );
				break;

			case 5:
				$settings->update( RecommendedSettings::checkout() );
				break;

			case 6:
				$this->save_captcha( $settings, $post );
				break;
		}
	}

	/**
	 * Create the first subscription level, unless one already exists.
	 *
	 * @param array<string,mixed> $post Submitted values.
	 * @return void
	 */
	private function create_first_level( array $post ): void {
		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );

		// Refreshing the step must not add a second plan.
		if ( ! empty( $levels->all() ) ) {
			return;
		}

		$name = sanitize_text_field( (string) ( $post['level_name'] ?? '' ) );
		$name = '' !== $name ? $name : __( 'Digital subscription', 'paywallproject' );

		$levels->save(
			array(
				'name'           => $name,
				'slug'           => sanitize_title( $name ),
				'price'          => max( 0, (float) ( $post['level_price'] ?? 8.0 ) ),
				'currency'       => 'USD',
				'interval'       => 'month',
				'interval_count' => 1,
				'recurring'      => 1,
				'post_types'     => array( 'post' ),
				'taxonomies'     => array(),
				'status'         => 'active',
			)
		);
	}

	/**
	 * Save captcha configuration, or nothing.
	 *
	 * @param Settings            $settings Settings service.
	 * @param array<string,mixed> $post     Submitted values.
	 * @return void
	 */
	private function save_captcha( Settings $settings, array $post ): void {
		$provider = sanitize_key( (string) ( $post['captcha_provider'] ?? 'none' ) );
		$site     = sanitize_text_field( (string) ( $post['captcha_site_key'] ?? '' ) );
		$secret   = sanitize_text_field( (string) ( $post['captcha_secret_key'] ?? '' ) );

		// A provider with no keys is worse than no provider: the signup form
		// would try to render a widget that cannot load, and the setting would
		// read as protected when nothing is being checked.
		if ( 'none' === $provider || '' === $site || '' === $secret ) {
			return;
		}

		$settings->update(
			array(
				'captcha_provider'   => $provider,
				'captcha_site_key'   => $site,
				'captcha_secret_key' => $secret,
			)
		);
	}

	/**
	 * @param int  $step     Step to land on.
	 * @param bool $finished Whether the wizard is complete.
	 * @return void
	 */
	private function redirect_to_step( int $step, bool $finished ): void {
		$url = $finished
			? admin_url( 'admin.php?page=ppaccess' )
			: admin_url( 'admin.php?page=ppaccess-onboarding&step=' . $step );

		wp_safe_redirect( $url );
		exit;
	}
}
