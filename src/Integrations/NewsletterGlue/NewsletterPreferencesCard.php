<?php
/**
 * The "Newsletters" card on My Account.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\NewsletterGlue;

/**
 * The "Newsletters" card on My Account.
 *
 * Renders only a placeholder; the choices are fetched after the page loads.
 * Every lookup is a round trip to Newsletter Glue's cloud, and a slow one
 * should leave the rest of My Account usable rather than hold it up.
 */
final class NewsletterPreferencesCard {

	/**
	 * Constructor.
	 *
	 * @param NewsletterPreferences $preferences Preferences service.
	 */
	public function __construct( private readonly NewsletterPreferences $preferences ) {}

	/**
	 * Register the account card hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_account_cards', array( $this, 'render' ) );
	}

	/**
	 * Echo the card.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! $this->preferences->enabled() ) {
			return;
		}

		wp_enqueue_script(
			'ppaccess-newsletter-preferences',
			PPACCESS_PLUGIN_URL . 'assets/frontend/js/newsletter-preferences.js',
			array( 'ppaccess-frontend' ),
			PPACCESS_VERSION,
			true
		);
		wp_localize_script(
			'ppaccess-newsletter-preferences',
			'ppaccessNewsletterPrefs',
			array(
				'i18n' => array(
					'loadFailed' => __( 'We couldn\'t load your newsletter preferences. Please refresh the page to try again.', 'paywallproject' ),
					'saveFailed' => __( 'That change didn\'t save. Please try again.', 'paywallproject' ),
					'saved'      => __( 'Saved.', 'paywallproject' ),
					'saving'     => __( 'Saving…', 'paywallproject' ),
					'topics'     => __( 'Topics', 'paywallproject' ),
					'blocked'    => __( 'We can\'t email this address right now. Please contact us.', 'paywallproject' ),
				),
			)
		);
		?>
		<section class="ppaccess-account-card ppaccess-newsletter-prefs" data-ppaccess-newsletter-prefs>
			<h3 class="ppaccess-account-card-title"><?php esc_html_e( 'Newsletters', 'paywallproject' ); ?></h3>
			<p class="ppaccess-field-hint"><?php esc_html_e( 'Choose which emails you\'d like to get from us. Changes save as you make them.', 'paywallproject' ); ?></p>
			<div data-ppaccess-newsletter-prefs-list aria-busy="true">
				<p class="ppaccess-field-hint"><?php esc_html_e( 'Loading your preferences…', 'paywallproject' ); ?></p>
			</div>
			<p class="ppaccess-field-hint" data-ppaccess-newsletter-prefs-message role="status" aria-live="polite"></p>
			<noscript><p class="ppaccess-field-hint"><?php esc_html_e( 'Turn on JavaScript to manage your newsletters here, or use the "Manage subscription" link at the bottom of any newsletter.', 'paywallproject' ); ?></p></noscript>
		</section>
		<?php
	}
}
