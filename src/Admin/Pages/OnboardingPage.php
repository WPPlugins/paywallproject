<?php
/**
 * Setup wizard.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Gateways\Stripe\PlatformConnection;
use PaywallProjectAccess\Gateways\Stripe\ConnectService;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Brand\Brand;
use PaywallProjectAccess\Setup\DonationSetup;
use PaywallProjectAccess\Setup\PageInstaller;
use PaywallProjectAccess\Setup\RecommendedSettings;
use PaywallProjectAccess\Support\Settings;

/**
 * Gets a new site from "plugin activated" to "taking subscriptions".
 *
 * Every step is safe to revisit. Someone will refresh, use the back button, or
 * come back a week later half finished, and none of that should produce a
 * second set of pages or a second subscription level.
 *
 * @package PaywallProjectAccess
 */
final class OnboardingPage extends BasePage {

	private const STEPS = 6;

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-onboarding';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Setup wizard';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$step = isset( $_GET['step'] ) ? max( 1, min( self::STEPS, absint( wp_unslash( $_GET['step'] ) ) ) ) : 1;
		// phpcs:enable

		$this->render_stepper( $step );

		switch ( $step ) {
			case 1:
				$this->render_payments();
				break;
			case 2:
				$this->render_level();
				break;
			case 3:
				$this->render_pages();
				break;
			case 4:
				$this->render_access();
				break;
			case 5:
				$this->render_checkout();
				break;
			case 6:
				$this->render_captcha();
				break;
		}
	}

	/**
	 * @param int $current Current step.
	 * @return void
	 */
	private function render_stepper( int $current ): void {
		$labels = array(
			1 => __( 'Payments', 'paywallproject' ),
			2 => __( 'Plan', 'paywallproject' ),
			3 => __( 'Pages', 'paywallproject' ),
			4 => __( 'Access', 'paywallproject' ),
			5 => __( 'Checkout', 'paywallproject' ),
			6 => __( 'Security', 'paywallproject' ),
		);

		echo '<ol class="ppaccess-stepper" style="display:flex;gap:24px;list-style:none;padding:0;margin:0 0 24px;flex-wrap:wrap">';
		foreach ( $labels as $i => $label ) {
			printf(
				'<li style="display:flex;align-items:center;gap:8px;%1$s"><span style="width:24px;height:24px;border-radius:50%%;background:%2$s;color:#fff;display:inline-flex;align-items:center;justify-content:center;font-weight:600;font-size:12px">%3$s</span> %4$s</li>',
				$i === $current ? 'font-weight:600' : 'color:#6b7280',
				esc_attr( $i <= $current ? '#1e2747' : '#cbd5e1' ),
				$i < $current ? '&#10003;' : (int) $i,
				esc_html( $label )
			);
		}
		echo '</ol>';
	}

	/**
	 * Step 1 — how the site takes money.
	 *
	 * @return void
	 */
	private function render_payments(): void {
		$settings   = $this->container->get( Settings::class );
		$gateway    = new StripeGateway( $settings );
		$mode       = $gateway->mode();
		$connection = PlatformConnection::for_mode( $mode );

		$this->intro(
			__( 'Payments', 'paywallproject' ),
			__( 'Nothing else in this wizard matters until money can move.', 'paywallproject' )
		);

		if ( $connection instanceof PlatformConnection ) {
			$this->done( sprintf( /* translators: %s: connected Stripe account id. */ __( 'Connected to Stripe — %s', 'paywallproject' ), $connection->account_id ) );
			$this->next( 2 );
			return;
		}

		if ( $gateway->is_configured() ) {
			$this->done( __( 'Stripe is configured with your own API keys.', 'paywallproject' ) );
			$this->next( 2 );
			return;
		}

		$quoted_rate = ( new ConnectService( $gateway ) )->quoted_fee_percent();
		if ( null === $quoted_rate ) {
			?>
			<p><?php esc_html_e( 'Connecting through PaywallProject is unavailable right now because the platform fee for this site could not be retrieved. Try again shortly.', 'paywallproject' ); ?></p>
			<?php
			$this->skip(
				2,
				__( 'Until Stripe is connected this site cannot take a payment at all. Readers can reach the subscribe page, but nothing can be bought.', 'paywallproject' ),
				true
			);
			return;
		}
		?>
		<p>
			<?php
			if ( $quoted_rate > 0.0 ) {
				printf(
					/* translators: %s: fee percentage, for example 2.5. */
					esc_html__( 'Connect the Stripe account you already have. PaywallProject handles the API keys, webhooks, renewals, cancellations and failed payments, and retains %s%% of each transaction.', 'paywallproject' ),
					esc_html( $this->format_rate( $quoted_rate ) )
				);
			} else {
				esc_html_e( 'Connect the Stripe account you already have. PaywallProject handles the API keys, webhooks, renewals, cancellations and failed payments, with no platform fee.', 'paywallproject' );
			}
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ppaccess_stripe_connect' ); ?>
			<input type="hidden" name="action" value="ppaccess_stripe_connect">
			<button type="submit" name="mode" value="live" class="ppaccess-button"><?php esc_html_e( 'Connect with Stripe', 'paywallproject' ); ?></button>
			<button type="submit" name="mode" value="test" class="button-link" style="margin-left:12px"><?php esc_html_e( 'Connect a test account instead', 'paywallproject' ); ?></button>
		</form>
		<?php
		$this->skip(
			2,
			__( 'Until Stripe is connected this site cannot take a payment at all — readers can reach the subscribe page but nothing can be bought.', 'paywallproject' ),
			true
		);
	}

	/**
	 * Step 2 — a plan to sell.
	 *
	 * @return void
	 */
	private function render_level(): void {
		$levels   = $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class );
		$existing = $levels->all();

		$this->intro(
			__( 'Your first plan', 'paywallproject' ),
			__( 'What a reader is buying. You can add more later, and change the price without losing subscribers.', 'paywallproject' )
		);

		if ( ! empty( $existing ) ) {
			$this->done(
				sprintf(
					/* translators: %d: number of existing subscription levels. */
					_n( '%d plan already exists.', '%d plans already exist.', count( $existing ), 'paywallproject' ),
					count( $existing )
				)
			);
			$this->next( 3 );
			return;
		}

		// The brand picks which choice is selected first. The publisher can
		// still pick the other one.
		$donation = Brand::WORDING_DONATION === Brand::get( 'publisher_type' );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ppaccess_onboarding_step' ); ?>
			<input type="hidden" name="action" value="ppaccess_onboarding_step">
			<input type="hidden" name="step" value="2">
			<?php
			// The radios are siblings of the two field groups, so the style
			// rule below can show the group that matches with no script.
			// Only the radio is read on save; the other group's values are
			// sent and ignored.
			?>
			<p style="margin-top:0"><strong><?php esc_html_e( 'How do readers pay?', 'paywallproject' ); ?></strong></p>
			<input type="radio" id="ppaccess_setup_subscription" name="setup_type" value="subscription" <?php checked( ! $donation ); ?>>
			<label for="ppaccess_setup_subscription"><?php esc_html_e( 'Subscriptions', 'paywallproject' ); ?></label>
			<br>
			<input type="radio" id="ppaccess_setup_donation" name="setup_type" value="donation" <?php checked( $donation ); ?>>
			<label for="ppaccess_setup_donation"><?php esc_html_e( 'Donations (readers always keep reading)', 'paywallproject' ); ?></label>
			<div class="ppaccess-setup-fields ppaccess-setup-fields--subscription" style="margin-top:1.4em">
				<div class="ppaccess-form-row">
					<label for="level_name"><?php esc_html_e( 'Plan name', 'paywallproject' ); ?></label>
					<div><input id="level_name" name="level_name" type="text" class="regular-text" value="<?php esc_attr_e( 'Digital subscription', 'paywallproject' ); ?>"></div>
				</div>
				<div class="ppaccess-form-row">
					<label for="level_price"><?php esc_html_e( 'Price per month', 'paywallproject' ); ?></label>
					<div><input id="level_price" name="level_price" type="number" step="0.01" min="0" value="8.00"></div>
				</div>
				<p><button class="ppaccess-button" type="submit"><?php esc_html_e( 'Create plan and continue', 'paywallproject' ); ?></button></p>
			</div>
			<div class="ppaccess-setup-fields ppaccess-setup-fields--donation" style="margin-top:1.4em">
				<div class="ppaccess-form-row">
					<label for="donation_free_name"><?php esc_html_e( 'Free level name', 'paywallproject' ); ?></label>
					<div>
						<input id="donation_free_name" name="donation_free_name" type="text" class="regular-text" value="<?php esc_attr_e( 'Free reader', 'paywallproject' ); ?>">
						<p class="description"><?php esc_html_e( 'Readers join this level with an email address. It never expires, and they can always choose to keep reading.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label for="donation_supporter_name"><?php esc_html_e( 'Supporter level name', 'paywallproject' ); ?></label>
					<div><input id="donation_supporter_name" name="donation_supporter_name" type="text" class="regular-text" value="<?php esc_attr_e( 'Supporter', 'paywallproject' ); ?>"></div>
				</div>
				<div class="ppaccess-form-row">
					<label for="donation_suggested"><?php esc_html_e( 'Suggested monthly amount', 'paywallproject' ); ?></label>
					<div><input id="donation_suggested" name="donation_suggested" type="number" step="0.01" min="0" value="<?php echo esc_attr( number_format( DonationSetup::DEFAULT_SUGGESTED, 2, '.', '' ) ); ?>"></div>
				</div>
				<div class="ppaccess-form-row">
					<label for="donation_minimum"><?php esc_html_e( 'Minimum monthly amount', 'paywallproject' ); ?></label>
					<div>
						<input id="donation_minimum" name="donation_minimum" type="number" step="0.01" min="0" value="<?php echo esc_attr( number_format( DonationSetup::DEFAULT_MINIMUM, 2, '.', '' ) ); ?>">
						<p class="description"><?php esc_html_e( 'Supporters choose their own amount each month, in the currency of your site. There is no maximum.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<p class="description" style="max-width:44em"><?php esc_html_e( 'This also turns on the free sign-up box for new readers, lets supporters who stop giving keep reading as free readers, and changes the words readers see to donation words.', 'paywallproject' ); ?></p>
				<p><button class="ppaccess-button" type="submit"><?php esc_html_e( 'Set up donations and continue', 'paywallproject' ); ?></button></p>
			</div>
		</form>
		<style>
			#ppaccess_setup_subscription:checked ~ .ppaccess-setup-fields--donation,
			#ppaccess_setup_donation:checked ~ .ppaccess-setup-fields--subscription { display: none; }
		</style>
		<?php
		$this->skip(
			3,
			__( 'With no plan there is nothing for a reader to buy, and the subscribe page will render empty.', 'paywallproject' ),
			true
		);
	}

	/**
	 * Step 3 — the pages readers need.
	 *
	 * @return void
	 */
	private function render_pages(): void {
		$settings  = $this->container->get( Settings::class );
		$installer = new PageInstaller( $settings );
		$status    = $installer->status();
		$todo      = array_filter( $status, static fn( string $s ): bool => 'linked' !== $s );

		$this->intro(
			__( 'Pages', 'paywallproject' ),
			__( 'Subscribing, signing in and managing an account each need somewhere to live.', 'paywallproject' )
		);

		echo '<table class="widefat striped" style="max-width:44em;margin-bottom:1em"><tbody>';
		foreach ( PageInstaller::pages() as $key => $page ) {
			$state   = $status[ $key ] ?? 'missing';
			$page_id = (int) $settings->get( $key, 0 );

			printf(
				'<tr><td><strong>%1$s</strong><br><span class="description">%2$s</span></td><td style="width:12em;text-align:right">%3$s</td></tr>',
				esc_html( $page['title'] ),
				esc_html( $page['description'] ),
				'linked' === $state
					? sprintf(
						'<a href="%s">%s</a>',
						esc_url( (string) get_edit_post_link( $page_id ) ),
						esc_html__( 'Created', 'paywallproject' )
					)
					: '<span class="description">' . esc_html__( 'Will be created', 'paywallproject' ) . '</span>'
			);
		}
		echo '</tbody></table>';

		if ( empty( $todo ) ) {
			$this->done( __( 'All pages are in place.', 'paywallproject' ) );
			$this->next( 4 );
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ppaccess_onboarding_step' ); ?>
			<input type="hidden" name="action" value="ppaccess_onboarding_step">
			<input type="hidden" name="step" value="3">
			<p>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Create the missing pages', 'paywallproject' ); ?></button>
			</p>
			<p class="description">
				<?php esc_html_e( 'Pages you have already made and linked are left alone. Running this twice will not create duplicates.', 'paywallproject' ); ?>
			</p>
		</form>
		<?php
		$this->skip(
			4,
			__( 'Readers will have nowhere to subscribe, sign in, or manage their account, and links to those pages will not resolve.', 'paywallproject' ),
			true
		);
	}

	/**
	 * Step 4 — how much to give away.
	 *
	 * @return void
	 */
	private function render_access(): void {
		$settings = $this->container->get( Settings::class );
		$current  = (int) $settings->get( 'meter_count', 1 );
		$donation = DonationSetup::applies_to( $settings );

		// See RecommendedSettings::donation_access_for() for why a donation
		// site cannot go below one.
		if ( $donation ) {
			$current = max( 1, $current );
		}

		$this->intro(
			__( 'Access', 'paywallproject' ),
			$donation
				? __( 'How much a reader sees before being asked to sign up or to give. Nobody is locked out: a signed-in reader can always choose to keep reading.', 'paywallproject' )
				: __( 'How much a reader sees before being asked to subscribe.', 'paywallproject' )
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ppaccess_onboarding_step' ); ?>
			<input type="hidden" name="action" value="ppaccess_onboarding_step">
			<input type="hidden" name="step" value="4">
			<div class="ppaccess-form-row">
				<label for="free_articles"><?php esc_html_e( 'Free articles per month', 'paywallproject' ); ?></label>
				<div>
					<input id="free_articles" name="free_articles" type="number" min="<?php echo $donation ? '1' : '0'; ?>" max="100" value="<?php echo esc_attr( (string) $current ); ?>">
					<p class="description">
						<?php
						if ( $donation ) {
							esc_html_e( 'One is the recommendation: enough for a reader to see what your writing is like before you ask for an email address. After this many articles, a new reader is asked to sign up for free, and a signed-in reader is asked to give, with a link to keep reading. The lowest value is 1, because with 0 a reader would get no link to keep reading.', 'paywallproject' );
						} else {
							esc_html_e( 'One is the recommendation: enough for a reader to see what your writing is like, and not so much that they never need to sign up. Every extra free article is one more they can take without giving you an email address, which slows list growth and delays the upgrade to paid. Set to 0 to require a subscription for everything.', 'paywallproject' );
						}
						?>
					</p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Count by IP as well as cookie', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="ip_metering" value="1" checked>
						<?php esc_html_e( 'Recommended', 'paywallproject' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Without this the free article count lives only in a cookie, and clearing it resets the meter.', 'paywallproject' ); ?>
					</p>
				</div>
			</div>
			<p><button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save and continue', 'paywallproject' ); ?></button></p>
		</form>
		<?php
		$this->skip(
			5,
			__( 'The free article allowance keeps whatever it is set to now, and without IP counting a reader can reset it by clearing a cookie.', 'paywallproject' )
		);
	}

	/**
	 * Step 5 — the recommended checkout.
	 *
	 * @return void
	 */
	private function render_checkout(): void {
		$settings    = $this->container->get( Settings::class );
		$differences = RecommendedSettings::differences( $settings );
		unset( $differences['ip_blocker_enabled'] );

		$this->intro(
			__( 'Checkout', 'paywallproject' ),
			__( 'Readers pay without leaving your site, on a page that is not competing with your header and sidebar.', 'paywallproject' )
		);

		if ( empty( $differences ) ) {
			$this->done( __( 'Checkout is already set up the recommended way.', 'paywallproject' ) );
			$this->next( 6 );
			return;
		}
		?>
		<ul style="margin:0 0 1em 1.2em;list-style:disc">
			<li><?php esc_html_e( 'Payment taken inline, rather than redirecting to Stripe', 'paywallproject' ); ?></li>
			<li><?php esc_html_e( 'Stripe Payment Element, so readers get wallets and local methods, not only card fields', 'paywallproject' ); ?></li>
			<li><?php esc_html_e( 'A step-by-step form on a full-width standalone page', 'paywallproject' ); ?></li>
		</ul>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ppaccess_onboarding_step' ); ?>
			<input type="hidden" name="action" value="ppaccess_onboarding_step">
			<input type="hidden" name="step" value="5">
			<p><button class="ppaccess-button" type="submit"><?php esc_html_e( 'Use the recommended checkout', 'paywallproject' ); ?></button></p>
			<p class="description"><?php esc_html_e( 'All of it is changeable afterwards under Checkout.', 'paywallproject' ); ?></p>
		</form>
		<?php
		$this->skip(
			6,
			__( 'Readers will be sent to Stripe to pay instead of staying on your site, which converts less well.', 'paywallproject' )
		);
	}

	/**
	 * Step 6 — captcha, then done.
	 *
	 * @return void
	 */
	private function render_captcha(): void {
		$settings = $this->container->get( Settings::class );
		$provider = (string) $settings->get( 'captcha_provider', 'none' );

		$donation = DonationSetup::applies_to( $settings );

		$this->intro(
			__( 'Signup protection', 'paywallproject' ),
			$donation
				? __( 'Free sign-up is the part of a reader site that attracts bots. A captcha on the sign-up form is the cheapest thing that stops them.', 'paywallproject' )
				: __( 'Free registration is the part of a paywall that attracts bots. A captcha on the signup form is the cheapest thing that stops them.', 'paywallproject' )
		);

		if (
			'none' !== $provider
			&& '' !== (string) $settings->get( 'captcha_site_key', '' )
			&& '' !== (string) $settings->get( 'captcha_secret_key', '' )
		) {
			$this->done( __( 'Captcha is configured.', 'paywallproject' ) );
			$this->finish();
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ppaccess_onboarding_step' ); ?>
			<input type="hidden" name="action" value="ppaccess_onboarding_step">
			<input type="hidden" name="step" value="6">
			<div class="ppaccess-form-row">
				<label for="captcha_provider"><?php esc_html_e( 'Provider', 'paywallproject' ); ?></label>
				<div>
					<select id="captcha_provider" name="captcha_provider">
						<option value="none"><?php esc_html_e( 'None for now', 'paywallproject' ); ?></option>
						<option value="turnstile"><?php esc_html_e( 'Cloudflare Turnstile', 'paywallproject' ); ?></option>
						<option value="recaptcha_v3"><?php esc_html_e( 'Google reCAPTCHA v3', 'paywallproject' ); ?></option>
						<option value="recaptcha_v2"><?php esc_html_e( 'Google reCAPTCHA v2', 'paywallproject' ); ?></option>
					</select>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="captcha_site_key"><?php esc_html_e( 'Site key', 'paywallproject' ); ?></label>
				<div><input id="captcha_site_key" name="captcha_site_key" type="text" class="regular-text"></div>
			</div>
			<div class="ppaccess-form-row">
				<label for="captcha_secret_key"><?php esc_html_e( 'Secret key', 'paywallproject' ); ?></label>
				<div>
					<input id="captcha_secret_key" name="captcha_secret_key" type="password" class="regular-text">
					<p class="description">
						<?php esc_html_e( 'Both come from your own Turnstile or reCAPTCHA account. Leaving the provider as None skips this — the setting is only doing anything once real keys are in place.', 'paywallproject' ); ?>
					</p>
				</div>
			</div>
			<p><button class="ppaccess-button" type="submit"><?php esc_html_e( 'Finish setup', 'paywallproject' ); ?></button></p>
		</form>
		<p class="description" style="margin-top:1.6em;padding-top:1.1em;border-top:1px solid #dcdcde">
			<?php
			if ( $donation ) {
				esc_html_e( 'Leaving the provider as None finishes setup without a captcha. Free sign-up is the part bots find first, so this is worth coming back to.', 'paywallproject' );
			} else {
				esc_html_e( 'Leaving the provider as None finishes setup without a captcha. Free registration is the part of a paywall bots find first, so this is worth coming back to.', 'paywallproject' );
			}
			?>
		</p>
		<?php
	}

	/**
	 * @param string $heading Step heading.
	 * @param string $blurb   One-line explanation.
	 * @return void
	 */
	private function intro( string $heading, string $blurb ): void {
		printf(
			'<h2 style="margin-top:0">%s</h2><p class="description" style="margin-bottom:1.4em;max-width:44em">%s</p>',
			esc_html( $heading ),
			esc_html( $blurb )
		);
	}

	/**
	 * A step that needs nothing doing.
	 *
	 * @param string $message What is already true.
	 * @return void
	 */
	private function done( string $message ): void {
		printf(
			'<p><span class="ppaccess-badge ppaccess-badge--success">%s</span> %s</p>',
			esc_html__( 'Done', 'paywallproject' ),
			esc_html( $message )
		);
	}

	/**
	 * @param int    $step  Step to go to.
	 * @param string $label Link text.
	 * @return void
	 */
	private function next( int $step, string $label = '' ): void {
		printf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . $this->slug . '&step=' . $step ) ),
			esc_html( '' !== $label ? $label : __( 'Continue', 'paywallproject' ) )
		);
	}

	/**
	 * A skip link that says what skipping costs.
	 *
	 * Every step is skippable — a wizard that traps someone on a step they
	 * cannot complete right now gets abandoned entirely, and then none of it
	 * gets done. But a skip with no stated consequence is how a site ends up
	 * live with no subscribe page and nobody knowing why nothing sells, so the
	 * cost is spelled out rather than implied.
	 *
	 * Anything skipped is listed again afterwards by the setup notice, so this
	 * is a "not now" rather than a decision nobody revisits.
	 *
	 * @param int    $step        Step to go to.
	 * @param string $consequence What not doing this means, in plain terms.
	 * @param bool   $blocking    Whether it stops the site selling at all.
	 * @return void
	 */
	private function skip( int $step, string $consequence, bool $blocking = false ): void {
		printf(
			'<p style="margin-top:1.6em;padding-top:1.1em;border-top:1px solid #dcdcde">
				<a href="%1$s">%2$s</a>
				<span class="description" style="margin-left:.5em">%3$s<strong>%4$s</strong> %5$s</span>
			</p>',
			esc_url( admin_url( 'admin.php?page=' . $this->slug . '&step=' . $step ) ),
			esc_html__( 'Skip this step', 'paywallproject' ),
			$blocking ? '<strong>' . esc_html__( 'Note:', 'paywallproject' ) . '</strong> ' : '',
			esc_html( $consequence ),
			esc_html__( 'You can come back to it — anything left undone is listed on your PaywallProject screens.', 'paywallproject' )
		);
	}

	/**
	 * @return void
	 */
	private function finish(): void {
		printf(
			'<p><a class="ppaccess-button" href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=ppaccess' ) ),
			esc_html__( 'Go to the dashboard', 'paywallproject' )
		);
	}

	/**
	 * Format a fee without trailing zeroes.
	 *
	 * @param float $percent Fee percentage.
	 * @return string
	 */
	private function format_rate( float $percent ): string {
		return rtrim( rtrim( number_format( $percent, 3, '.', '' ), '0' ), '.' );
	}
}
