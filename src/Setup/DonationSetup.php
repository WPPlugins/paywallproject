<?php
/**
 * Sets a new site up to live on donations.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Setup;

use PaywallProjectAccess\Brand\Brand;
use PaywallProjectAccess\Brand\Wording;
use PaywallProjectAccess\Restrictions\MeterOptOut;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * The levels and settings of a site that asks for support but never locks a
 * reader out.
 *
 * Every piece already exists on the Levels, Paywall and Restrictions screens.
 * A publisher would have to find five of them and get each one right, and one
 * missed box is a reader locked out of a newsroom that promised not to do
 * that. The wizard applies them together instead.
 *
 * The level rows carry the same values the Levels screen saves for the same
 * choices (see LevelService::sanitize_form()).
 *
 * @package PaywallProjectAccess
 */
final class DonationSetup {

	public const DEFAULT_SUGGESTED = 10.0;

	public const DEFAULT_MINIMUM = 3.0;

	/**
	 * Constructor.
	 *
	 * @param LevelRepository $levels   Level repository.
	 * @param Settings        $settings Settings service.
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly Settings $settings
	) {}

	/**
	 * Create the two levels and point the settings at them.
	 *
	 * Does nothing when the site already has a level: someone will refresh the
	 * step after submitting it, and a site with plans of its own did not ask
	 * for two more.
	 *
	 * @param array<string,mixed> $input Unslashed form values: donation_free_name,
	 *                                   donation_supporter_name, donation_suggested,
	 *                                   donation_minimum. All optional.
	 * @return bool Whether the setup was applied.
	 */
	public function run( array $input = array() ): bool {
		if ( ! empty( $this->levels->all() ) ) {
			return false;
		}

		$currency  = strtoupper( (string) $this->settings->get( 'currency', 'USD' ) );
		$free      = self::free_level( (string) ( $input['donation_free_name'] ?? '' ), $currency );
		$supporter = self::supporter_level(
			(string) ( $input['donation_supporter_name'] ?? '' ),
			$currency,
			(float) ( $input['donation_suggested'] ?? self::DEFAULT_SUGGESTED ),
			(float) ( $input['donation_minimum'] ?? self::DEFAULT_MINIMUM )
		);

		// The slug column is unique, so two levels given the same name would
		// lose the second one.
		if ( $supporter['slug'] === $free['slug'] ) {
			$supporter['slug'] .= '-2';
		}

		$free_id = $this->levels->save( $free );
		if ( $free_id <= 0 ) {
			return false;
		}

		// A failed write here still leaves a site that keeps its promise to
		// readers, so the settings are saved either way. The publisher can add
		// the level on the Levels screen.
		$this->levels->save( $supporter );

		$this->settings->update( self::settings_for( $free_id, (string) $free['slug'] ) );

		return true;
	}

	/**
	 * The free level: an account, no payment, no end date.
	 *
	 * It has no access rules, so the site-wide article count applies to its
	 * readers. That is on purpose. When the count runs out the reader is asked
	 * to give, and the opt-out link lets them keep reading. A rule that allowed
	 * everything would mean they are never asked.
	 *
	 * @param string $name     Level name, or '' for the default.
	 * @param string $currency Currency code.
	 * @return array<string,mixed> Level data for LevelRepository::save().
	 */
	public static function free_level( string $name, string $currency ): array {
		$name = sanitize_text_field( $name );
		$name = '' !== $name ? $name : __( 'Free reader', 'paywallproject' );
		$slug = sanitize_title( $name );

		return array(
			'name'                  => $name,
			'slug'                  => '' !== $slug ? $slug : 'free-reader',
			'price'                 => 0.0,
			'currency'              => $currency,
			'interval'              => 'month',
			// 0 means the access never expires.
			'interval_count'        => 0,
			'recurring'             => 0,
			'post_types'            => array( 'post' ),
			'taxonomies'            => array(),
			'access_rules'          => array(),
			'custom_amount_enabled' => 0,
			'meter_opt_out'         => 1,
			'meter_opt_out_days'    => MeterOptOut::DEFAULT_DAYS,
			'meter_opt_out_label'   => '',
			'status'                => 'active',
		);
	}

	/**
	 * The supporter level: the reader chooses an amount and gives it monthly.
	 *
	 * The price is 0 because a level where the buyer chooses the amount has no
	 * fixed price. For the same reason it needs a rule that allows everything:
	 * a level with a price of 0 and no rules is read as a free level.
	 *
	 * The opt-out is on for supporters whose payment fails or who stop giving.
	 * They go back to being asked, and can still keep reading.
	 *
	 * @param string $name      Level name, or '' for the default.
	 * @param string $currency  Currency code.
	 * @param float  $suggested Amount the form starts on.
	 * @param float  $minimum   Smallest amount the form accepts.
	 * @return array<string,mixed> Level data for LevelRepository::save().
	 */
	public static function supporter_level( string $name, string $currency, float $suggested = self::DEFAULT_SUGGESTED, float $minimum = self::DEFAULT_MINIMUM ): array {
		$name = sanitize_text_field( $name );
		$name = '' !== $name ? $name : __( 'Supporter', 'paywallproject' );
		$slug = sanitize_title( $name );

		$minimum   = max( 0.0, $minimum );
		$suggested = $suggested > 0 ? $suggested : self::DEFAULT_SUGGESTED;
		// A suggestion below the minimum would be refused by its own form.
		$suggested = max( $suggested, $minimum );

		return array(
			'name'                   => $name,
			'slug'                   => '' !== $slug ? $slug : 'supporter',
			'price'                  => 0.0,
			'currency'               => $currency,
			'interval'               => 'month',
			'interval_count'         => 1,
			'recurring'              => 1,
			'post_types'             => array( 'post' ),
			'taxonomies'             => array(),
			'access_rules'           => array(
				array(
					'allowed'   => -1,
					'post_type' => 'post',
					'taxonomy'  => '',
					'term'      => 0,
				),
			),
			'subscribe_button_label' => __( 'Donate', 'paywallproject' ),
			'custom_amount_enabled'  => 1,
			'custom_amount_min'      => $minimum,
			// 0 means no maximum.
			'custom_amount_max'      => 0.0,
			'custom_amount_default'  => $suggested,
			'meter_opt_out'          => 1,
			'meter_opt_out_days'     => MeterOptOut::DEFAULT_DAYS,
			'meter_opt_out_label'    => '',
			'status'                 => 'active',
		);
	}

	/**
	 * The settings that go with the two levels.
	 *
	 * The two level settings name the free level differently: the sign-up box
	 * stores its slug, lapsed access stores its ID.
	 *
	 * @param int    $free_level_id   ID of the free level.
	 * @param string $free_level_slug Slug of the free level.
	 * @return array<string,mixed>
	 */
	public static function settings_for( int $free_level_id, string $free_level_slug ): array {
		return array(
			'paywall_free_registration_enabled' => 1,
			'paywall_free_registration_level'   => $free_level_slug,
			'lapsed_free_access_enabled'        => 1,
			'lapsed_free_access_level'          => $free_level_id,
			Wording::SETTING                    => Brand::WORDING_DONATION,
		);
	}

	/**
	 * Whether this site was set up for donations.
	 *
	 * Reads the stored choice, not the brand. A donation brand whose publisher
	 * chose subscriptions in the wizard is a subscription site.
	 *
	 * @param Settings $settings Settings service.
	 * @return bool
	 */
	public static function applies_to( Settings $settings ): bool {
		return Brand::WORDING_DONATION === (string) $settings->get( Wording::SETTING, 'auto' );
	}
}
