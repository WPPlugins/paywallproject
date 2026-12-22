<?php
/**
 * Settings page (sub-tabs: General / Pages / Stripe / Captcha / Slack / Webhooks / Emails / AI Shield / Advanced).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\AiShield\AiBots;
use PaywallProjectAccess\AiShield\AiShield;
use PaywallProjectAccess\Database\DatabasePruner;
use PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway;
use PaywallProjectAccess\Gateways\GatewayResolver;
use PaywallProjectAccess\Gateways\Stripe\ConnectService;
use PaywallProjectAccess\Gateways\Stripe\PlatformConnection;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Insights\AnalyticsEventTypes;
use PaywallProjectAccess\Integrations\Mailchimp\MailchimpClient;
use PaywallProjectAccess\Integrations\NewsletterGlue\NgEspClient;
use PaywallProjectAccess\Rss\SubscriberFeed;
use PaywallProjectAccess\Subscriptions\AbandonedCheckouts;
use PaywallProjectAccess\Subscriptions\CheckoutLeads;
use PaywallProjectAccess\Subscriptions\CouponRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Admin settings page (General, Pages, Stripe, Captcha, Slack, Webhooks, Emails, AI Shield, Advanced).
 *
 * @package PaywallProjectAccess\Admin\Pages
 */
final class SettingsPage extends BasePage {

	/**
	 * Menu slug for this page.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-settings';

	/**
	 * Page title shown in the admin menu.
	 *
	 * @var string
	 */
	protected string $title = 'Settings';

	/**
	 * Introductory description shown at the top of the page.
	 *
	 * @var string
	 */
	protected string $intro = 'General preferences, Stripe keys, captcha, and other plugin-wide configuration.';

	private const TABS = array(
		'general'             => 'General',
		'pages'               => 'Pages',
		'stripe'              => 'Stripe',
		'authorizenet'        => 'Authorize.net',
		'woocommerce'         => 'WooCommerce',
		'captcha'             => 'Captcha',
		'slack'               => 'Slack',
		'newsletter'          => 'Newsletter Glue',
		'mailchimp'           => 'Mailchimp',
		'givebutter'          => 'Givebutter',
		'lgl'                 => 'Little Green Light',
		'e-edition'           => 'E-edition',
		'minilytics'          => 'Minilytics',
		'webhooks'            => 'Webhooks',
		'gifts'               => 'Gift subscriptions',
		'abandoned-checkout'  => 'Abandoned checkout',
		'emails'              => 'Email defaults',
		'registration-fields' => 'Registration fields',
		'ai-shield'           => 'AI Shield',
		'advanced'            => 'Advanced',
		'ai-mcp'              => 'AI and MCP',
	);

	private const STANDALONE_TABS = array( 'registration-fields', 'ai-mcp' );

	/** Tabs that lay out their own cards inside the settings form. */
	private const CARD_TABS = array( 'abandoned-checkout' );

	/**
	 * Render the main content area for the settings page.
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		$settings = $this->container->get( Settings::class );
		$tabs     = self::TABS;
		if ( ! GatewayResolver::is_authorizenet_enabled( $settings ) ) {
			unset( $tabs['authorizenet'] );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'general';
		// phpcs:enable
		if ( ! array_key_exists( $tab, $tabs ) ) {
			$tab = 'general';
		}

		echo '<div class="ppaccess-pill-tabs">';
		foreach ( $tabs as $key => $label ) {
			$url   = add_query_arg(
				array(
					'page' => $this->slug,
					'tab'  => $key,
				),
				admin_url( 'admin.php' )
			);
			$class = $key === $tab ? 'is-active' : '';
			printf( '<a class="%1$s" href="%2$s">%3$s</a>', esc_attr( $class ), esc_url( $url ), esc_html( \PaywallProjectAccess\Admin\AdminPageText::translate( $label ) ) );
		}
		echo '</div>';

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );

		if ( in_array( $tab, self::STANDALONE_TABS, true ) ) {
			$this->render_tab( $tab, $settings );
			return;
		}
		?>
		<?php // autocomplete=off asks the browser not to refill this form from its own cache; the pageshow reset below is what actually guarantees it. ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="<?php echo in_array( $tab, self::CARD_TABS, true ) ? 'ppaccess-card-form' : 'ppaccess-card'; ?>" autocomplete="off">
			<?php wp_nonce_field( 'ppaccess_save_settings' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_settings">
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
			<?php $this->render_tab( $tab, $settings ); ?>
			<p>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save changes', 'paywallproject' ); ?></button>
			</p>
		</form>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		/* Warn before leaving a tab with unsaved edits.
		 *
		 * Nothing here auto-saves, but a browser restores form state on a soft
		 * reload, so an unsaved change looks convincingly saved: tick a box,
		 * press Cmd-R, and it comes back ticked from the browser rather than
		 * from the database. The mistake is only visible on a hard reload or
		 * after switching tabs — by which point the edit is gone. Tab links are
		 * ordinary navigations, so beforeunload catches those too. */
		(function () {
			var form = document.querySelector('form input[name="action"][value="ppaccess_save_settings"]');
			form = form ? form.form : null;
			if (!form) { return; }

			/* Put the server's values back after the browser has had its turn.
			 *
			 * On a reload a browser restores what was typed, which on a settings
			 * screen is worse than unhelpful: an unsaved tick reappears looking
			 * saved, and a change that was saved can be overwritten on screen by
			 * the stale value it replaced. Every control here is server-rendered,
			 * so defaultChecked / defaultValue is the stored truth.
			 *
			 * pageshow runs after restoration — including the back/forward cache,
			 * where a plain load handler never fires at all. */
			function resetToStored() {
				form.querySelectorAll('input, select, textarea').forEach(function (el) {
					if (el.type === 'checkbox' || el.type === 'radio') {
						el.checked = el.defaultChecked;
					} else if (el.tagName === 'SELECT') {
						Array.prototype.forEach.call(el.options, function (opt) {
							opt.selected = opt.defaultSelected;
						});
					} else if (el.type !== 'hidden' && el.type !== 'file') {
						el.value = el.defaultValue;
					}
				});
				// Anything keyed off a control's state (the All-events greying,
				// say) has to be recomputed against the values just restored.
				form.dispatchEvent(new Event('ppaccess:reset', { bubbles: false }));
			}
			window.addEventListener('pageshow', resetToStored);

			var dirty = false;

			form.addEventListener('change', function () { dirty = true; });
			form.addEventListener('input', function () { dirty = true; });
			// Any submit is a save — including the test-webhook buttons, which
			// post this same form and so persist the tab on their way past.
			form.addEventListener('submit', function () { dirty = false; });

			window.addEventListener('beforeunload', function (event) {
				if (!dirty) { return; }
				event.preventDefault();
				// Browsers show their own wording; returnValue is still needed
				// for the older ones that gate the prompt on it being set.
				event.returnValue = '';
				return '';
			});
		})();
		PPACCESS_JS
		);
		?>
		<?php
	}

	/**
	 * Dispatch rendering to the appropriate tab method.
	 *
	 * @param string   $tab      Active tab slug.
	 * @param Settings $settings Site settings instance.
	 */
	private function render_tab( string $tab, Settings $settings ): void {
		switch ( $tab ) {
			case 'general':
				$this->render_general( $settings );
				break;
			case 'pages':
				$this->render_pages( $settings );
				break;
			case 'stripe':
				$this->render_stripe( $settings );
				break;
			case 'authorizenet':
				$this->render_authorizenet( $settings );
				break;
			case 'woocommerce':
				$this->render_woocommerce( $settings );
				break;
			case 'captcha':
				$this->render_captcha( $settings );
				break;
			case 'slack':
				$this->render_slack( $settings );
				break;
			case 'newsletter':
				$this->render_newsletter_glue( $settings );
				break;
			case 'mailchimp':
				$this->render_mailchimp( $settings );
				break;
			case 'minilytics':
				$this->render_minilytics( $settings );
				break;
			case 'givebutter':
				( new CrmSettingsPanel( $this->container ) )->render_givebutter( $settings );
				break;
			case 'lgl':
				( new CrmSettingsPanel( $this->container ) )->render_lgl( $settings );
				break;
			case 'e-edition':
				( new EEditionSettingsPanel( $this->container ) )->render( $settings );
				break;
			case 'webhooks':
				$this->render_webhooks( $settings );
				break;
			case 'gifts':
				$this->render_gifts( $settings );
				break;
			case 'abandoned-checkout':
				$this->render_abandoned_checkout( $settings );
				break;
			case 'emails':
				$this->render_emails( $settings );
				break;
			case 'registration-fields':
				$this->render_registration_fields();
				break;
			case 'ai-shield':
				$this->render_ai_shield( $settings );
				break;
			case 'ai-mcp':
				( new McpSettingsPanel( $this->container ) )->render();
				break;
			default:
				$this->render_advanced( $settings );
		}
	}

	/**
	 * Counts and the newest leads: readers who typed their email at checkout
	 * and left before an account was made.
	 *
	 * @return void
	 */
	private function render_lead_overview(): void {
		/** @var CheckoutLeads $leads */
		$leads    = $this->container->get( CheckoutLeads::class );
		$overview = $leads->overview();
		$counts   = $overview['counts'];
		?>
		<div class="ppaccess-ac-field" data-ppaccess-ac-leads>
			<strong><?php esc_html_e( 'Readers who left before paying', 'paywallproject' ); ?></strong>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: leads kept, 2: still waiting for a reminder, 3: sent at least one reminder. */
						__( '%1$d kept now: %2$d still due a reminder, %3$d reminded.', 'paywallproject' ),
						$counts['total'],
						$counts['open'],
						$counts['reminded']
					)
				);
				?>
			</p>
			<?php if ( array() !== $overview['recent'] ) : ?>
				<ul class="ppaccess-ac-leads">
					<?php foreach ( $overview['recent'] as $lead ) : ?>
						<li>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: email, 2: date, 3: reminders sent. */
									__( '%1$s, %2$s, %3$d sent', 'paywallproject' ),
									(string) $lead['email'],
									mysql2date( (string) get_option( 'date_format' ), get_date_from_gmt( (string) $lead['updated_at'] ) ),
									(int) $lead['reminders_sent']
								)
							);
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the Abandoned checkout tab: reminders to readers who start
	 * checkout and leave.
	 *
	 * Several cards rather than one form card: the switch, the reminder
	 * timeline, the compliance check and the test send are separate concerns,
	 * and the switch dims the rest while it is off.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_abandoned_checkout( Settings $settings ): void {
		/** @var AbandonedCheckouts $recovery */
		$recovery  = $this->container->get( AbandonedCheckouts::class );
		$coupons   = $this->container->get( CouponRepository::class );
		$own       = trim( (string) $settings->get( 'abandoned_checkout_postal_address', '' ) );
		$effective = $recovery->postal_address();
		$fallback  = $recovery->postal_address_fallback();
		$enabled   = $recovery->enabled();
		$count     = $recovery->reminder_count();
		$user      = wp_get_current_user();
		$delays    = array(
			1 => array( 1, 2, 3, 4, 6, 12, 24, 48, 72 ),
			2 => array( 4, 6, 12, 24, 48, 72, 96, 120, 168 ),
		);
		$steps     = array(
			1 => array(
				'delay_key' => 'abandoned_checkout_first_delay_hours',
				'delay'     => (int) $settings->get( 'abandoned_checkout_first_delay_hours', 1 ),
			),
			2 => array(
				'delay_key' => 'abandoned_checkout_second_delay_hours',
				'delay'     => (int) $settings->get( 'abandoned_checkout_second_delay_hours', 24 ),
			),
		);
		$active    = $coupons->all();
		?>
		<div class="ppaccess-ac" data-ppaccess-ac data-enabled="<?php echo $enabled ? '1' : '0'; ?>">
			<section class="ppaccess-card ppaccess-ac-switch">
				<div>
					<h2 class="ppaccess-ac-title"><?php esc_html_e( 'Abandoned checkout reminders', 'paywallproject' ); ?></h2>
					<p class="ppaccess-ac-lede"><?php esc_html_e( 'Email readers who start checkout and leave without paying, with a link back to it. That includes readers who only typed their email and left before paying: their email is kept as a lead, with no account made.', 'paywallproject' ); ?></p>
				</div>
				<label class="ppaccess-switch">
					<input type="checkbox" role="switch" id="abandoned_checkout_enabled" name="abandoned_checkout_enabled" value="1" data-ppaccess-ac-enabled <?php checked( $enabled ); ?>>
					<span class="ppaccess-switch__track" aria-hidden="true"></span>
					<span class="ppaccess-switch__label" data-on="<?php esc_attr_e( 'On', 'paywallproject' ); ?>" data-off="<?php esc_attr_e( 'Off', 'paywallproject' ); ?>"><?php echo $enabled ? esc_html__( 'On', 'paywallproject' ) : esc_html__( 'Off', 'paywallproject' ); ?></span>
					<span class="screen-reader-text"><?php esc_html_e( 'Send abandoned checkout reminders', 'paywallproject' ); ?></span>
				</label>
			</section>

			<div class="ppaccess-ac-body" data-ppaccess-ac-body>
				<p class="ppaccess-ac-off-note"><?php esc_html_e( 'Reminders are off. You can still set them up below; nothing is sent until you turn them on and save.', 'paywallproject' ); ?></p>

				<section class="ppaccess-card">
					<h2 class="ppaccess-ac-heading"><?php esc_html_e( 'Reminders', 'paywallproject' ); ?></h2>
					<p class="description ppaccess-ac-intro"><?php esc_html_e( 'Reminders stop as soon as the reader pays, subscribes or unsubscribes. Gifts are not included. Records of unfinished checkouts, and leads, are deleted after 30 days. A link to a reader with an account signs them in; a link to a lead only fills in their email.', 'paywallproject' ); ?></p>
					<input type="hidden" name="abandoned_checkout_reminders" value="<?php echo esc_attr( (string) $count ); ?>" data-ppaccess-ac-count>
					<ol class="ppaccess-timeline">
						<li class="ppaccess-timeline__step is-start">
							<span class="ppaccess-timeline__dot" aria-hidden="true"></span>
							<div class="ppaccess-timeline__main">
								<strong><?php esc_html_e( 'Checkout started', 'paywallproject' ); ?></strong>
								<span class="ppaccess-timeline__note"><?php esc_html_e( 'The reader types their email address, then leaves without paying.', 'paywallproject' ); ?></span>
							</div>
						</li>
						<?php foreach ( $steps as $step => $config ) : ?>
							<?php
							$coupon_key = AbandonedCheckouts::COUPON_SETTINGS[ $step ];
							$coupon_id  = (int) $settings->get( $coupon_key, 0 );
							$options    = $delays[ $step ];
							if ( ! in_array( $config['delay'], $options, true ) ) {
								// A value set over MCP stays selectable rather than being lost on save.
								$options[] = $config['delay'];
								sort( $options );
							}
							?>
							<li class="ppaccess-timeline__step" data-ppaccess-ac-step="<?php echo (int) $step; ?>"<?php echo $step > $count ? ' hidden' : ''; ?>>
								<span class="ppaccess-timeline__dot" aria-hidden="true"><?php echo (int) $step; ?></span>
								<div class="ppaccess-timeline__main">
									<label for="<?php echo esc_attr( $config['delay_key'] ); ?>">
										<?php
										/* translators: %d: reminder number. */
										echo esc_html( sprintf( __( 'Reminder %d after', 'paywallproject' ), $step ) );
										?>
									</label>
									<select id="<?php echo esc_attr( $config['delay_key'] ); ?>" name="<?php echo esc_attr( $config['delay_key'] ); ?>" data-ppaccess-ac-delay="<?php echo (int) $step; ?>">
										<?php foreach ( $options as $hours ) : ?>
											<option value="<?php echo (int) $hours; ?>" <?php selected( $config['delay'], $hours ); ?>><?php echo esc_html( self::hours_label( $hours ) ); ?></option>
										<?php endforeach; ?>
									</select>
									<a class="ppaccess-timeline__link" href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-emails&template=' . AbandonedCheckouts::TEMPLATES[ $step ] ) ); ?>"><?php esc_html_e( 'Edit email', 'paywallproject' ); ?></a>
								</div>
								<div class="ppaccess-timeline__coupon">
									<label for="<?php echo esc_attr( $coupon_key ); ?>"><?php esc_html_e( 'Coupon', 'paywallproject' ); ?></label>
									<select id="<?php echo esc_attr( $coupon_key ); ?>" name="<?php echo esc_attr( $coupon_key ); ?>" data-ppaccess-ac-coupon="<?php echo (int) $step; ?>">
										<option value="0" <?php selected( $coupon_id, 0 ); ?>><?php esc_html_e( 'No coupon', 'paywallproject' ); ?></option>
										<?php foreach ( $this->reminder_coupon_options( $active, $coupon_id ) as $coupon ) : ?>
											<option value="<?php echo (int) $coupon['id']; ?>" <?php selected( $coupon_id, (int) $coupon['id'] ); ?>><?php echo esc_html( $coupon['label'] ); ?></option>
										<?php endforeach; ?>
									</select>
								</div>
								<?php if ( 2 === $step ) : ?>
									<button type="button" class="button-link ppaccess-timeline__remove" data-ppaccess-ac-remove><?php esc_html_e( 'Remove', 'paywallproject' ); ?></button>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
					<button type="button" class="ppaccess-button ppaccess-button--secondary ppaccess-timeline__add" data-ppaccess-ac-add<?php echo $count >= 2 ? ' hidden' : ''; ?>>+ <?php esc_html_e( 'Add second reminder', 'paywallproject' ); ?></button>
					<?php if ( array() === $active ) : ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: link to the Coupons screen. */
								esc_html__( 'You have no active coupons to offer. %s', 'paywallproject' ),
								'<a href="' . esc_url( admin_url( 'admin.php?page=ppaccess-coupons' ) ) . '">' . esc_html__( 'Create one on the Coupons screen.', 'paywallproject' ) . '</a>'
							);
							?>
						</p>
					<?php endif; ?>
					<div class="ppaccess-ac-help">
						<p><strong><?php esc_html_e( 'Timing.', 'paywallproject' ); ?></strong> <?php esc_html_e( 'Recommended: 1 hour, then 24 hours. Most checkouts that come back come back within hours, while the story that brought the reader is still fresh. A day later reaches readers at the same time of day they were reading, which suits a daily news habit. E-commerce studies (Omnisend, Klaviyo) find the same pattern.', 'paywallproject' ); ?></p>
						<p><strong><?php esc_html_e( 'Coupons.', 'paywallproject' ); ?></strong> <?php esc_html_e( 'Optional, and none by default. Research favours keeping an offer for the later reminder, so the first one simply reminds and readers don’t learn to leave checkout to get a discount. You can put a coupon on either reminder, both, or neither. The link in the email fills the coupon in at checkout. A coupon that has expired, is used up or doesn’t apply to the reader’s plan is left out.', 'paywallproject' ); ?></p>
					</div>
				</section>

				<section class="ppaccess-card" data-ppaccess-ac-compliance>
					<div class="ppaccess-ac-card-head">
						<h2 class="ppaccess-ac-heading"><?php esc_html_e( 'Compliance', 'paywallproject' ); ?></h2>
						<span class="ppaccess-ac-status is-ready" data-ppaccess-ac-ready<?php echo '' === $effective ? ' hidden' : ''; ?>><?php esc_html_e( 'Ready', 'paywallproject' ); ?></span>
						<span class="ppaccess-ac-status is-missing" data-ppaccess-ac-missing<?php echo '' !== $effective ? ' hidden' : ''; ?>><?php esc_html_e( 'Add an address to start sending', 'paywallproject' ); ?></span>
					</div>
					<p class="description ppaccess-ac-intro"><?php esc_html_e( 'Reminders are marketing email. Anti-spam laws (CAN-SPAM in the US, CASL in Canada) require a postal address and a way to unsubscribe in each one, so no reminder is sent without an address.', 'paywallproject' ); ?></p>
					<div class="ppaccess-ac-field">
						<label for="abandoned_checkout_postal_address"><?php esc_html_e( 'Postal address', 'paywallproject' ); ?></label>
						<textarea id="abandoned_checkout_postal_address" name="abandoned_checkout_postal_address" rows="3" class="large-text" data-ppaccess-ac-address data-fallback="<?php echo esc_attr( $fallback ); ?>"><?php echo esc_textarea( $own ); ?></textarea>
						<p class="description">
							<?php
							if ( '' !== $fallback ) {
								/* translators: %s: the WooCommerce store address. */
								echo esc_html( sprintf( __( 'Leave empty to use your WooCommerce store address: %s', 'paywallproject' ), $fallback ) );
							} else {
								esc_html_e( 'Shown at the foot of every reminder.', 'paywallproject' );
							}
							?>
						</p>
					</div>
					<div class="ppaccess-ac-field">
						<label><input type="checkbox" id="abandoned_checkout_show_notice" name="abandoned_checkout_show_notice" value="1" <?php checked( (int) $settings->get( 'abandoned_checkout_show_notice', 0 ), 1 ); ?>> <?php esc_html_e( 'Show a privacy notice on the checkout form', 'paywallproject' ); ?></label>
						<p class="description"><?php esc_html_e( 'Tells readers, by the email field, that an unfinished checkout keeps their email and may bring reminders, with a link to your privacy policy. Sites that need a visible notice (for example under GDPR) can turn it on. Otherwise, describe the reminders in your privacy policy.', 'paywallproject' ); ?></p>
					</div>
					<div class="ppaccess-ac-field">
						<label><input type="checkbox" id="abandoned_checkout_require_consent" name="abandoned_checkout_require_consent" value="1" <?php checked( (int) $settings->get( 'abandoned_checkout_require_consent', 0 ), 1 ); ?>> <?php esc_html_e( 'Require consent for readers without an account', 'paywallproject' ); ?></label>
						<p class="description"><?php esc_html_e( 'Shows an unticked “Email me a reminder if I don’t finish” checkbox under the email field. A reader who hasn’t signed in is only kept, and reminded, if they tick it. Readers with an account are reminded as before.', 'paywallproject' ); ?></p>
					</div>
					<?php $this->render_lead_overview(); ?>
					<ul class="ppaccess-ac-checks">
						<li><?php esc_html_e( 'Every reminder has a one-click unsubscribe link, and List-Unsubscribe headers for mail apps that offer their own button.', 'paywallproject' ); ?></li>
						<li><?php esc_html_e( 'A reader who unsubscribes gets no more reminders, from any later checkout either.', 'paywallproject' ); ?></li>
						<li><?php esc_html_e( 'If an edited email leaves out the unsubscribe link or the address, they are added at the bottom.', 'paywallproject' ); ?></li>
					</ul>
				</section>

				<section class="ppaccess-card">
					<h2 class="ppaccess-ac-heading"><?php esc_html_e( 'Try it', 'paywallproject' ); ?></h2>
					<div class="ppaccess-ac-test">
						<button type="submit" class="ppaccess-button ppaccess-button--secondary" name="send_test_reminder" value="1"><?php esc_html_e( 'Send me a test reminder', 'paywallproject' ); ?></button>
						<p class="description">
							<?php
							printf(
								/* translators: %s: the signed-in user's email address. */
								esc_html__( 'Saves this tab, then emails each reminder that is set up to %s, with sample details and the coupon chosen for it. No reader is emailed.', 'paywallproject' ),
								'<strong>' . esc_html( (string) $user->user_email ) . '</strong>'
							);
							?>
						</p>
					</div>
				</section>
			</div>
		</div>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		/* Abandoned checkout tab: the switch dims the rest, the second reminder
		 * comes and goes, and the address status follows the textarea. */
		(function () {
			var root = document.querySelector('[data-ppaccess-ac]');
			if (!root) { return; }
			var toggle = root.querySelector('[data-ppaccess-ac-enabled]');
			var label = root.querySelector('.ppaccess-switch__label');
			var count = root.querySelector('[data-ppaccess-ac-count]');
			var second = root.querySelector('[data-ppaccess-ac-step="2"]');
			var add = root.querySelector('[data-ppaccess-ac-add]');
			var remove = root.querySelector('[data-ppaccess-ac-remove]');
			var first = root.querySelector('[data-ppaccess-ac-delay="1"]');
			var later = root.querySelector('[data-ppaccess-ac-delay="2"]');
			var address = root.querySelector('[data-ppaccess-ac-address]');

			function sync() {
				root.setAttribute('data-enabled', toggle.checked ? '1' : '0');
				label.textContent = label.getAttribute(toggle.checked ? 'data-on' : 'data-off');
				var two = count.value === '2';
				second.hidden = !two;
				add.hidden = two;
				// Reminder 2 has to come after reminder 1.
				var min = parseInt(first.value, 10);
				Array.prototype.forEach.call(later.options, function (opt) {
					opt.disabled = parseInt(opt.value, 10) <= min;
				});
				if (later.selectedOptions[0] && later.selectedOptions[0].disabled) {
					var next = Array.prototype.find.call(later.options, function (opt) { return !opt.disabled; });
					if (next) { later.value = next.value; }
				}
				var ready = address.value.trim() !== '' || address.getAttribute('data-fallback') !== '';
				root.querySelector('[data-ppaccess-ac-ready]').hidden = !ready;
				root.querySelector('[data-ppaccess-ac-missing]').hidden = ready;
			}
			function setCount(n) {
				count.value = String(n);
				sync();
				count.form.dispatchEvent(new Event('change', { bubbles: true }));
				(n === 2 ? remove : add).focus();
			}
			add.addEventListener('click', function () { setCount(2); });
			remove.addEventListener('click', function () { setCount(1); });
			root.addEventListener('change', sync);
			address.addEventListener('input', sync);
			count.form.addEventListener('ppaccess:reset', sync);
			sync();
		})();
		PPACCESS_JS
		);
	}

	/**
	 * The coupons a reminder can offer: every active one, plus the one already
	 * chosen if it is no longer active, so saving doesn't silently drop it.
	 *
	 * @param array<int,array<string,mixed>> $active    Active coupons.
	 * @param int                            $chosen_id Coupon chosen for this reminder.
	 * @return list<array{id:int,label:string}>
	 */
	private function reminder_coupon_options( array $active, int $chosen_id ): array {
		$rows = $active;
		if ( $chosen_id > 0 && ! in_array( $chosen_id, array_map( 'intval', array_column( $active, 'id' ) ), true ) ) {
			$chosen = $this->container->get( CouponRepository::class )->find( $chosen_id );
			if ( $chosen ) {
				$chosen['inactive'] = true;
				$rows[]             = $chosen;
			}
		}
		$options = array();
		foreach ( $rows as $coupon ) {
			$value = (float) ( $coupon['value'] ?? 0 );
			$off   = 'percent' === (string) ( $coupon['type'] ?? '' )
				/* translators: %s: percentage. */
				? sprintf( __( '%s%% off', 'paywallproject' ), rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' ) )
				/* translators: %s: amount. */
				: sprintf( __( '%s off', 'paywallproject' ), number_format_i18n( $value, 2 ) );
			$label = (string) $coupon['code'] . ' — ' . $off;
			if ( ! empty( $coupon['inactive'] ) ) {
				$label .= ' ' . __( '(inactive, so left out)', 'paywallproject' );
			}
			$options[] = array(
				'id'    => (int) $coupon['id'],
				'label' => $label,
			);
		}
		return $options;
	}

	/**
	 * "1 hour", "24 hours", "2 days", "7 days".
	 *
	 * @param int $hours Hours.
	 * @return string
	 */
	private static function hours_label( int $hours ): string {
		if ( $hours >= 48 && 0 === $hours % 24 ) {
			$days = intdiv( $hours, 24 );
			/* translators: %d: number of days. */
			return sprintf( _n( '%d day', '%d days', $days, 'paywallproject' ), $days );
		}
		/* translators: %d: number of hours. */
		return sprintf( _n( '%d hour', '%d hours', $hours, 'paywallproject' ), $hours );
	}

	/**
	 * Output a form row wrapper with a label and input slot.
	 *
	 * @param string $id          Input element ID.
	 * @param string $label       Human-readable label text.
	 * @param string $description Optional description text shown beneath the input.
	 */
	private function row( string $id, string $label, string $description = '' ): void {
		echo '<div class="ppaccess-form-row">';
		printf( '<label for="%1$s">%2$s</label>', esc_attr( $id ), esc_html( $label ) );
		echo '<div>';
		echo '__INPUT__';
		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
		echo '</div></div>';
	}

	/**
	 * "Notifications for certain levels": addresses that get the admin
	 * notifications only for readers on the levels ticked next to them, on
	 * top of the addresses above. Saved rows show, plus one empty row to add
	 * another.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_level_recipients( Settings $settings ): void {
		/** @var \PaywallProjectAccess\Subscriptions\LevelRepository $level_repo */
		$level_repo = $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class );
		$levels     = $level_repo->all();
		if ( array() === $levels ) {
			return;
		}
		$rows   = \PaywallProjectAccess\Emails\EmailService::sanitize_level_recipients( $settings->get( 'admin_level_recipients', array() ) );
		$rows[] = array(
			'email'  => '',
			'levels' => array(),
		);
		?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Notifications for certain levels', 'paywallproject' ); ?></label>
			<div>
				<input type="hidden" name="admin_level_recipients" value="">
				<?php foreach ( $rows as $i => $row ) : ?>
					<fieldset class="ppaccess-level-recipient" style="margin-bottom:12px">
						<legend class="screen-reader-text"><?php esc_html_e( 'Recipient', 'paywallproject' ); ?></legend>
						<input type="email" class="regular-text" name="admin_level_recipients[<?php echo (int) $i; ?>][email]" value="<?php echo esc_attr( $row['email'] ); ?>" placeholder="<?php esc_attr_e( 'name@example.com', 'paywallproject' ); ?>" aria-label="<?php esc_attr_e( 'Email address', 'paywallproject' ); ?>">
						<div style="margin-top:4px">
							<?php foreach ( $levels as $level ) : ?>
								<label style="display:inline-block;margin-right:12px"><input type="checkbox" name="admin_level_recipients[<?php echo (int) $i; ?>][levels][]" value="<?php echo (int) $level->id; ?>" <?php checked( in_array( (int) $level->id, $row['levels'], true ) ); ?>> <?php echo esc_html( $level->name ); ?></label>
							<?php endforeach; ?>
						</div>
					</fieldset>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'Each address here gets the admin notifications (payments, new subscribers, cancellations, expirations, gifts and address changes) only for readers on the levels ticked beside it. The addresses above keep getting them for every level. Emails switched off under Emails go to nobody. To remove an address, clear it and save.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the General settings tab (email defaults, currency options).
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_general( Settings $settings ): void {
		$currency = CurrencyFormatter::supported_currency_or_default( $settings->get( 'currency', 'USD' ) );
		$position = CurrencyFormatter::normalize_position( $settings->get( 'currency_position', 'left' ) );
		?>
		<div class="ppaccess-form-row">
			<label for="from_name"><?php esc_html_e( 'From name', 'paywallproject' ); ?></label>
			<div><input id="from_name" name="from_name" type="text" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'from_name' ) ); ?>"></div>
		</div>
		<div class="ppaccess-form-row">
			<label for="from_email"><?php esc_html_e( 'From email', 'paywallproject' ); ?></label>
			<div><input id="from_email" name="from_email" type="email" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'from_email' ) ); ?>"></div>
		</div>
		<div class="ppaccess-form-row">
			<label for="admin_notification_email"><?php esc_html_e( 'Admin notification email(s)', 'paywallproject' ); ?></label>
			<div>
				<input id="admin_notification_email" name="admin_notification_email" type="text" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'admin_notification_email' ) ); ?>">
				<p class="description"><?php esc_html_e( 'Separate multiple addresses with commas. Leave blank to use the site admin email.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php $this->render_level_recipients( $settings ); ?>
		<h2 class="ppaccess-section-heading"><?php esc_html_e( 'Currency options', 'paywallproject' ); ?></h2>
		<div class="ppaccess-form-row">
			<label for="currency"><?php esc_html_e( 'Currency', 'paywallproject' ); ?></label>
			<div>
				<select id="currency" name="currency">
					<?php foreach ( CurrencyFormatter::currencies() as $code => $data ) : ?>
						<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $currency, $code ); ?>><?php echo esc_html( CurrencyFormatter::currency_label( $code ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'Default currency for new levels and fallback checkout displays.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="currency_position"><?php esc_html_e( 'Currency position', 'paywallproject' ); ?></label>
			<div>
				<select id="currency_position" name="currency_position">
					<?php foreach ( CurrencyFormatter::positions() as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $position, $key ); ?>><?php echo esc_html( $this->currency_position_label( $key, $currency ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="thousand_separator"><?php esc_html_e( 'Thousand separator', 'paywallproject' ); ?></label>
			<div><input id="thousand_separator" name="thousand_separator" type="text" maxlength="1" value="<?php echo esc_attr( (string) $settings->get( 'thousand_separator', ',' ) ); ?>" style="width:70px"></div>
		</div>
		<div class="ppaccess-form-row">
			<label for="decimal_separator"><?php esc_html_e( 'Decimal separator', 'paywallproject' ); ?></label>
			<div><input id="decimal_separator" name="decimal_separator" type="text" maxlength="1" value="<?php echo esc_attr( (string) $settings->get( 'decimal_separator', '.' ) ); ?>" style="width:70px"></div>
		</div>
		<div class="ppaccess-form-row">
			<label for="number_decimals"><?php esc_html_e( 'Number of decimals', 'paywallproject' ); ?></label>
			<div><input id="number_decimals" name="number_decimals" type="number" min="0" max="6" step="1" value="<?php echo esc_attr( (string) (int) $settings->get( 'number_decimals', 2 ) ); ?>" style="width:90px"></div>
		</div>
		<?php
	}

	/**
	 * Build a display label for a currency position option including a formatted example.
	 *
	 * @param string $position Currency position key (e.g. 'left', 'right', 'left_space').
	 * @param string $currency ISO currency code used to derive the symbol.
	 * @return string Label with example formatted price.
	 */
	private function currency_position_label( string $position, string $currency ): string {
		$symbol  = CurrencyFormatter::currency_symbol( $currency );
		$number  = '99.99';
		$example = match ( $position ) {
			'right'       => $number . $symbol,
			'left_space'  => $symbol . ' ' . $number,
			'right_space' => $number . ' ' . $symbol,
			default       => $symbol . $number,
		};
		$label = CurrencyFormatter::positions()[ $position ] ?? CurrencyFormatter::positions()['left'];

		return sprintf( '%s (%s)', $label, $example );
	}

	/**
	 * Render the Pages settings tab.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_pages( Settings $settings ): void {
		$pages  = get_posts(
			array(
				'post_type'   => 'page',
				'numberposts' => 100,
				'post_status' => 'publish',
			)
		);
		$labels = array(
			'page_for_subscribe' => array( __( 'Subscribe page', 'paywallproject' ), __( 'Auto-inserts [ppaccess_subscribe] when first selected.', 'paywallproject' ) ),
			'page_for_login'     => array( __( 'Login page', 'paywallproject' ), __( 'Auto-inserts [ppaccess_login] when first selected.', 'paywallproject' ) ),
			'page_for_account'   => array( __( 'Account page', 'paywallproject' ), __( 'Auto-inserts [ppaccess_account] when first selected.', 'paywallproject' ) ),
			'page_for_terms'     => array( __( 'Terms page', 'paywallproject' ), '' ),
		);
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Map plugin destinations to WordPress pages. When you select an empty page, the matching shortcode is appended automatically so visitors see the right form.', 'paywallproject' ); ?></p>
		<?php foreach ( $labels as $key => [ $label, $hint ] ) : ?>
			<div class="ppaccess-form-row">
				<label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
				<div>
					<select id="<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>">
						<option value="0">— <?php esc_html_e( 'None', 'paywallproject' ); ?> —</option>
						<?php foreach ( $pages as $page ) : ?>
							<option value="<?php echo esc_attr( (string) $page->ID ); ?>" <?php selected( (int) $settings->get( $key ), $page->ID ); ?>>
								<?php echo esc_html( $page->post_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<?php if ( '' !== $hint ) : ?>
						<p class="description"><?php echo esc_html( $hint ); ?></p>
					<?php endif; ?>
				</div>
			</div>
		<?php endforeach; ?>
		<div class="ppaccess-form-row">
			<label for="login_redirect"><?php esc_html_e( 'Login redirect URL', 'paywallproject' ); ?></label>
			<div>
				<input id="login_redirect" name="login_redirect" type="url" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'login_redirect' ) ); ?>">
				<p class="description"><?php esc_html_e( 'Optional same-site URL used after successful login.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="registration_redirect"><?php esc_html_e( 'Registration redirect URL', 'paywallproject' ); ?></label>
			<div>
				<input id="registration_redirect" name="registration_redirect" type="url" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'registration_redirect' ) ); ?>">
				<p class="description"><?php esc_html_e( 'Optional same-site fallback used after public registration and free account claims.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a single content-restriction table row.
	 *
	 * @param int                 $index       Row index (used for input names).
	 * @param array<string,mixed> $rule        Rule data array with keys post_type, taxonomy, term, allowed.
	 * @param bool                $is_template Whether to use placeholder index for JS template cloning.
	 */
	public function render_restriction_row( int $index, array $rule, bool $is_template = false ): void {
		$idx       = $is_template ? '__INDEX__' : (string) $index;
		$post_type = isset( $rule['post_type'] ) ? (string) $rule['post_type'] : 'post';
		$taxonomy  = isset( $rule['taxonomy'] ) ? (string) $rule['taxonomy'] : '';
		$term      = isset( $rule['term'] ) ? (int) $rule['term'] : 0;
		$allowed   = array_key_exists( 'allowed', $rule ) ? (int) $rule['allowed'] : 1;
		?>
		<tr data-rules-row>
			<td>
				<select name="content_restrictions[<?php echo esc_attr( $idx ); ?>][post_type]" data-rule-post-type>
					<?php foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $obj ) : ?>
						<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $post_type === $name ); ?>><?php echo esc_html( $obj->labels->singular_name ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
			<td>
				<select name="content_restrictions[<?php echo esc_attr( $idx ); ?>][term]" data-rule-term>
					<option value="0"><?php esc_html_e( 'All', 'paywallproject' ); ?></option>
					<?php
					foreach ( get_object_taxonomies( $post_type, 'objects' ) as $tax_name => $tax_obj ) {
						if ( ! $tax_obj->public ) {
							continue;
						}
						echo '<optgroup label="' . esc_attr( $tax_obj->labels->name ) . '">';
						$terms = get_terms(
							array(
								'taxonomy'   => $tax_name,
								'hide_empty' => false,
								'number'     => 200,
							)
						);
						if ( is_array( $terms ) ) {
							foreach ( $terms as $t ) {
								if ( ! $t instanceof \WP_Term ) {
									continue;
								}
								$is_selected = ( $taxonomy === $tax_name && $term === $t->term_id );
								printf(
									'<option value="%1$d" data-tax="%2$s" %3$s>%4$s</option>',
									(int) $t->term_id,
									esc_attr( $tax_name ),
									$is_selected ? 'selected' : '',
									esc_html( $t->name )
								);
							}
						}
						echo '</optgroup>';
					}
					?>
				</select>
				<input type="hidden" name="content_restrictions[<?php echo esc_attr( $idx ); ?>][taxonomy]" value="<?php echo esc_attr( $taxonomy ); ?>" data-rule-taxonomy>
			</td>
			<td>
				<input type="number" name="content_restrictions[<?php echo esc_attr( $idx ); ?>][allowed]" value="<?php echo esc_attr( (string) $allowed ); ?>" min="0" style="width:80px">
			</td>
			<td>
				<button type="button" class="button-link button-link-delete ppaccess-link-delete" data-rules-remove aria-label="<?php esc_attr_e( 'Remove restriction', 'paywallproject' ); ?>">×</button>
			</td>
		</tr>
		<?php
	}

	/**
	 * A fee rate as a publisher would write it: 2.5, not 2.500, and 3 not 3.0.
	 *
	 * The stored value carries three decimals so the arithmetic is right; a
	 * sentence about what someone pays should not.
	 *
	 * @param float $percent Fee percentage.
	 * @return string
	 */
	private function format_rate( float $percent ): string {
		return rtrim( rtrim( number_format( $percent, 3, '.', '' ), '0' ), '.' );
	}

	/**
	 * The Stripe Connect panel.
	 *
	 * Shown per mode, because a connection is per mode: connecting live says
	 * nothing about test.
	 *
	 * @param string   $mode     Current Stripe mode.
	 * @param Settings $settings Site settings, for keys a site stored before Connect.
	 * @return void
	 */
	private function render_stripe_connection( string $mode, Settings $settings ): void {
		$connection = PlatformConnection::for_mode( $mode );
		$connected  = $connection instanceof PlatformConnection;

		// A site that stored its own keys before Connect keeps charging with
		// them and is not offered Connect: a button in front of it invites a
		// click that changes what it pays. The keys can no longer be viewed or
		// edited here.
		$offer = (bool) apply_filters(
			'ppaccess_offer_stripe_connect',
			$connected || ! ( new StripeGateway( $settings ) )->has_own_secret_key(),
			$mode
		);
		if ( ! $offer ) {
			?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Payments', 'paywallproject' ); ?></label>
				<div>
					<p class="description"><?php esc_html_e( 'This site takes payments with the Stripe API keys saved before Connect with Stripe was available. They keep working.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php
			return;
		}

		// Only asked when there is an offer to make. A connected site already
		// has its authoritative rate stored, and an unconnected site that is not
		// being offered anything has no reason to call the service at all.
		$quoted_rate = $connected
			? $connection->fee_percent
			: ( new ConnectService( new StripeGateway( $settings ) ) )->quoted_fee_percent();

		$action = admin_url( 'admin-post.php' );
		?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'PaywallProject payments', 'paywallproject' ); ?></label>
			<div>
				<?php if ( $connected ) : ?>
					<p>
						<strong><?php esc_html_e( 'Connected', 'paywallproject' ); ?></strong>
						<?php if ( '' !== $connection->display_name ) : ?>
							&mdash; <?php echo esc_html( $connection->display_name ); ?>
						<?php endif; ?>
						<code><?php echo esc_html( $connection->account_id ); ?></code>
					</p>
					<p class="description">
						<?php
						if ( $connection->charges_a_fee() ) {
							printf(
								/* translators: %s: fee percentage, for example 2.5. */
								esc_html__( 'Your payments are handled for you — no API keys to manage, no webhooks to configure, and renewals, cancellations and failed payments keep working on their own. Your customers, your payouts and your Stripe dashboard stay exactly as they are. PaywallProject retains %s%% of each transaction.', 'paywallproject' ),
								esc_html( $this->format_rate( $connection->fee_percent ) )
							);
						} else {
							esc_html_e( 'Your payments are handled for you — no API keys to manage, no webhooks to configure, and renewals, cancellations and failed payments keep working on their own. Your customers, your payouts and your Stripe dashboard stay exactly as they are, at no platform fee.', 'paywallproject' );
						}
						?>
					</p>
					<form method="post" action="<?php echo esc_url( $action ); ?>" style="margin-top:8px">
						<?php wp_nonce_field( 'ppaccess_stripe_disconnect' ); ?>
						<input type="hidden" name="action" value="ppaccess_stripe_disconnect">
						<button type="submit" class="button"><?php esc_html_e( 'Disconnect', 'paywallproject' ); ?></button>
						<span class="description" style="margin-left:8px">
							<?php esc_html_e( 'Payments stop until you connect again.', 'paywallproject' ); ?>
						</span>
					</form>
				<?php elseif ( null === $quoted_rate ) : ?>
					<?php
					// No button without a rate to put on it. The fee is the term
					// the publisher is agreeing to, and one that cannot be stated
					// cannot be agreed to, so an unreachable service withholds the
					// offer rather than asking for a blank cheque.
					?>
					<p class="description">
						<?php esc_html_e( 'Connecting through PaywallProject is unavailable right now, because the platform fee for this site could not be retrieved. Try again shortly.', 'paywallproject' ); ?>
					</p>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( $action ); ?>">
						<?php wp_nonce_field( 'ppaccess_stripe_connect' ); ?>
						<input type="hidden" name="action" value="ppaccess_stripe_connect">
						<button type="submit" name="mode" value="live" class="button button-primary"><?php esc_html_e( 'Connect with Stripe', 'paywallproject' ); ?></button>
						<button type="submit" name="mode" value="test" class="button-link" style="margin-left:12px"><?php esc_html_e( 'Connect a test account instead', 'paywallproject' ); ?></button>
					</form>
					<p class="description">
						<?php
						if ( $quoted_rate > 0.0 ) {
							printf(
								/* translators: %s: fee percentage, for example 2.5. */
								esc_html__( 'Connect the Stripe account you already have, and everything else is handled for you — no API keys to manage, no webhooks to configure, and renewals, cancellations and failed payments keep working on their own. Your customers, your payouts and your Stripe dashboard stay exactly as they are. PaywallProject retains %s%% of each transaction.', 'paywallproject' ),
								esc_html( $this->format_rate( $quoted_rate ) )
							);
						} else {
							esc_html_e( 'Connect the Stripe account you already have, and everything else is handled for you — no API keys to manage, no webhooks to configure, and renewals, cancellations and failed payments keep working on their own. Your customers, your payouts and your Stripe dashboard stay exactly as they are, at no platform fee.', 'paywallproject' );
						}
						?>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Stripe settings tab.
	 *
	 * @param Settings $settings Settings.
	 * @return void
	 */
	private function render_stripe( Settings $settings ): void {
		$active_gateway = GatewayResolver::active_id_from_settings( $settings );
		if ( AuthorizeNetGateway::ID === $active_gateway ) :
			?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Active gateway', 'paywallproject' ); ?></label>
				<div>
					<span class="ppaccess-badge ppaccess-badge--warning"><?php esc_html_e( 'Authorize.net is active', 'paywallproject' ); ?></span>
					<p class="description">
						<?php esc_html_e( 'Checkout currently processes payments through Authorize.net. Switch the active payment gateway under the', 'paywallproject' ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-settings&tab=authorizenet' ) ); ?>"><?php esc_html_e( 'Authorize.net tab', 'paywallproject' ); ?></a>.
					</p>
				</div>
			</div>
			<?php
		endif;
		$mode = (string) $settings->get( 'stripe_mode', 'test' );
		$mode = in_array( $mode, array( 'test', 'live' ), true ) ? $mode : 'test';
		$this->render_stripe_connection( $mode, $settings );

		?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Mode', 'paywallproject' ); ?></label>
			<div>
				<label><input type="radio" name="stripe_mode" value="test" <?php checked( $mode, 'test' ); ?>> <?php esc_html_e( 'Test', 'paywallproject' ); ?></label>
				<label style="margin-left:16px"><input type="radio" name="stripe_mode" value="live" <?php checked( $mode, 'live' ); ?>> <?php esc_html_e( 'Live', 'paywallproject' ); ?></label>
				<p class="description">
					<?php esc_html_e( 'Checkout style, form layout, and page template now live under', 'paywallproject' ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-checkout' ) ); ?>"><?php esc_html_e( 'Checkout', 'paywallproject' ); ?></a>.
				</p>
			</div>
		</div>
		<?php if ( PlatformConnection::for_mode( $mode ) instanceof PlatformConnection ) : ?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Webhook', 'paywallproject' ); ?></label>
			<div>
				<span class="ppaccess-badge ppaccess-badge--success"><?php esc_html_e( 'Handled by PaywallProject', 'paywallproject' ); ?></span>
				<p class="description">
					<?php esc_html_e( 'Stripe sends this account\'s events to PaywallProject, which forwards them here. There is nothing to set up, and no signing secret to enter.', 'paywallproject' ); ?>
				</p>
			</div>
		</div>
		<?php else : ?>
			<?php $ppaccess_webhook_problem = \PaywallProjectAccess\Gateways\Stripe\WebhookEvents::problems()[ $mode ] ?? null; ?>
			<?php if ( is_array( $ppaccess_webhook_problem ) ) : ?>
		<div class="ppaccess-form-row" data-ppaccess-webhook-events-warning>
			<label><?php esc_html_e( 'Webhook events', 'paywallproject' ); ?></label>
			<div>
				<span class="ppaccess-badge ppaccess-badge--warning"><?php esc_html_e( 'Needs a look', 'paywallproject' ); ?></span>
				<p class="description">
					<?php
					echo esc_html(
						'not_found' === ( $ppaccess_webhook_problem['status'] ?? '' )
							? __( 'We could not find this site\'s webhook in your Stripe account to keep it up to date. In Stripe → Developers → Webhooks, make sure an endpoint sends to the address below with these events:', 'paywallproject' )
							: __( 'We could not add these events to this site\'s webhook in your Stripe account. Add them in Stripe → Developers → Webhooks:', 'paywallproject' )
					);
					?>
				</p>
				<p><code><?php echo esc_html( rest_url( 'ppaccess/v1/webhooks/stripe' ) ); ?></code></p>
				<p><code><?php echo esc_html( implode( ', ', array_map( 'strval', (array) ( $ppaccess_webhook_problem['missing'] ?? array() ) ) ) ); ?></code></p>
			</div>
		</div>
			<?php endif; ?>
		<?php endif; ?>
		<?php $stripe_tax_enabled = 1 === (int) $settings->get( 'stripe_tax_enabled' ); ?>
		<div class="ppaccess-form-row">
			<label for="stripe_tax_enabled"><?php esc_html_e( 'Stripe Tax', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="stripe_tax_enabled" name="stripe_tax_enabled" value="1" <?php checked( $stripe_tax_enabled ); ?>> <?php esc_html_e( 'Calculate sales tax on checkout via Stripe Tax.', 'paywallproject' ); ?></label>
				<div id="ppaccess-stripe-tax-code" class="ppaccess-subfield"<?php echo $stripe_tax_enabled ? '' : ' style="display:none"'; ?>>
					<label for="stripe_tax_code" class="ppaccess-subfield-label"><?php esc_html_e( 'Tax code', 'paywallproject' ); ?></label>
					<input type="text" id="stripe_tax_code" name="stripe_tax_code" value="<?php echo esc_attr( (string) $settings->get( 'stripe_tax_code' ) ); ?>" style="width:220px;max-width:100%" placeholder="txcd_10501000">
					<p class="description">
						<?php esc_html_e( 'Tax must be enabled per state under', 'paywallproject' ); ?>
						<a href="https://dashboard.stripe.com/tax/locations" target="_blank" rel="noopener"><?php esc_html_e( 'Stripe Tax → Locations', 'paywallproject' ); ?></a>.
						<?php esc_html_e( 'Find the right tax code at', 'paywallproject' ); ?>
						<a href="https://docs.stripe.com/tax/tax-codes" target="_blank" rel="noopener">docs.stripe.com/tax/tax-codes</a>.
					</p>
					<label for="stripe_tax_code_physical" class="ppaccess-subfield-label" style="margin-top:12px"><?php esc_html_e( 'Tax code for products you mail', 'paywallproject' ); ?></label>
					<input type="text" id="stripe_tax_code_physical" name="stripe_tax_code_physical" value="<?php echo esc_attr( (string) $settings->get( 'stripe_tax_code_physical', 'txcd_99999999' ) ); ?>" style="width:220px;max-width:100%" placeholder="txcd_99999999">
					<label for="stripe_tax_code_contribution" class="ppaccess-subfield-label" style="margin-top:12px"><?php esc_html_e( 'Tax code for contributions', 'paywallproject' ); ?></label>
					<input type="text" id="stripe_tax_code_contribution" name="stripe_tax_code_contribution" value="<?php echo esc_attr( (string) $settings->get( 'stripe_tax_code_contribution', 'txcd_00000000' ) ); ?>" style="width:220px;max-width:100%" placeholder="txcd_00000000">
					<p class="description"><?php esc_html_e( 'Products use these instead of the tax code above, which is for plans. The defaults are Stripe’s codes for general tangible goods and for items that aren’t taxed.', 'paywallproject' ); ?></p>
				</div>
				<?php
				\PaywallProjectAccess\Support\InlineAssets::script(
					<<<'PPACCESS_JS'
				(function () {
					var cb    = document.getElementById('stripe_tax_enabled');
					var field = document.getElementById('ppaccess-stripe-tax-code');
					if (!cb || !field) { return; }
					function sync() { field.style.display = cb.checked ? '' : 'none'; }
					cb.addEventListener('change', sync);
					sync();
				}());
				PPACCESS_JS
				);
				?>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="plan_change_billing"><?php esc_html_e( 'Plan changes', 'paywallproject' ); ?></label>
			<div>
				<select id="plan_change_billing" name="plan_change_billing">
					<option value="prorate" <?php selected( $settings->get( 'plan_change_billing' ), 'prorate' ); ?>><?php esc_html_e( 'Prorate', 'paywallproject' ); ?></option>
					<option value="full_price" <?php selected( $settings->get( 'plan_change_billing' ), 'full_price' ); ?>><?php esc_html_e( 'No proration', 'paywallproject' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Prorate charges or credits the difference today. No proration charges the full new plan price, gives no credit for the old plan, and restarts the billing period today. Applies to reader and staff plan changes. A level can override this under Levels → edit → Plan changes.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Failed payments', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" name="past_due_banner" value="1" <?php checked( (int) $settings->get( 'past_due_banner', 1 ), 1 ); ?>> <?php esc_html_e( 'Show a strip at the top of every page when a reader’s payment fails.', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Only the reader sees it, until their card is updated. Update card opens the card form in My Account; Not now hides it for a day. On a locked article the paywall says it too.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Shipping address', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" name="reader_edit_shipping" value="1" <?php checked( (int) $settings->get( 'reader_edit_shipping', 0 ), 1 ); ?>> <?php esc_html_e( 'Let readers change their shipping address in My Account.', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off: My Account shows the address but readers can’t change it. On: they can change it themselves, it is updated in Stripe, and you get the “Admin: shipping address changed” email with the old and new address.', 'paywallproject' ); ?></p>
				<p style="margin-top:12px"><label><input type="checkbox" name="shipping_note_enabled" value="1" <?php checked( (int) $settings->get( 'shipping_note_enabled', 0 ), 1 ); ?>> <?php esc_html_e( 'When readers can’t change it, show a note under their address.', 'paywallproject' ); ?></label></p>
				<p><input type="text" class="large-text" name="shipping_note_message" value="<?php echo esc_attr( (string) $settings->get( 'shipping_note_message', '' ) ); ?>" placeholder="<?php echo esc_attr( \PaywallProjectAccess\Frontend\AccountShortcode::default_shipping_note() ); ?>" aria-label="<?php esc_attr_e( 'Note', 'paywallproject' ); ?>"></p>
				<p><input type="email" class="regular-text" name="shipping_note_email" value="<?php echo esc_attr( (string) $settings->get( 'shipping_note_email', '' ) ); ?>" placeholder="<?php esc_attr_e( 'Email address for {email}', 'paywallproject' ); ?>" aria-label="<?php esc_attr_e( 'Email address', 'paywallproject' ); ?>"></p>
				<p class="description"><?php esc_html_e( 'Leave the note empty to use the text shown. {email} becomes a link to the address you enter here.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Authorize.net gateway settings.
	 *
	 * @param Settings $settings Site settings instance.
	 * @return void
	 */
	private function render_authorizenet( Settings $settings ): void {
		$active_gateway = GatewayResolver::active_id_from_settings( $settings );
		$mode           = (string) $settings->get( 'authorizenet_mode', 'sandbox' );
		$mode           = 'live' === $mode ? 'live' : 'sandbox';
		$gateway        = new AuthorizeNetGateway( $settings );
		$configured     = $gateway->is_configured();
		$webhook_url    = rest_url( 'ppaccess/v1/webhooks/authorizenet' );
		$mask           = '••••••••';

		$sandbox_login = (string) $settings->get( 'authorizenet_sandbox_login_id', '' );
		$sandbox_tx    = (string) $settings->get( 'authorizenet_sandbox_transaction_key', '' );
		$sandbox_ck    = (string) $settings->get( 'authorizenet_sandbox_client_key', '' );
		$sandbox_sig   = (string) $settings->get( 'authorizenet_sandbox_signature_key', '' );

		$live_login = (string) $settings->get( 'authorizenet_live_login_id', '' );
		$live_tx    = (string) $settings->get( 'authorizenet_live_transaction_key', '' );
		$live_ck    = (string) $settings->get( 'authorizenet_live_client_key', '' );
		$live_sig   = (string) $settings->get( 'authorizenet_live_signature_key', '' );
		?>
		<?php \PaywallProjectAccess\Gateways\AuthorizeNet\UnsupportedLevels::render_notice( $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class )->all(), $settings ); ?>
		<p class="description" style="margin-bottom:16px">
			<?php esc_html_e( 'Accept credit card subscriptions, one-time plans, gifts, and add-ons directly on your site with Authorize.net Accept.js, Customer Information Manager (CIM), and Automated Recurring Billing (ARB). Card numbers are tokenized in the browser and never touch your WordPress server.', 'paywallproject' ); ?>
		</p>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Status', 'paywallproject' ); ?></label>
			<div>
				<span class="ppaccess-badge ppaccess-badge--<?php echo $configured ? 'success' : 'neutral'; ?>">
					<?php
					echo esc_html(
						$configured
							? ( 'sandbox' === $mode ? __( 'Configured (Sandbox)', 'paywallproject' ) : __( 'Configured (Live)', 'paywallproject' ) )
							: __( 'Not configured', 'paywallproject' )
					);
					?>
				</span>
				<?php if ( AuthorizeNetGateway::ID === $active_gateway ) : ?>
					<span class="ppaccess-badge ppaccess-badge--success" style="margin-left:6px"><?php esc_html_e( 'Active gateway', 'paywallproject' ); ?></span>
				<?php endif; ?>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Active payment gateway', 'paywallproject' ); ?></label>
			<div>
				<label><input type="radio" name="payment_gateway" value="stripe" <?php checked( $active_gateway, 'stripe' ); ?>> <?php esc_html_e( 'Stripe', 'paywallproject' ); ?></label>
				<label style="margin-left:16px"><input type="radio" name="payment_gateway" value="authorizenet" <?php checked( $active_gateway, 'authorizenet' ); ?>> <?php esc_html_e( 'Authorize.net', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Choose which gateway handles new checkouts, gift subscriptions, and extras. Existing subscribers stay linked to the gateway they originally signed up with.', 'paywallproject' ); ?></p>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Mode', 'paywallproject' ); ?></label>
			<div>
				<label><input type="radio" name="authorizenet_mode" value="sandbox" <?php checked( $mode, 'sandbox' ); ?>> <?php esc_html_e( 'Sandbox (Test)', 'paywallproject' ); ?></label>
				<label style="margin-left:16px"><input type="radio" name="authorizenet_mode" value="live" <?php checked( $mode, 'live' ); ?>> <?php esc_html_e( 'Live', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Keep Sandbox enabled until you have tested a checkout, renewal webhook, and refund end to end.', 'paywallproject' ); ?></p>
			</div>
		</div>

		<h3 style="margin:24px 0 8px"><?php esc_html_e( 'Sandbox credentials', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-row">
			<label for="authorizenet_sandbox_login_id"><?php esc_html_e( 'Sandbox API Login ID', 'paywallproject' ); ?></label>
			<div>
				<input type="text" id="authorizenet_sandbox_login_id" name="authorizenet_sandbox_login_id" class="regular-text" value="<?php echo esc_attr( $sandbox_login ); ?>" autocomplete="off">
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="authorizenet_sandbox_transaction_key"><?php esc_html_e( 'Sandbox Transaction Key', 'paywallproject' ); ?></label>
			<div>
				<input type="password" id="authorizenet_sandbox_transaction_key" name="authorizenet_sandbox_transaction_key" class="regular-text" value="<?php echo '' !== $sandbox_tx ? esc_attr( $mask ) : ''; ?>" autocomplete="new-password">
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="authorizenet_sandbox_client_key"><?php esc_html_e( 'Sandbox Public Client Key', 'paywallproject' ); ?></label>
			<div>
				<input type="text" id="authorizenet_sandbox_client_key" name="authorizenet_sandbox_client_key" class="large-text" value="<?php echo esc_attr( $sandbox_ck ); ?>" autocomplete="off">
				<p class="description"><?php esc_html_e( 'Used by Accept.js in the browser to tokenize card details. Find it in Authorize.net → Account → Settings → Manage Public Client Key.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="authorizenet_sandbox_signature_key"><?php esc_html_e( 'Sandbox Signature Key', 'paywallproject' ); ?></label>
			<div>
				<input type="password" id="authorizenet_sandbox_signature_key" name="authorizenet_sandbox_signature_key" class="large-text" value="<?php echo '' !== $sandbox_sig ? esc_attr( $mask ) : ''; ?>" autocomplete="new-password">
				<p class="description"><?php esc_html_e( 'Used to verify X-ANET-Signature (HMAC-SHA512) on incoming webhooks.', 'paywallproject' ); ?></p>
			</div>
		</div>

		<h3 style="margin:24px 0 8px"><?php esc_html_e( 'Live credentials', 'paywallproject' ); ?></h3>
		<div class="ppaccess-form-row">
			<label for="authorizenet_live_login_id"><?php esc_html_e( 'Live API Login ID', 'paywallproject' ); ?></label>
			<div>
				<input type="text" id="authorizenet_live_login_id" name="authorizenet_live_login_id" class="regular-text" value="<?php echo esc_attr( $live_login ); ?>" autocomplete="off">
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="authorizenet_live_transaction_key"><?php esc_html_e( 'Live Transaction Key', 'paywallproject' ); ?></label>
			<div>
				<input type="password" id="authorizenet_live_transaction_key" name="authorizenet_live_transaction_key" class="regular-text" value="<?php echo '' !== $live_tx ? esc_attr( $mask ) : ''; ?>" autocomplete="new-password">
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="authorizenet_live_client_key"><?php esc_html_e( 'Live Public Client Key', 'paywallproject' ); ?></label>
			<div>
				<input type="text" id="authorizenet_live_client_key" name="authorizenet_live_client_key" class="large-text" value="<?php echo esc_attr( $live_ck ); ?>" autocomplete="off">
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="authorizenet_live_signature_key"><?php esc_html_e( 'Live Signature Key', 'paywallproject' ); ?></label>
			<div>
				<input type="password" id="authorizenet_live_signature_key" name="authorizenet_live_signature_key" class="large-text" value="<?php echo '' !== $live_sig ? esc_attr( $mask ) : ''; ?>" autocomplete="new-password">
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Webhook endpoint', 'paywallproject' ); ?></label>
			<div>
				<p><code><?php echo esc_html( $webhook_url ); ?></code></p>
				<p class="description"><?php esc_html_e( 'Authorize.net posts renewal, suspension, cancellation, and refund events to this URL. Subscribe to payment authcapture/refund/void/fraud and customer subscription events.', 'paywallproject' ); ?></p>
				<p style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap">
					<button class="ppaccess-button ppaccess-button-secondary" type="submit" name="anet_operation" value="test"><?php esc_html_e( 'Save & test connection', 'paywallproject' ); ?></button>
					<button class="ppaccess-button ppaccess-button-secondary" type="submit" name="anet_operation" value="webhook"><?php esc_html_e( 'Save & register webhook in Authorize.net', 'paywallproject' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render WooCommerce integration settings.
	 *
	 * The checkbox remains usable when WooCommerce is absent so an administrator
	 * can enable the integration before activating the dependency. The runtime
	 * bootstrap will fail safely and display the same dependency status.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_woocommerce( Settings $settings ): void {
		$enabled     = 1 === (int) $settings->get( 'woocommerce_enabled', 0 );
		$available   = function_exists( 'wc_get_order' ) && function_exists( 'wc_get_product' );
		$status_text = $available ? __( 'WooCommerce is active and its order APIs are available.', 'paywallproject' ) : __( 'WooCommerce is not active. Enable this option now or activate WooCommerce first; processing will begin automatically once both are available.', 'paywallproject' );
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Use WooCommerce for checkout and let Paywall Project enforce access. Product and variation mappings are configured on each subscription level.', 'paywallproject' ); ?></p>
		<div class="ppaccess-form-row">
			<label for="woocommerce_enabled"><?php esc_html_e( 'Enable WooCommerce payments', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="woocommerce_enabled" name="woocommerce_enabled" value="1" <?php checked( $enabled ); ?>> <?php esc_html_e( 'Grant and maintain Paywall Project access from paid WooCommerce orders.', 'paywallproject' ); ?></label>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Dependency status', 'paywallproject' ); ?></label>
			<div>
				<span class="ppaccess-badge ppaccess-badge--<?php echo $available ? 'success' : 'neutral'; ?>"><?php echo esc_html( $available ? __( 'Available', 'paywallproject' ) : __( 'Not available', 'paywallproject' ) ); ?></span>
				<p class="description"><?php echo esc_html( $status_text ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Product mapping', 'paywallproject' ); ?></label>
			<div><p class="description"><?php esc_html_e( 'Edit a level under Paywall Project → Levels and select the WooCommerce products or variations that grant it. If an order contains multiple mapped items, the first matching item is used because a subscriber has one current level.', 'paywallproject' ); ?></p></div>
		</div>
		<?php
	}

	/**
	 * Render the Newsletter Glue settings tab.
	 *
	 * The list picker only appears once Newsletter Glue is connected with its
	 * own sending engine, because that is where the lists come from. Fetching
	 * them is a round trip to Newsletter Glue's cloud, so it only happens on
	 * this tab.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_newsletter_glue( Settings $settings ): void {
		$enabled = 1 === (int) $settings->get( 'newsletter_glue_enabled', 0 );
		$list_id = (string) $settings->get( 'newsletter_glue_list_id', '' );
		/** @var NgEspClient $client */
		$client    = $this->container->get( NgEspClient::class );
		$available = $client->available();
		$lists     = $available ? $client->lists() : array();
		// Newsletter Glue ESP (Beta) keeps subscribers in WordPress: PaywallProject writes each
		// reader's profile (status, plan, expiry) and Newsletter Glue does the rest, no list needed.
		$profiles = function_exists( 'newsletterglue_esp_has_profiles' ) && \newsletterglue_esp_has_profiles();
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Add your subscribers to a Newsletter Glue list and keep their subscription details up to date there, so you can send to paying readers, lapsed readers, or a single level. Works with Newsletter Glue\'s own sending engine.', 'paywallproject' ); ?></p>
		<div class="ppaccess-form-row">
			<label for="newsletter_glue_enabled"><?php esc_html_e( 'Sync subscribers', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="newsletter_glue_enabled" name="newsletter_glue_enabled" value="1" <?php checked( $enabled ); ?>> <?php esc_html_e( 'Sync subscribers to Newsletter Glue', 'paywallproject' ); ?></label>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Connection', 'paywallproject' ); ?></label>
			<div>
				<span class="ppaccess-badge ppaccess-badge--<?php echo ( $available || $profiles ) ? 'success' : 'neutral'; ?>"><?php echo esc_html( $profiles ? __( 'Connected to Newsletter Glue ESP (Beta)', 'paywallproject' ) : ( $available ? __( 'Connected', 'paywallproject' ) : __( 'Not connected', 'paywallproject' ) ) ); ?></span>
				<?php if ( $profiles ) : ?>
					<p class="description"><?php esc_html_e( 'Each reader\'s status (free, active, payment failed, expired, canceled), plan and expiry date are kept on their Newsletter Glue profile. Newsletter Glue adds paying members to "Paying members only" newsletters and takes them off when they stop paying, and you can filter any send by status. No list or segments to set up.', 'paywallproject' ); ?></p>
				<?php elseif ( ! $available ) : ?>
					<p class="description"><?php esc_html_e( 'Install and activate Newsletter Glue Pro, then connect it to the Newsletter Glue sending engine under Newsletter Glue → Settings → Connections.', 'paywallproject' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php if ( $available && ! $profiles ) : ?>
			<div class="ppaccess-form-row">
				<label for="newsletter_glue_list_id"><?php esc_html_e( 'List', 'paywallproject' ); ?></label>
				<div>
					<select id="newsletter_glue_list_id" name="newsletter_glue_list_id">
						<option value=""><?php esc_html_e( '— Choose a list —', 'paywallproject' ); ?></option>
						<?php foreach ( $lists as $id => $name ) : ?>
							<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $list_id, (string) $id ); ?>><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Saving adds the PP Status, PP Access, PP Level and PP Expires fields to this list, plus two segments: "PaywallProject: has access" and "PaywallProject: no access". Existing fields and segments with those names are left as they are. Leave this empty to offer newsletter preferences on My Account without syncing.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php $this->render_newsletter_glue_account_lists( $settings, $lists ); ?>
		<?php endif; ?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'How it works', 'paywallproject' ); ?></label>
			<div>
				<p class="description"><?php esc_html_e( 'People are added once they become subscribers — after payment for paid levels, after confirming for double opt-in. Changes to their status, level, expiry date, name or email are sent within a minute or so, in the background.', 'paywallproject' ); ?></p>
				<p class="description"><?php esc_html_e( 'PaywallProject never unsubscribes or resubscribes anyone. When a subscription lapses, PP Access changes to "no" and the reader stays on the list, so they can still get your free newsletters. Anyone you remove from the list in Newsletter Glue is not added back.', 'paywallproject' ); ?></p>
				<p class="description"><?php esc_html_e( 'To add the subscribers you already have, use Sync to Newsletter Glue under Paywall Project → Tools.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Mailchimp settings tab.
	 *
	 * Everything below the switch hides while it is off. The audience list
	 * comes from Mailchimp once a key is saved; if it can't be read, the
	 * audience ID can still be typed in.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_mailchimp( Settings $settings ): void {
		$enabled = 1 === (int) $settings->get( 'mailchimp_enabled', 0 );
		$api_key = trim( (string) $settings->get( 'mailchimp_api_key', '' ) );
		$list_id = (string) $settings->get( 'mailchimp_list_id', '' );
		$chosen  = array_map( 'intval', (array) $settings->get( 'mailchimp_levels', array() ) );
		$lists   = null;
		$error   = '';
		if ( '' !== $api_key ) {
			$cache = 'ppaccess_mailchimp_lists_' . md5( $api_key );
			$lists = get_transient( $cache );
			if ( ! is_array( $lists ) ) {
				$lists = ( new MailchimpClient( $api_key ) )->lists();
				if ( is_wp_error( $lists ) ) {
					$error = $lists->get_error_message();
					$lists = null;
				} else {
					set_transient( $cache, $lists, 10 * MINUTE_IN_SECONDS );
				}
			}
		}
		/** @var \PaywallProjectAccess\Subscriptions\LevelRepository $level_repo */
		$level_repo = $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class );
		$levels     = $level_repo->all();
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Add new subscribers to a Mailchimp audience automatically, and keep their level and status up to date there with tags.', 'paywallproject' ); ?></p>
		<div class="ppaccess-form-row">
			<label for="mailchimp_enabled"><?php esc_html_e( 'Enable Mailchimp', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="mailchimp_enabled" name="mailchimp_enabled" value="1" data-ppaccess-toggle="#ppaccess-mailchimp-options" <?php checked( $enabled ); ?>> <?php esc_html_e( 'Sync subscribers to Mailchimp', 'paywallproject' ); ?></label>
			</div>
		</div>
		<div id="ppaccess-mailchimp-options" <?php echo $enabled ? '' : 'style="display:none"'; ?>>
			<div class="ppaccess-form-row">
				<label for="mailchimp_api_key"><?php esc_html_e( 'API key', 'paywallproject' ); ?></label>
				<div>
					<input id="mailchimp_api_key" name="mailchimp_api_key" type="password" class="regular-text" autocomplete="new-password" spellcheck="false" value="<?php echo esc_attr( $api_key ); ?>" placeholder="0123456789abcdef0123456789abcdef-us21">
					<p class="description"><?php esc_html_e( 'In Mailchimp, go to your profile → Extras → API keys and create a key.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Connection', 'paywallproject' ); ?></label>
				<div>
					<?php if ( '' === $api_key ) : ?>
						<span class="ppaccess-badge ppaccess-badge--neutral"><?php esc_html_e( 'Not connected', 'paywallproject' ); ?></span>
						<p class="description"><?php esc_html_e( 'Save your API key to choose an audience.', 'paywallproject' ); ?></p>
					<?php elseif ( null === $lists ) : ?>
						<span class="ppaccess-badge ppaccess-badge--neutral"><?php esc_html_e( 'Not connected', 'paywallproject' ); ?></span>
						<p class="description">
							<?php
							/* translators: %s: error message from Mailchimp. */
							echo esc_html( sprintf( __( 'Mailchimp didn’t accept the connection: %s', 'paywallproject' ), $error ) );
							?>
						</p>
					<?php else : ?>
						<span class="ppaccess-badge ppaccess-badge--success"><?php esc_html_e( 'Connected', 'paywallproject' ); ?></span>
					<?php endif; ?>
				</div>
			</div>
			<?php if ( '' !== $api_key ) : ?>
				<div class="ppaccess-form-row">
					<label for="mailchimp_list_id"><?php esc_html_e( 'Audience', 'paywallproject' ); ?></label>
					<div>
						<?php if ( is_array( $lists ) ) : ?>
							<select id="mailchimp_list_id" name="mailchimp_list_id">
								<option value=""><?php esc_html_e( '— Choose an audience —', 'paywallproject' ); ?></option>
								<?php foreach ( $lists as $id => $name ) : ?>
									<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $list_id, (string) $id ); ?>><?php echo esc_html( $name ); ?></option>
								<?php endforeach; ?>
							</select>
						<?php else : ?>
							<input id="mailchimp_list_id" name="mailchimp_list_id" type="text" class="regular-text" value="<?php echo esc_attr( $list_id ); ?>">
							<p class="description"><?php esc_html_e( 'The audience ID, from Audience → Settings → Audience name and defaults in Mailchimp.', 'paywallproject' ); ?></p>
						<?php endif; ?>
					</div>
				</div>
			<?php else : ?>
				<input type="hidden" name="mailchimp_list_id" value="<?php echo esc_attr( $list_id ); ?>">
			<?php endif; ?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Levels', 'paywallproject' ); ?></label>
				<div>
					<?php foreach ( $levels as $level ) : ?>
						<label style="display:block"><input type="checkbox" name="mailchimp_levels[]" value="<?php echo (int) $level->id; ?>" <?php checked( in_array( (int) $level->id, $chosen, true ) ); ?>> <?php echo esc_html( $level->name ); ?></label>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Add subscribers on these levels only. Leave all unticked to add every subscriber, free and paid.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="mailchimp_double_optin"><?php esc_html_e( 'Double opt-in', 'paywallproject' ); ?></label>
				<div>
					<label><input type="checkbox" id="mailchimp_double_optin" name="mailchimp_double_optin" value="1" <?php checked( (int) $settings->get( 'mailchimp_double_optin', 0 ), 1 ); ?>> <?php esc_html_e( 'Ask new contacts to confirm by email before they are subscribed', 'paywallproject' ); ?></label>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="mailchimp_tags"><?php esc_html_e( 'Tags', 'paywallproject' ); ?></label>
				<div>
					<label><input type="checkbox" id="mailchimp_tags" name="mailchimp_tags" value="1" <?php checked( (int) $settings->get( 'mailchimp_tags', 1 ), 1 ); ?>> <?php esc_html_e( 'Tag contacts with their level and status', 'paywallproject' ); ?></label>
					<p class="description"><?php esc_html_e( 'Each contact gets their level\'s name as a tag, plus one of: Paid subscriber, Free subscriber, Payment failed or Lapsed subscriber. Tags change when the subscription does, so you can send to a level or to lapsed readers.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'How it works', 'paywallproject' ); ?></label>
				<div>
					<p class="description"><?php esc_html_e( 'People are added once they become subscribers — after payment for paid levels. Their name, email, level and status are sent in the background, within a minute or so of a change.', 'paywallproject' ); ?></p>
					<p class="description"><?php esc_html_e( 'PaywallProject never unsubscribes or resubscribes anyone. When a subscription lapses, only the tags change, and anyone who unsubscribed in Mailchimp stays unsubscribed.', 'paywallproject' ); ?></p>
					<p class="description"><?php esc_html_e( 'To add the subscribers you already have, use Sync to Mailchimp under PaywallProject → Tools.', 'paywallproject' ); ?></p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Minilytics settings tab.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_minilytics( Settings $settings ): void {
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Send your payments to Minilytics, the self-hosted analytics app, so you can see which articles, campaigns and referrers bring in paying readers.', 'paywallproject' ); ?></p>
		<div class="ppaccess-form-row">
			<label for="minilytics_enabled"><?php esc_html_e( 'Enable Minilytics', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="minilytics_enabled" name="minilytics_enabled" value="1" <?php checked( (int) $settings->get( 'minilytics_enabled', 0 ), 1 ); ?>> <?php esc_html_e( 'Send payments and refunds to Minilytics', 'paywallproject' ); ?></label>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="minilytics_url"><?php esc_html_e( 'Minilytics address', 'paywallproject' ); ?></label>
			<div>
				<input id="minilytics_url" name="minilytics_url" type="url" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'minilytics_url', '' ) ); ?>" placeholder="https://stats.example.com">
				<p class="description"><?php esc_html_e( 'Where your Minilytics dashboard runs.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="minilytics_site_id"><?php esc_html_e( 'Website ID', 'paywallproject' ); ?></label>
			<div>
				<input id="minilytics_site_id" name="minilytics_site_id" type="text" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'minilytics_site_id', '' ) ); ?>">
				<p class="description"><?php esc_html_e( 'The data-website-id in the tracking script Minilytics shows for this site.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="minilytics_api_key"><?php esc_html_e( 'API key', 'paywallproject' ); ?></label>
			<div>
				<input id="minilytics_api_key" name="minilytics_api_key" type="text" class="regular-text" autocomplete="off" value="<?php echo esc_attr( (string) $settings->get( 'minilytics_api_key', '' ) ); ?>" placeholder="ml_...">
				<p class="description"><?php esc_html_e( 'Found in Minilytics under the site\'s Settings, "Other payment providers / server-side API".', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="minilytics_add_script"><?php esc_html_e( 'Tracking script', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="minilytics_add_script" name="minilytics_add_script" value="1" <?php checked( (int) $settings->get( 'minilytics_add_script', 1 ), 1 ); ?>> <?php esc_html_e( 'Add the Minilytics tracking script to every page', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Untick this if your theme or another plugin already adds it, so visits are not counted twice.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'How it works', 'paywallproject' ); ?></label>
			<div>
				<p class="description"><?php esc_html_e( 'Every paid checkout, renewal and gift purchase is sent to Minilytics in the background, with the reader\'s email address and name, and credited to the visit that brought them in. Refunds are sent too and taken off your revenue. Imported Leaky Paywall payments are not sent.', 'paywallproject' ); ?></p>
				<p class="description"><?php esc_html_e( 'The script also tells Minilytics the email address and name of logged-in readers, so you can see who a visitor is.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the "show on My Account" picker for the Newsletter Glue tab.
	 *
	 * Topics inside each list are not chosen here: they are the segments a
	 * Newsletter Glue admin has already marked as manageable by subscribers,
	 * so there is one place that decides which topics readers can control.
	 *
	 * @param Settings             $settings Site settings instance.
	 * @param array<string,string> $lists    Newsletter Glue lists, ID => name.
	 */
	private function render_newsletter_glue_account_lists( Settings $settings, array $lists ): void {
		$offered      = array_map( 'strval', (array) $settings->get( 'newsletter_glue_account_lists', array() ) );
		$descriptions = (array) $settings->get( 'newsletter_glue_account_descriptions', array() );
		?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'My Account preferences', 'paywallproject' ); ?></label>
			<div>
				<?php if ( array() === $lists ) : ?>
					<p class="description"><?php esc_html_e( 'No lists found in Newsletter Glue yet.', 'paywallproject' ); ?></p>
				<?php endif; ?>
				<?php foreach ( $lists as $id => $name ) : ?>
					<?php $id = (string) $id; ?>
					<div style="padding:8px 0;border-bottom:1px solid #f3f4f6">
						<label><input type="checkbox" name="newsletter_glue_account_lists[]" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $offered, true ) ); ?>> <strong><?php echo esc_html( $name ); ?></strong></label>
						<div style="margin:6px 0 0 24px">
							<input type="text" class="regular-text" name="newsletter_glue_account_descriptions[<?php echo esc_attr( $id ); ?>]" value="<?php echo esc_attr( (string) ( $descriptions[ $id ] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Optional description, e.g. "Our best stories, every Friday"', 'paywallproject' ); ?>">
						</div>
					</div>
				<?php endforeach; ?>
				<p class="description" style="margin-top:8px"><?php esc_html_e( 'Ticked lists appear in a Newsletters card on My Account, where logged-in readers can subscribe and unsubscribe. Segments you have made manageable by subscribers in Newsletter Glue show as topics under their list.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Captcha settings tab.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_captcha( Settings $settings ): void {
		?>
		<div class="ppaccess-form-row">
			<label for="captcha_provider"><?php esc_html_e( 'Provider', 'paywallproject' ); ?></label>
			<div>
				<select id="captcha_provider" name="captcha_provider">
					<option value="none" <?php selected( $settings->get( 'captcha_provider' ), 'none' ); ?>><?php esc_html_e( 'None', 'paywallproject' ); ?></option>
					<option value="recaptcha_v2" <?php selected( $settings->get( 'captcha_provider' ), 'recaptcha_v2' ); ?>>reCAPTCHA v2</option>
					<option value="recaptcha_v3" <?php selected( $settings->get( 'captcha_provider' ), 'recaptcha_v3' ); ?>>reCAPTCHA v3</option>
					<option value="turnstile" <?php selected( $settings->get( 'captcha_provider' ), 'turnstile' ); ?>>Cloudflare Turnstile</option>
				</select>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label for="captcha_site_key"><?php esc_html_e( 'Site key', 'paywallproject' ); ?></label>
			<div><input id="captcha_site_key" name="captcha_site_key" type="text" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'captcha_site_key' ) ); ?>"></div>
		</div>
		<div class="ppaccess-form-row">
			<label for="captcha_secret_key"><?php esc_html_e( 'Secret key', 'paywallproject' ); ?></label>
			<div><input id="captcha_secret_key" name="captcha_secret_key" type="password" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'captcha_secret_key' ) ); ?>"></div>
		</div>
		<div class="ppaccess-form-row">
			<label for="captcha_score_threshold"><?php esc_html_e( 'reCAPTCHA v3 threshold', 'paywallproject' ); ?></label>
			<div>
				<input id="captcha_score_threshold" name="captcha_score_threshold" type="number" min="0" max="1" step="0.1" value="<?php echo esc_attr( (string) $settings->get( 'captcha_score_threshold', 0.4 ) ); ?>">
				<p class="description"><?php esc_html_e( 'Only applies to reCAPTCHA v3. Scores below this value fail verification.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Slack integration settings tab.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_slack( Settings $settings ): void {
		?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Enable Slack notifications', 'paywallproject' ); ?></label>
			<div><label><input type="checkbox" name="slack_enabled" value="1" <?php checked( (int) $settings->get( 'slack_enabled' ), 1 ); ?>> <?php esc_html_e( 'Post key events to a Slack channel.', 'paywallproject' ); ?></label></div>
		</div>
		<div class="ppaccess-form-row">
			<label for="slack_webhook_url"><?php esc_html_e( 'Incoming webhook URL', 'paywallproject' ); ?></label>
			<div><input id="slack_webhook_url" name="slack_webhook_url" type="url" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'slack_webhook_url' ) ); ?>"></div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Events to send', 'paywallproject' ); ?></label>
			<div>
				<?php
				$selected = (array) $settings->get( 'slack_events', array() );
				foreach ( array(
					'subscriber_created'    => 'New subscribers',
					'subscription_canceled' => 'Cancellations',
					'payment_failed'        => 'Payment failures',
				) as $k => $label ) {
					printf(
						'<label style="display:block"><input type="checkbox" name="slack_events[]" value="%1$s" %2$s> %3$s</label>',
						esc_attr( $k ),
						in_array( $k, $selected, true ) ? 'checked' : '',
						esc_html( $label )
					);
				}
				?>
				<input type="hidden" name="slack_events[]" value="">
			</div>
		</div>
		<?php
	}

	/**
	 * Render one webhook's event picker: a checkbox per event that can actually
	 * fire, each with a line saying when, plus "All events".
	 *
	 * This replaced a free-text "comma-separated, * for all" box. Nothing there
	 * told an admin which names were valid, so a typo silently produced a
	 * webhook that matched nothing and simply never fired.
	 *
	 * Anything stored that is not in the catalogue is kept and shown as a
	 * checked custom entry — a hand-written or filter-added event must survive
	 * an unrelated save on this tab.
	 *
	 * @param int              $index    Webhook index in the settings array.
	 * @param array<int,mixed> $selected Currently stored event names.
	 * @return void
	 */
	private function render_webhook_events_field( int $index, array $selected ): void {
		$selected  = array_map( 'strval', $selected );
		$catalogue = AnalyticsEventTypes::webhook_catalogue();
		$all       = in_array( '*', $selected, true );
		$custom    = array_values( array_diff( $selected, array_keys( $catalogue ), array( '*' ) ) );
		$name      = 'webhooks[' . $index . '][events][]';
		?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Events', 'paywallproject' ); ?></label>
			<div>
				<label style="display:flex;align-items:flex-start;gap:8px;padding:8px 0;border-bottom:1px solid #e5e7eb">
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="*" <?php checked( $all ); ?> data-webhook-all>
					<span>
						<strong><?php esc_html_e( 'All events', 'paywallproject' ); ?></strong>
						<code style="font-size:11px;margin-left:4px">*</code>
						<span style="display:block;font-size:12px;color:#6b7280;margin-top:2px"><?php esc_html_e( 'Includes any event added in a future release.', 'paywallproject' ); ?></span>
					</span>
				</label>

				<div data-webhook-specific style="<?php echo $all ? 'opacity:.45' : ''; ?>">
					<?php foreach ( $catalogue as $event => $meta ) : ?>
						<label style="display:flex;align-items:flex-start;gap:8px;padding:8px 0;border-bottom:1px solid #f3f4f6">
							<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $event ); ?>" <?php checked( in_array( $event, $selected, true ) ); ?> <?php disabled( $all ); ?>>
							<span>
								<strong><?php echo esc_html( $meta['label'] ); ?></strong>
								<code style="font-size:11px;margin-left:4px"><?php echo esc_html( $event ); ?></code>
								<span style="display:block;font-size:12px;color:#6b7280;margin-top:2px"><?php echo esc_html( $meta['description'] ); ?></span>
							</span>
						</label>
					<?php endforeach; ?>
				</div>

				<?php foreach ( $custom as $event ) : ?>
					<label style="display:flex;align-items:center;gap:8px;padding:8px 0;border-bottom:1px solid #f3f4f6">
						<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $event ); ?>" checked>
						<span>
							<code style="font-size:11px"><?php echo esc_html( $event ); ?></code>
							<span style="font-size:12px;color:#92400e;margin-left:6px"><?php esc_html_e( 'custom — not a built-in event', 'paywallproject' ); ?></span>
						</span>
					</label>
				<?php endforeach; ?>

				<p class="description" style="margin-top:8px"><?php esc_html_e( 'Select nothing to receive every event, same as "All events".', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render one webhook's "send a test to this endpoint" control.
	 *
	 * Previously there was a single control at the top of the tab that fired at
	 * every webhook subscribed to the chosen event. With more than one endpoint
	 * that cannot answer the question anyone actually has — "is *this* one
	 * working?" — and a webhook being added had to be saved and the page
	 * revisited before it could be tested at all.
	 *
	 * Saving is unavoidable: the send happens server-side from stored settings,
	 * so the row has to exist first. The button says so rather than saving
	 * silently, and because it submits the whole tab, a brand-new webhook can be
	 * entered and tested in one click.
	 *
	 * @param int $index Webhook index in the form.
	 * @return void
	 */
	private function render_webhook_test_row( int $index ): void {
		?>
		<div class="ppaccess-form-row">
			<label for="ppaccess_test_event_<?php echo (int) $index; ?>"><?php esc_html_e( 'Send a test', 'paywallproject' ); ?></label>
			<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
				<select id="ppaccess_test_event_<?php echo (int) $index; ?>" name="webhooks[<?php echo (int) $index; ?>][test_event]">
					<?php foreach ( AnalyticsEventTypes::webhook_catalogue() as $event => $meta ) : ?>
						<option value="<?php echo esc_attr( $event ); ?>"><?php echo esc_html( $meta['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<button class="button button-secondary" type="submit" name="send_test_webhook" value="<?php echo (int) $index; ?>">
					<?php esc_html_e( 'Save and send test', 'paywallproject' ); ?>
				</button>
				<p class="description" style="flex-basis:100%;margin:4px 0 0">
					<?php esc_html_e( 'Saves the tab, then sends a sample payload to this endpoint only — regardless of which events it is subscribed to, so you can check it works before deciding what it should listen to.', 'paywallproject' ); ?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Webhooks settings tab.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_webhooks( Settings $settings ): void {
		$webhooks = (array) $settings->get( 'webhooks', array() );
		?>
		<p class="description"><?php esc_html_e( 'Outgoing webhooks fire on subscriber events. Useful for Zapier, Make, Pabbly, or your own integrations. Each one has its own "send a test" button below.', 'paywallproject' ); ?></p>
		<div id="ppaccess-webhooks-list">
			<?php foreach ( $webhooks as $i => $hook ) : ?>
				<div class="ppaccess-card" style="margin-bottom:8px" data-webhook-row>
					<div class="ppaccess-form-row">
						<label><?php esc_html_e( 'URL', 'paywallproject' ); ?></label>
						<div><input name="webhooks[<?php echo (int) $i; ?>][url]" type="url" class="regular-text" value="<?php echo esc_attr( (string) ( $hook['url'] ?? '' ) ); ?>"></div>
					</div>
					<?php $this->render_webhook_events_field( (int) $i, (array) ( $hook['events'] ?? array() ) ); ?>
					<div class="ppaccess-form-row">
						<label><?php esc_html_e( 'Signing secret', 'paywallproject' ); ?></label>
						<div><input name="webhooks[<?php echo (int) $i; ?>][secret]" type="text" class="regular-text" value="<?php echo esc_attr( (string) ( $hook['secret'] ?? '' ) ); ?>"></div>
					</div>
					<?php $this->render_webhook_test_row( (int) $i ); ?>
					<div class="ppaccess-form-row">
						<label></label>
						<div>
							<button type="button" class="button button-link-delete" data-webhook-remove><?php esc_html_e( 'Remove webhook', 'paywallproject' ); ?></button>
							<p class="description" data-webhook-removed-note hidden><?php esc_html_e( 'Marked for removal — click Save changes to confirm.', 'paywallproject' ); ?></p>
						</div>
					</div>
				</div>
			<?php endforeach; ?>
			<div class="ppaccess-card">
				<h3><?php esc_html_e( 'Add a new webhook', 'paywallproject' ); ?></h3>
				<?php $next = count( $webhooks ); ?>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'URL', 'paywallproject' ); ?></label>
					<div><input name="webhooks[<?php echo (int) $next; ?>][url]" type="url" class="regular-text"></div>
				</div>
				<?php $this->render_webhook_events_field( (int) $next, array( '*' ) ); ?>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Signing secret', 'paywallproject' ); ?></label>
					<div><input name="webhooks[<?php echo (int) $next; ?>][secret]" type="text" class="regular-text"></div>
				</div>
				<?php $this->render_webhook_test_row( (int) $next ); ?>
			</div>
		</div>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		/* Removing a webhook disables its inputs so they aren't submitted; the
		 * save handler rebuilds the list from what it receives, so the row is
		 * dropped on save. Disabling rather than deleting the node keeps the
		 * action reversible until the admin commits it. */
		(function () {
			var list = document.getElementById('ppaccess-webhooks-list');
			if (!list) { return; }
			list.addEventListener('click', function (event) {
				var btn = event.target.closest('[data-webhook-remove]');
				if (!btn) { return; }
				event.preventDefault();
				var row = btn.closest('[data-webhook-row]');
				if (!row) { return; }
				var note = row.querySelector('[data-webhook-removed-note]');
				var undo = row.getAttribute('data-webhook-removing') === '1';

				row.querySelectorAll('input').forEach(function (input) { input.disabled = !undo; });
				row.style.opacity = undo ? '' : '.5';
				row.setAttribute('data-webhook-removing', undo ? '0' : '1');
				btn.textContent = undo
					? __PPACCESS_REMOVE_WEBHOOK__
					: __PPACCESS_UNDO_REMOVE__;
				if (note) { note.hidden = undo; }
			});
		})();

		/* "All events" supersedes the individual picks, so grey them out and
		 * stop them submitting while it is on — a stored list of ["*", "x"] is
		 * just a confusing way to write ["*"]. Re-enabling on untick restores
		 * whatever was ticked before, since disabling never cleared it. */
		(function () {
			var list = document.getElementById('ppaccess-webhooks-list');
			if (!list) { return; }

			function sync(allBox) {
				var row = allBox.closest('[data-webhook-row]') || allBox.closest('.ppaccess-card');
				if (!row) { return; }
				var group = row.querySelector('[data-webhook-specific]');
				if (!group) { return; }
				group.style.opacity = allBox.checked ? '.45' : '';
				group.querySelectorAll('input[type=checkbox]').forEach(function (box) {
					box.disabled = allBox.checked;
				});
			}

			function syncAll() { list.querySelectorAll('[data-webhook-all]').forEach(sync); }

			syncAll();
			list.addEventListener('change', function (event) {
				if (event.target.matches('[data-webhook-all]')) { sync(event.target); }
			});
			// The settings form restores its stored values on pageshow, after a
			// browser may have refilled it. That moves checkboxes without raising
			// change events, so the greying has to be recomputed against what
			// the reset just put back.
			var settingsForm = list.closest('form');
			if (settingsForm) { settingsForm.addEventListener('ppaccess:reset', syncAll); }
		})();
		PPACCESS_JS,
			array(),
			array(
				'__PPACCESS_REMOVE_WEBHOOK__' => __( 'Remove webhook', 'paywallproject' ),
				'__PPACCESS_UNDO_REMOVE__'    => __( 'Undo remove', 'paywallproject' ),
			)
		);
		?>
		<?php
	}

	/**
	 * Render the Gift Subscriptions settings tab.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_gifts( Settings $settings ): void {
		$pages       = get_posts(
			array(
				'post_type'   => 'page',
				'numberposts' => 100,
				'post_status' => 'publish',
			)
		);
		$page_fields = array(
			'page_for_gift_subscriptions' => array( __( 'Gift purchase page', 'paywallproject' ), __( 'Auto-inserts [ppaccess_gift_subscriptions] when first selected.', 'paywallproject' ) ),
			'page_for_gift_redemptions'   => array( __( 'Gift redemption page', 'paywallproject' ), __( 'Auto-inserts [ppaccess_gift_redemptions] when first selected.', 'paywallproject' ) ),
		);
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Configure the public gift purchase and redemption flow. Gifts are one-time prepaid access periods based on existing paid levels.', 'paywallproject' ); ?></p>
			<?php foreach ( $page_fields as $key => [ $label, $hint ] ) : ?>
				<div class="ppaccess-form-row">
					<label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
					<div>
					<select id="<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>">
						<option value="0">— <?php esc_html_e( 'None', 'paywallproject' ); ?> —</option>
						<?php foreach ( $pages as $page ) : ?>
							<option value="<?php echo esc_attr( (string) $page->ID ); ?>" <?php selected( (int) $settings->get( $key ), $page->ID ); ?>>
								<?php echo esc_html( $page->post_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php echo esc_html( $hint ); ?></p>
					</div>
				</div>
			<?php endforeach; ?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Gift checkout template', 'paywallproject' ); ?></label>
				<div>
						<?php
						$current_template = (string) $settings->get( 'gift_checkout_page_template', 'full_page' );
						if ( ! in_array( $current_template, array( 'default', 'full_page' ), true ) ) {
							$current_template = 'full_page';
						}
						$template_options = array(
							'default'   => array( __( 'Default Template', 'paywallproject' ), __( 'Renders the gift checkout inside the current page content.', 'paywallproject' ) ),
							'full_page' => array( __( 'Full Page Template', 'paywallproject' ), __( 'Uses the two-column checkout and order summary layout.', 'paywallproject' ) ),
						);
						?>
						<?php foreach ( $template_options as $value => [ $label, $description ] ) : ?>
							<label style="display:block<?php echo 'default' === $value ? '' : ';margin-top:8px'; ?>">
								<input type="radio" name="gift_checkout_page_template" value="<?php echo esc_attr( $value ); ?>" <?php checked( $current_template, $value ); ?>>
								<strong><?php echo esc_html( $label ); ?></strong> — <?php echo esc_html( $description ); ?>
							</label>
					<?php endforeach; ?>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Gift message', 'paywallproject' ); ?></label>
				<div>
				<label><input type="checkbox" name="gift_allow_message" value="1" <?php checked( (int) $settings->get( 'gift_allow_message', 1 ), 1 ); ?>> <?php esc_html_e( 'Allow buyers to include a custom recipient message.', 'paywallproject' ); ?></label>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Recipient reminder', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" name="gift_reminder_enabled" value="1" <?php checked( (int) $settings->get( 'gift_reminder_enabled', 1 ), 1 ); ?>> <?php esc_html_e( 'Send one reminder for delivered gifts that remain unredeemed.', 'paywallproject' ); ?></label>
				<p style="margin-top:8px">
					<label for="gift_reminder_days" style="font-weight:400">
						<?php esc_html_e( 'Reminder delay', 'paywallproject' ); ?>
						<input id="gift_reminder_days" name="gift_reminder_days" type="number" min="1" max="90" value="<?php echo esc_attr( (string) (int) $settings->get( 'gift_reminder_days', 7 ) ); ?>" style="width:90px">
						<?php esc_html_e( 'days after delivery', 'paywallproject' ); ?>
					</label>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Email defaults settings tab.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_emails( Settings $settings ): void {
		?>
		<p class="description"><?php esc_html_e( 'Default email-related settings. Per-template content is edited under the Emails tab.', 'paywallproject' ); ?></p>
		<div class="ppaccess-form-row">
			<label for="from_email_2"><?php esc_html_e( 'From email', 'paywallproject' ); ?></label>
			<div><input id="from_email_2" name="from_email" type="email" class="regular-text" value="<?php echo esc_attr( (string) $settings->get( 'from_email' ) ); ?>"></div>
		</div>
		<?php
	}

	/**
	 * List the subscribers granted the RSS feed.
	 */
	private function render_rss_feed_grants(): void {
		$feed = $this->container->get( SubscriberFeed::class );
		if ( ! $feed->selected_only() ) {
			return;
		}
		$user_ids = $feed->granted_user_ids();
		if ( array() === $user_ids ) {
			echo '<p class="description">' . esc_html__( 'No subscribers have the feed yet. Grant it from a subscriber\'s page under Subscribers.', 'paywallproject' ) . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Subscribers with the feed:', 'paywallproject' ) . '</p><ul style="margin-top:4px">';
		foreach ( $user_ids as $user_id ) {
			$user = get_user_by( 'id', $user_id );
			$name = $user ? $user->display_name : '#' . $user_id;
			echo '<li><a href="' . esc_url( $this->subscriber_url( $user_id ) ) . '">' . esc_html( $name ) . '</a></li>';
		}
		echo '</ul>';
	}

	/**
	 * Render the Advanced settings tab (bot bypass, debug logging, log retention).
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_advanced( Settings $settings ): void {
		?>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Search engine access', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" name="bot_bypass_enabled" value="1" <?php checked( (int) $settings->get( 'bot_bypass_enabled' ), 1 ); ?>> <?php esc_html_e( 'Let known search crawlers index restricted articles.', 'paywallproject' ); ?></label><br>
				<label><input type="checkbox" name="bot_bypass_reverse_dns" value="1" <?php checked( (int) $settings->get( 'bot_bypass_reverse_dns' ), 1 ); ?>> <?php esc_html_e( 'Verify crawler identity with reverse DNS.', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'These SEO controls only affect recognized search engine bots. Regular readers still follow the restriction rules.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Debug logging', 'paywallproject' ); ?></label>
			<div><label><input type="checkbox" name="debug_logging" value="1" <?php checked( (int) $settings->get( 'debug_logging' ), 1 ); ?>> <?php esc_html_e( 'Record verbose events in the event log.', 'paywallproject' ); ?></label></div>
		</div>
		<div class="ppaccess-form-row">
			<label for="event_log_retention_days"><?php esc_html_e( 'Event log retention (days)', 'paywallproject' ); ?></label>
			<div><input id="event_log_retention_days" name="event_log_retention_days" type="number" min="1" value="<?php echo esc_attr( (string) $settings->get( 'event_log_retention_days' ) ); ?>"></div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Subscriber RSS feed', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" name="rss_feed_enabled" value="1" <?php checked( (int) $settings->get( 'rss_feed_enabled', 0 ), 1 ); ?>> <?php esc_html_e( 'Let active subscribers add a personal, full-content RSS feed link from My Account.', 'paywallproject' ); ?></label>
				<fieldset style="margin-top:8px">
					<legend class="screen-reader-text"><?php esc_html_e( 'Who gets the feed', 'paywallproject' ); ?></legend>
					<label><input type="radio" name="rss_feed_audience" value="subscribers" <?php checked( (string) $settings->get( 'rss_feed_audience', 'subscribers' ), 'subscribers' ); ?>> <?php esc_html_e( 'All active subscribers', 'paywallproject' ); ?></label><br>
					<label><input type="radio" name="rss_feed_audience" value="selected" <?php checked( (string) $settings->get( 'rss_feed_audience', 'subscribers' ), 'selected' ); ?>> <?php esc_html_e( 'Only subscribers you choose', 'paywallproject' ); ?></label>
				</fieldset>
				<?php $this->render_rss_feed_grants(); ?>
			</div>
		</div>
		<div class="ppaccess-form-row" id="ppaccess-staff-share-setting">
			<label><?php esc_html_e( 'Staff share links', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="staff_share_enabled" name="staff_share_enabled" value="1" <?php checked( (int) $settings->get( 'staff_share_enabled' ), 1 ); ?>> <?php esc_html_e( 'Let editors create free links to paywalled articles.', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default. When on, staff who can edit posts get a “Share free link” box in the post editor and a “Share free link” action in the post list. Anyone with a link can read that one article. Turning this off stops new links. Links already sent keep working until they expire or you revoke them under Gifts → Staff share links.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Stripe reconciliation', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" name="stripe_reconcile_enabled" value="1" <?php checked( (int) $settings->get( 'stripe_reconcile_enabled' ), 1 ); ?>> <?php esc_html_e( 'Show the Stripe reconciliation report on the Tools page.', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default. Covers both Stripe reconcile tools: the payments report (changes nothing) with its expiry-date repair, and the canceled-subscriptions scan with Mark canceled and undo. Enable it while checking or fixing a drift, then switch it back off.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Reading history', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" name="reading_history_enabled" value="1" <?php checked( (int) $settings->get( 'reading_history_enabled' ), 1 ); ?>> <?php esc_html_e( 'Record which articles each subscriber opens.', 'paywallproject' ); ?></label>
				<p class="description">
				<?php
				printf(
					/* translators: %d: number of days reading history is kept. */
					esc_html__( 'Off by default. Kept for %d days, and used to evidence that a subscription was actually used when a payment is disputed. Because this records named people\'s reading, check your privacy policy before enabling it. Entries are included in the personal-data export and erase tools.', 'paywallproject' ),
					(int) DatabasePruner::view_retention_days()
				);
				?>
				</p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Authorize.net payment gateway', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" name="authorizenet_enabled" value="1" <?php checked( (int) $settings->get( 'authorizenet_enabled', 0 ), 1 ); ?>> <?php esc_html_e( 'Enable Authorize.net payment gateway integration.', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default. When off, Authorize.net settings, webhook endpoints, and Accept.js scripts are not loaded. Turn this on to show the Authorize.net settings tab and accept payments with Authorize.net.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the AI Shield settings tab.
	 *
	 * Boxes are ticked for blocked bots, but what is stored is the unticked
	 * ones, so a bot added to AiBots arrives ticked and blocked.
	 *
	 * @param Settings $settings Site settings instance.
	 */
	private function render_ai_shield( Settings $settings ): void {
		/** @var AiShield $shield */
		$shield  = $this->container->get( AiShield::class );
		$allowed = array_map( 'strval', (array) $settings->get( 'ai_shield_allowed_bots', array() ) );
		$file    = $shield->physical_robots_file();
		$problem = $shield->robots_problem();
		$rules   = $shield->robots_rules();
		$waf     = $shield->cloudflare_expressions();
		$groups  = array(
			AiBots::GROUP_TRAINING => array(
				__( 'AI training crawlers', 'paywallproject' ),
				__( 'Collect pages to train AI models. Google-Extended and Applebot-Extended keep your stories out of Gemini and Apple Intelligence; Google and Apple search are unaffected. Nothing here stops Google AI Overviews, which use Google\'s search crawler.', 'paywallproject' ),
			),
			AiBots::GROUP_SEARCH   => array(
				__( 'AI search and assistant fetchers', 'paywallproject' ),
				__( 'Fetch a story when someone asks an AI assistant or AI search engine. Blocking them keeps your stories out of those answers, so those tools will not link readers to them either.', 'paywallproject' ),
			),
		);
		$bots    = AiBots::all();
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Keep AI companies from crawling your stories, while Google, Bing and other search engines keep indexing your site as before. Googlebot, Bingbot, Applebot and DuckDuckBot are never blocked.', 'paywallproject' ); ?></p>
		<div class="ppaccess-form-row">
			<label for="ai_shield_enabled"><?php esc_html_e( 'AI Shield', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="ai_shield_enabled" name="ai_shield_enabled" value="1" <?php checked( (int) $settings->get( 'ai_shield_enabled', 0 ), 1 ); ?>> <?php esc_html_e( 'Tell the AI crawlers ticked below to stay away, in robots.txt.', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'robots.txt only stops crawlers that respect it. The major AI companies say theirs do; for the ones that do not, add the Cloudflare rule further down.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<?php foreach ( $groups as $group => $copy ) : ?>
			<div class="ppaccess-form-row">
				<label><?php echo esc_html( $copy[0] ); ?></label>
				<div>
					<?php foreach ( $bots as $id => $bot ) : ?>
						<?php
						if ( $group !== $bot['group'] ) {
							continue;
						}
						?>
						<label>
							<input type="checkbox" name="ai_shield_blocked_bots[]" value="<?php echo esc_attr( $id ); ?>" <?php checked( ! in_array( $id, $allowed, true ) ); ?>>
							<code><?php echo esc_html( $bot['token'] ); ?></code> — <?php echo esc_html( $bot['operator'] ); ?>
							<?php if ( $bot['robots_only'] ) : ?>
								<span class="description"><?php esc_html_e( '(robots.txt only)', 'paywallproject' ); ?></span>
							<?php endif; ?>
						</label><br>
					<?php endforeach; ?>
					<p class="description"><?php echo esc_html( $copy[1] ); ?></p>
				</div>
			</div>
		<?php endforeach; ?>
		<div class="ppaccess-form-row">
			<label for="ai_shield_rules"><?php esc_html_e( 'robots.txt', 'paywallproject' ); ?></label>
			<div>
				<?php if ( '' !== $file && $shield->enabled() && '' === $problem ) : ?>
					<div class="notice notice-info inline">
						<p>
							<?php
							printf(
								/* translators: %s: path of the robots.txt file on disk. */
								esc_html__( 'This site has a robots.txt file on disk (%s), which web servers send instead of the one WordPress builds. It already keeps out every crawler ticked here, but changes saved here do not reach it: after changing them, copy the rules below to the top of that file.', 'paywallproject' ),
								'<code>' . esc_html( $file ) . '</code>'
							);
							?>
						</p>
					</div>
				<?php elseif ( '' !== $file ) : ?>
					<div class="notice notice-warning inline">
						<p>
							<?php
							printf(
								/* translators: %s: path of the robots.txt file on disk. */
								esc_html__( 'This site has a robots.txt file on disk (%s). Web servers send it instead of the one WordPress builds, so the rules below are not being served. Copy them to the top of that file, or delete the file so WordPress serves its own.', 'paywallproject' ),
								'<code>' . esc_html( $file ) . '</code>'
							);
							?>
						</p>
					</div>
				<?php elseif ( '' !== $problem ) : ?>
					<div class="notice notice-warning inline">
						<p><?php echo esc_html( $problem ); ?></p>
					</div>
				<?php endif; ?>
				<textarea id="ai_shield_rules" class="large-text code" rows="8" readonly><?php echo esc_textarea( '' !== $rules ? $rules : __( '# No crawlers are ticked, so AI Shield adds nothing.', 'paywallproject' ) ); ?></textarea>
				<p class="description">
					<?php esc_html_e( 'What AI Shield adds to the top of robots.txt while it is on, for the crawlers saved above. Your existing rules and sitemap line stay as they are.', 'paywallproject' ); ?>
					<a href="<?php echo esc_url( home_url( '/robots.txt' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View robots.txt', 'paywallproject' ); ?></a>
				</p>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Cloudflare rule', 'paywallproject' ); ?></label>
			<div>
				<p class="description" style="margin-top:0">
					<?php esc_html_e( 'This rule blocks the crawlers ticked above at Cloudflare\'s edge, whether or not they respect robots.txt. It runs before any page cache, so it works with full-page caching, where a cached page never reaches WordPress. It is built from the crawlers saved above, whether or not the AI Shield switch is on.', 'paywallproject' ); ?>
				</p>
				<?php if ( array() === $waf ) : ?>
					<p><em><?php esc_html_e( 'No crawler that sends its name as a user agent is ticked, so there is no rule to add.', 'paywallproject' ); ?></em></p>
				<?php endif; ?>
				<?php if ( count( $waf ) > 1 ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: 1: number of rules, 2: Cloudflare's character limit for one rule. */
							esc_html__( 'Cloudflare allows %2$s characters in one rule, so the crawlers are split across %1$d rules. Create one rule for each.', 'paywallproject' ),
							count( $waf ),
							esc_html( number_format_i18n( AiShield::CLOUDFLARE_EXPRESSION_MAX ) )
						);
						?>
					</p>
				<?php endif; ?>
				<?php foreach ( $waf as $i => $expression ) : ?>
					<?php if ( count( $waf ) > 1 ) : ?>
						<p><strong>
							<?php
							/* translators: 1: rule number, 2: number of rules. */
							printf( esc_html__( 'Rule %1$d of %2$d', 'paywallproject' ), absint( $i + 1 ), count( $waf ) );
							?>
						</strong></p>
					<?php endif; ?>
					<div class="ppaccess-direct-link-cell is-static">
						<textarea
							readonly
							rows="<?php echo esc_attr( (string) min( 12, max( 3, (int) ceil( strlen( $expression ) / 90 ) ) ) ); ?>"
							class="large-text code"
							onfocus="this.select()"
							data-ppaccess-direct-link
							data-ppaccess-waf-rule
						><?php echo esc_textarea( $expression ); ?></textarea>
						<button
							type="button"
							class="button button-small ppaccess-copy-link"
							data-ppaccess-copy-link
							data-copy-label="<?php esc_attr_e( 'Copy rule', 'paywallproject' ); ?>"
							data-copied-label="<?php esc_attr_e( 'Copied', 'paywallproject' ); ?>"
							aria-label="<?php esc_attr_e( 'Copy Cloudflare rule expression', 'paywallproject' ); ?>"
						><?php esc_html_e( 'Copy rule', 'paywallproject' ); ?></button>
					</div>
				<?php endforeach; ?>
				<?php if ( array() !== $waf ) : ?>
					<ol class="description">
						<li><?php esc_html_e( 'In the Cloudflare dashboard, open your site and go to Security → WAF → Custom rules (Security → Security rules in the newer dashboard).', 'paywallproject' ); ?></li>
						<li><?php esc_html_e( 'Choose Create rule and give it a name, such as "Block AI crawlers".', 'paywallproject' ); ?></li>
						<li><?php esc_html_e( 'Choose Edit expression and paste the rule.', 'paywallproject' ); ?></li>
						<li><?php esc_html_e( 'Under "Then take action", choose Block, then Deploy.', 'paywallproject' ); ?></li>
					</ol>
					<p class="description"><?php esc_html_e( 'If your host runs Cloudflare for you, send them the rule instead. Google-Extended and Applebot-Extended are left out: no crawler sends them as a user agent, so a rule naming them could only block Googlebot and Applebot. Save this tab after changing the ticked crawlers, then update the rule in Cloudflare.', 'paywallproject' ); ?></p>
				<?php endif; ?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'Never set Cloudflare\'s AI "Training" control (Security → Settings) to "Block". Cloudflare counts Googlebot and Bingbot as training crawlers too, so it blocks search engines as well. "Disallow AI Training" is safe.', 'paywallproject' ); ?></p>
				</div>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Bots that hide who they are', 'paywallproject' ); ?></label>
			<div>
				<p class="description">
					<?php esc_html_e( 'robots.txt and the Cloudflare rule only stop crawlers that identify themselves. A free registration wall asks readers for an email address after the opening of each story, and bots do not create accounts.', 'paywallproject' ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-paywall' ) ); ?>"><?php esc_html_e( 'Set up free registration on the Paywall page', 'paywallproject' ); ?></a>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Registration Fields standalone tab (add/list custom checkout fields).
	 */
	private function render_registration_fields(): void {
		$fields = (array) get_option( 'ppaccess_registration_fields', array() );
		?>
		<div class="ppaccess-card">
			<h3><?php esc_html_e( 'Custom registration fields', 'paywallproject' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'ppaccess_save_custom_field' ); ?>
				<input type="hidden" name="action" value="ppaccess_save_custom_field">
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Label', 'paywallproject' ); ?></label>
					<div><input name="label" type="text" class="regular-text" required></div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Meta key', 'paywallproject' ); ?></label>
					<div><input name="meta_key" type="text" class="regular-text" required></div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Field type', 'paywallproject' ); ?></label>
					<div>
						<select name="type">
							<?php foreach ( array( 'text', 'textarea', 'select', 'checkbox', 'radio' ) as $t ) : ?>
								<option value="<?php echo esc_attr( $t ); ?>"><?php echo esc_html( $t ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Required', 'paywallproject' ); ?></label>
					<div><label><input type="checkbox" name="required" value="1"> <?php esc_html_e( 'Yes', 'paywallproject' ); ?></label></div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Where', 'paywallproject' ); ?></label>
					<div>
						<label><input type="checkbox" name="locations[]" value="registration" checked> <?php esc_html_e( 'Registration', 'paywallproject' ); ?></label>
						<label><input type="checkbox" name="locations[]" value="account"> <?php esc_html_e( 'Account', 'paywallproject' ); ?></label>
					</div>
				</div>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Add field', 'paywallproject' ); ?></button>
			</form>
			<?php if ( ! empty( $fields ) ) : ?>
				<h4><?php esc_html_e( 'Configured fields', 'paywallproject' ); ?></h4>
				<ul>
					<?php foreach ( $fields as $f ) : ?>
						<li><strong><?php echo esc_html( (string) $f['label'] ); ?></strong> — <code><?php echo esc_html( (string) $f['meta_key'] ); ?></code> (<?php echo esc_html( (string) $f['type'] ); ?>)</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}
}
