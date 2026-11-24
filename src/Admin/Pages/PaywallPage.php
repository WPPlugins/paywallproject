<?php
/**
 * Paywall display settings — heading, subhead, button, login link, preview.
 *
 * Two variants share the page:
 *   - Subscribe box: anonymous visitor over the meter
 *   - Upgrade box:   logged-in subscriber over their plan cap
 *
 * Empty fields fall back to built-in defaults (rendered as placeholder hints).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Restrictions\PaywallCardDataBuilder;
use PaywallProjectAccess\Restrictions\PaywallCategoryCopy;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Admin settings page for the Paywall display (preset, layout, copy, plan tiles, live preview).
 *
 * @package PaywallProjectAccess\Admin\Pages
 */
final class PaywallPage extends BasePage {

	/**
	 * Menu slug for this page.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-paywall';

	/**
	 * Page title shown in the admin menu.
	 *
	 * @var string
	 */
	protected string $title = 'Paywall';

	/**
	 * Introductory description shown at the top of the page.
	 *
	 * @var string
	 */
	protected string $intro = 'Style the paywall card readers see — preset, layout, copy, plan tiles, and live preview.';

	private const PRESETS = array(
		'default'    => 'Default',
		'economist'  => 'Editorial',
		'wsj'        => 'Newspaper',
		'minimal'    => 'Minimal',
		'ft-classic' => 'Classic',
	);

	/**
	 * Render the main content area for the paywall settings page.
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );

		$preset                  = (string) $settings->get( 'paywall_preset', 'default' );
		$layout                  = (string) $settings->get( 'paywall_layout', 'inline' );
		$fade_color              = (string) $settings->get( 'paywall_fade_color', '#ffffff' );
		$box_bg                  = (string) $settings->get( 'paywall_box_bg', '' );
		$box_text                = (string) $settings->get( 'paywall_box_text', '' );
		$box_button_bg           = (string) $settings->get( 'paywall_box_button_bg', '' );
		$box_button_text         = (string) $settings->get( 'paywall_box_button_text', '' );
		$show_plans              = (int) $settings->get( 'paywall_show_plans', 0 );
		$plan_ids                = array_map( 'absint', (array) $settings->get( 'paywall_plan_ids', array() ) );
		$modal_trigger           = (string) $settings->get( 'paywall_modal_trigger', 'load' );
		$modal_delay             = (int) $settings->get( 'paywall_modal_delay', 6 );
		$modal_inline_chk        = (int) $settings->get( 'paywall_modal_inline_checkout', 0 );
		$free_registration       = (int) $settings->get( 'paywall_free_registration_enabled', 0 );
		$free_registration_level = (string) $settings->get( 'paywall_free_registration_level', '' );
		$free_levels             = array_filter( $levels->all(), static fn( $l ) => $l->is_free() );

		// Subscribe-only box (shown when free registration is disabled).
		$sub_heading = (string) $settings->get( 'paywall_subscribe_heading', '' );
		$sub_subhead = (string) $settings->get( 'paywall_subscribe_subhead', '' );
		$sub_cta     = (string) $settings->get( 'paywall_subscribe_cta_label', '' );
		$sub_url     = (string) $settings->get( 'paywall_subscribe_cta_url', '' );
		$sub_login   = (int) $settings->get( 'paywall_subscribe_show_login', 1 );

		// Free registration box (shown when free registration is enabled).
		$free_heading = (string) $settings->get( 'paywall_free_heading', '' );
		$free_subhead = (string) $settings->get( 'paywall_free_subhead', '' );
		$free_cta     = (string) $settings->get( 'paywall_free_cta_label', '' );
		$free_url     = (string) $settings->get( 'paywall_free_cta_url', '' );
		$free_login   = (int) $settings->get( 'paywall_free_show_login', 1 );
		$free_ft_note = (string) $settings->get( 'paywall_free_footer_text', '' );
		$free_ft_link = (string) $settings->get( 'paywall_free_footer_link_label', '' );

		// Per-category free/subscribe heading + subhead overrides.
		$category_overrides = (array) $settings->get( 'paywall_category_copy_overrides', array() );
		$all_categories     = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( is_wp_error( $all_categories ) ) {
			$all_categories = array();
		}

		// Upgrade box (capped subscribers).
		$up_heading = (string) $settings->get( 'paywall_upgrade_heading', '' );
		$up_subhead = (string) $settings->get( 'paywall_upgrade_subhead', '' );
		$up_cta     = (string) $settings->get( 'paywall_upgrade_cta_label', '' );
		// Failed payment box (subscribers whose card was declined).
		$pd_heading = (string) $settings->get( 'paywall_past_due_heading', '' );
		$pd_subhead = (string) $settings->get( 'paywall_past_due_subhead', '' );
		$pd_cta     = (string) $settings->get( 'paywall_past_due_cta_label', '' );
		$up_url     = (string) $settings->get( 'paywall_upgrade_cta_url', '' );

		// Comment boxes (shown in place of the comment form when commenting is
		// restricted under Restrictions → Comments).
		$cg_g_heading = (string) $settings->get( 'comment_gate_guest_heading', '' );
		$cg_g_subhead = (string) $settings->get( 'comment_gate_guest_subhead', '' );
		$cg_g_cta     = (string) $settings->get( 'comment_gate_guest_cta_label', '' );
		$cg_g_url     = (string) $settings->get( 'comment_gate_guest_cta_url', '' );
		$cg_g_login   = (int) $settings->get( 'comment_gate_guest_show_login', 1 );
		$cg_u_heading = (string) $settings->get( 'comment_gate_upgrade_heading', '' );
		$cg_u_subhead = (string) $settings->get( 'comment_gate_upgrade_subhead', '' );
		$cg_u_cta     = (string) $settings->get( 'comment_gate_upgrade_cta_label', '' );
		$cg_u_url     = (string) $settings->get( 'comment_gate_upgrade_cta_url', '' );
		$print_button = (int) $settings->get( 'print_button_enabled', 0 );
		$print_hide   = (string) $settings->get( 'print_hide_selectors', '' );

		// Preview placeholders for subscribe-only.
		$preview_sub_heading = '' !== $sub_heading ? $sub_heading : __( "You've reached premium local news content", 'paywallproject' );
		$preview_sub_subhead = '' !== $sub_subhead ? $sub_subhead : __( 'Sign up for a free account or subscribe to continue. We rely on reader support to keep our journalism going.', 'paywallproject' );
		$preview_sub_cta     = '' !== $sub_cta ? $sub_cta : __( 'View subscription options', 'paywallproject' );

		// Preview placeholders for free registration.
		$preview_free_heading = '' !== $free_heading ? $free_heading : __( 'Create a free account, or log in', 'paywallproject' );
		$preview_free_subhead = '' !== $free_subhead ? $free_subhead : __( 'Gain access to this article plus our newsletter.', 'paywallproject' );
		$preview_free_cta     = '' !== $free_cta ? $free_cta : __( 'Continue', 'paywallproject' );
		$preview_up_heading   = '' !== $up_heading ? $up_heading : __( "You've reached your plan's article limit", 'paywallproject' );
		$preview_up_subhead   = '' !== $up_subhead ? $up_subhead : __( 'Upgrade to a higher plan to keep reading.', 'paywallproject' );
		$preview_up_cta       = '' !== $up_cta ? $up_cta : __( 'View upgrade options', 'paywallproject' );
		$preview_pd_heading   = __( 'Your payment didn’t go through', 'paywallproject' );
		$preview_pd_subhead   = __( 'Your renewal on {date} was declined, so reading is paused. Update your card and you’ll be back in right away.', 'paywallproject' );
		$preview_pd_cta       = __( 'Update card', 'paywallproject' );

		$all_levels = $levels->all();

		$preview_html = function ( string $variant, string $layout_view ) use ( $settings, $preset, $fade_color ) {
			return $this->render_preview( $variant, $settings, $preset, $fade_color, $layout_view );
		};

		$reset_url = wp_nonce_url(
			add_query_arg( array( 'action' => 'ppaccess_reset_paywall' ), admin_url( 'admin-post.php' ) ),
			'ppaccess_reset_paywall'
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ppaccess_save_settings' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_settings">
			<input type="hidden" name="tab" value="paywall">

			<div class="ppaccess-page-toolbar" style="display:flex;justify-content:flex-end;gap:8px;margin-bottom:16px">
				<a class="button button-secondary" href="<?php echo esc_url( $reset_url ); ?>" onclick="return confirm('<?php esc_attr_e( 'Reset all paywall settings to defaults?', 'paywallproject' ); ?>');"><?php esc_html_e( 'Reset changes', 'paywallproject' ); ?></a>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save changes', 'paywallproject' ); ?></button>
			</div>

			<div class="ppaccess-paywall-grid" style="display:grid;grid-template-columns:minmax(0, 1fr) 400px;gap:16px;align-items:start">
				<div class="ppaccess-paywall-form-col">

					<?php $this->open_section( 1, __( 'Style preset', 'paywallproject' ), __( 'Presets only change typography, color, and spacing — your copy stays the same.', 'paywallproject' ) ); ?>
						<div class="ppaccess-preset-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px">
							<?php foreach ( self::PRESETS as $key => $label ) : ?>
								<label class="ppaccess-preset-option <?php echo $preset === $key ? 'is-active' : ''; ?>" style="display:block;cursor:pointer;position:relative">
									<input type="radio" name="paywall_preset" value="<?php echo esc_attr( $key ); ?>" <?php checked( $preset, $key ); ?> style="position:absolute;inset:0;opacity:0;cursor:pointer;margin:0">
									<span class="ppaccess-preset-tile" style="display:block;border:2px solid #dcdcde;border-radius:6px;padding:12px;background:<?php echo esc_attr( $this->preset_swatch( $key ) ); ?>;text-align:center;pointer-events:none;transition:border-color .12s, box-shadow .12s">
										<span style="display:block;font-size:11px;text-transform:uppercase;letter-spacing:0.5px;color:#666;margin-bottom:6px"><?php echo esc_html( $label ); ?></span>
										<span style="display:block;font-family:<?php echo esc_attr( $this->preset_font( $key ) ); ?>;font-size:13px;font-weight:600;color:#1f2937"><?php esc_html_e( 'Subscribe to keep reading', 'paywallproject' ); ?></span>
										<span style="display:inline-block;margin-top:8px;padding:4px 10px;font-size:11px;font-weight:600;background:<?php echo esc_attr( $this->preset_button_bg( $key ) ); ?>;color:<?php echo esc_attr( $this->preset_button_fg( $key ) ); ?>;border-radius:<?php echo esc_attr( $this->preset_radius( $key ) ); ?>"><?php esc_html_e( 'Subscribe', 'paywallproject' ); ?></span>
									</span>
									<span class="ppaccess-preset-check" aria-hidden="true" style="position:absolute;top:6px;right:6px;width:20px;height:20px;border-radius:50%;background:#2271b1;color:#fff;display:none;align-items:center;justify-content:center;font-size:13px;font-weight:700;line-height:1">✓</span>
								</label>
							<?php endforeach; ?>
						</div>
						<?php
						\PaywallProjectAccess\Support\InlineAssets::style(
							<<<'PPACCESS_CSS'
							.ppaccess-preset-option.is-active .ppaccess-preset-tile { border-color:#2271b1 !important; box-shadow:0 0 0 1px #2271b1; }
							.ppaccess-preset-option.is-active .ppaccess-preset-check { display:flex !important; }
							PPACCESS_CSS
						);
						?>
					<?php $this->close_section(); ?>

					<?php $this->open_section( 2, __( 'Colors', 'paywallproject' ), __( 'Override the preset colors. Leave any field blank to use the preset default.', 'paywallproject' ) ); ?>
						<?php
						$color_fields = array(
							array( 'paywall_box_bg', __( 'Box background color', 'paywallproject' ), $box_bg ),
							array( 'paywall_box_text', __( 'Text color', 'paywallproject' ), $box_text ),
							array( 'paywall_box_button_bg', __( 'Button color', 'paywallproject' ), $box_button_bg ),
							array( 'paywall_box_button_text', __( 'Button text color', 'paywallproject' ), $box_button_text ),
						);
						foreach ( $color_fields as [ $name, $label, $value ] ) :
							?>
						<div class="ppaccess-form-row">
							<label for="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label>
							<div style="display:flex;align-items:center;gap:8px">
								<input type="color" value="<?php echo esc_attr( $value ? $value : '#ffffff' ); ?>" data-ppaccess-color-picker="<?php echo esc_attr( $name ); ?>" style="width:48px;height:36px;cursor:pointer;padding:2px">
								<input type="text" id="<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" pattern="^#([0-9A-Fa-f]{6})$" maxlength="7" placeholder="<?php esc_attr_e( 'e.g. #ffffff', 'paywallproject' ); ?>" style="width:100px" data-ppaccess-color-text="<?php echo esc_attr( $name ); ?>">
								<?php if ( $value ) : ?>
									<button type="button" style="color:#a00;background:none;border:none;cursor:pointer;padding:0;font-size:12px" data-ppaccess-color-clear="<?php echo esc_attr( $name ); ?>"><?php esc_html_e( 'Clear', 'paywallproject' ); ?></button>
								<?php endif; ?>
							</div>
						</div>
						<?php endforeach; ?>
						<div class="ppaccess-form-row">
							<label for="paywall_fade_color"><?php esc_html_e( 'Lead-in fade color', 'paywallproject' ); ?></label>
							<div style="display:flex;align-items:center;gap:8px">
								<input type="color" value="<?php echo esc_attr( $fade_color ); ?>" data-ppaccess-fade-picker style="width:48px;height:36px;cursor:pointer;padding:2px">
								<input type="text" id="paywall_fade_color" name="paywall_fade_color" value="<?php echo esc_attr( $fade_color ); ?>" pattern="^#([0-9A-Fa-f]{6})$" maxlength="7" placeholder="<?php esc_attr_e( 'e.g. #ffffff', 'paywallproject' ); ?>" style="width:100px" data-ppaccess-fade-text>
							</div>
							<p class="description" style="grid-column:2"><?php esc_html_e( 'The last paragraph of the article fades into this color before the paywall card.', 'paywallproject' ); ?></p>
						</div>
					<?php $this->close_section(); ?>

					<?php $this->open_section( 3, __( 'Layout', 'paywallproject' ) ); ?>
						<?php $reader_wording = (string) $settings->get( 'reader_wording', 'auto' ); ?>
						<div class="ppaccess-form-row">
							<label for="reader_wording"><?php esc_html_e( 'Reader wording', 'paywallproject' ); ?></label>
							<div>
								<select id="reader_wording" name="reader_wording">
									<option value="auto" <?php selected( $reader_wording, 'auto' ); ?>><?php esc_html_e( 'Automatic', 'paywallproject' ); ?></option>
									<option value="subscription" <?php selected( $reader_wording, 'subscription' ); ?>><?php esc_html_e( 'Subscription words', 'paywallproject' ); ?></option>
									<option value="donation" <?php selected( $reader_wording, 'donation' ); ?>><?php esc_html_e( 'Donation words', 'paywallproject' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'The default words readers see on articles, at checkout and on their account page. Donation words ask readers to give and to support you, and never to subscribe. Text you wrote yourself is not changed.', 'paywallproject' ); ?></p>
							</div>
						</div>
						<div class="ppaccess-form-row">
							<label><?php esc_html_e( 'Display style', 'paywallproject' ); ?></label>
							<div>
								<label style="margin-right:18px"><input type="radio" name="paywall_layout" value="inline" <?php checked( $layout, 'inline' ); ?>> <?php esc_html_e( 'Inline — replaces article body with the card', 'paywallproject' ); ?></label>
								<label><input type="radio" name="paywall_layout" value="modal" <?php checked( $layout, 'modal' ); ?>> <?php esc_html_e( 'Modal — overlay popup on top of the article', 'paywallproject' ); ?></label>
							</div>
						</div>
						<div class="ppaccess-modal-options" style="<?php echo 'modal' === $layout ? '' : 'display:none'; ?>;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px;padding:16px;margin-top:8px">
							<div class="ppaccess-form-row">
								<label for="paywall_modal_trigger"><?php esc_html_e( 'When to show the modal', 'paywallproject' ); ?></label>
								<div>
									<select id="paywall_modal_trigger" name="paywall_modal_trigger">
										<option value="load" <?php selected( $modal_trigger, 'load' ); ?>><?php esc_html_e( 'On page load', 'paywallproject' ); ?></option>
										<option value="scroll" <?php selected( $modal_trigger, 'scroll' ); ?>><?php esc_html_e( 'After scrolling 40%', 'paywallproject' ); ?></option>
										<option value="exit" <?php selected( $modal_trigger, 'exit' ); ?>><?php esc_html_e( 'On exit intent', 'paywallproject' ); ?></option>
									</select>
								</div>
							</div>
							<div class="ppaccess-form-row">
								<label for="paywall_modal_delay"><?php esc_html_e( 'Delay (seconds)', 'paywallproject' ); ?></label>
								<div>
									<input type="number" id="paywall_modal_delay" name="paywall_modal_delay" min="0" max="60" value="<?php echo esc_attr( (string) $modal_delay ); ?>" style="width:90px">
									<p class="description"><?php esc_html_e( 'Used with "On page load". Ignored for scroll and exit triggers.', 'paywallproject' ); ?></p>
								</div>
							</div>
							<div class="ppaccess-form-row">
								<label><?php esc_html_e( 'Inline checkout', 'paywallproject' ); ?></label>
								<div>
									<label><input type="checkbox" name="paywall_modal_inline_checkout" value="1" <?php checked( $modal_inline_chk, 1 ); ?>> <?php esc_html_e( 'Embed the Stripe checkout form inside the modal so users can subscribe without leaving the article.', 'paywallproject' ); ?></label>
									<p class="description"><?php esc_html_e( 'Requires at least one plan selected below. Uses the first selected plan.', 'paywallproject' ); ?></p>
								</div>
							</div>
						</div>
					<?php $this->close_section(); ?>

					<?php $this->open_section( 3, __( 'Plan tiles', 'paywallproject' ) ); ?>
						<div class="ppaccess-form-row">
							<label><?php esc_html_e( 'Show plan tiles', 'paywallproject' ); ?></label>
							<div>
								<label><input type="checkbox" name="paywall_show_plans" value="1" <?php checked( $show_plans, 1 ); ?>> <?php esc_html_e( 'Show selected plans inside the subscribe box (or as tiles in modal layout).', 'paywallproject' ); ?></label>
							</div>
						</div>
						<div class="ppaccess-form-row">
							<label><?php esc_html_e( 'Plans to show', 'paywallproject' ); ?></label>
							<div>
								<?php if ( empty( $all_levels ) ) : ?>
									<p class="description"><?php esc_html_e( 'No subscription levels yet. Create some on the Levels page first.', 'paywallproject' ); ?></p>
								<?php else : ?>
									<?php foreach ( $all_levels as $lvl ) : ?>
										<label style="display:block;margin-bottom:4px">
											<input type="checkbox" name="paywall_plan_ids[]" value="<?php echo esc_attr( (string) $lvl->id ); ?>" <?php checked( in_array( (int) $lvl->id, $plan_ids, true ) ); ?>>
											<?php echo esc_html( $lvl->name ); ?>
											<span class="ppaccess-muted">— <?php echo esc_html( $this->format_money( (float) $lvl->price, (string) $lvl->currency ) ); ?>/<?php echo esc_html( (string) $lvl->interval ); ?></span>
										</label>
									<?php endforeach; ?>
								<?php endif; ?>
							</div>
						</div>
					<?php $this->close_section(); ?>

					<?php $this->open_section( 4, __( 'Free registration box', 'paywallproject' ), __( 'Shown when a logged-out reader hits the paywall and free registration is enabled. Leave any field blank to use the default copy.', 'paywallproject' ) ); ?>
						<div class="ppaccess-form-row">
							<label><?php esc_html_e( 'Enable free registration', 'paywallproject' ); ?></label>
							<div>
								<input type="hidden" name="paywall_free_registration_enabled" value="0">
								<label><input type="checkbox" name="paywall_free_registration_enabled" value="1" <?php checked( $free_registration, 1 ); ?>> <?php esc_html_e( 'Enable free registration offer', 'paywallproject' ); ?></label>
								<p class="description"><?php esc_html_e( 'When enabled, anonymous visitors see the free registration form. When disabled, they see the subscribe box below.', 'paywallproject' ); ?></p>
							</div>
						</div>
						<?php if ( ! empty( $free_levels ) ) : ?>
						<div class="ppaccess-form-row">
							<label for="paywall_free_registration_level"><?php esc_html_e( 'Assign free level on sign-up', 'paywallproject' ); ?></label>
							<div>
								<select id="paywall_free_registration_level" name="paywall_free_registration_level">
									<option value=""><?php esc_html_e( '-- None (no level assigned) --', 'paywallproject' ); ?></option>
									<?php foreach ( $free_levels as $fl ) : ?>
										<option value="<?php echo esc_attr( $fl->slug ); ?>" <?php selected( $free_registration_level, $fl->slug ); ?>><?php echo esc_html( $fl->name ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'When a visitor completes the quick-register form, this level will be assigned to their account automatically.', 'paywallproject' ); ?></p>
								<p class="description"><?php esc_html_e( 'This form always confirms the email with a 6-digit code and does not ask for a password. The level’s own Free sign-up options apply only to the sign-up form on its checkout page.', 'paywallproject' ); ?></p>
							</div>
						</div>
						<?php endif; ?>
						<div class="ppaccess-form-row">
							<label for="free_reg_blocked_domains"><?php esc_html_e( 'Blocked email domains', 'paywallproject' ); ?></label>
							<div>
								<textarea id="free_reg_blocked_domains" name="free_reg_blocked_domains" class="large-text code" rows="6" placeholder="mailinator.com&#10;tempmail.uno&#10;yopmail.com"><?php echo esc_textarea( (string) $settings->get( 'free_reg_blocked_domains', '' ) ); ?></textarea>
								<p class="description"><?php esc_html_e( 'One domain per line (or comma-separated). Addresses at these domains cannot complete free registration — they can still subscribe to a paid plan. Subdomains are covered automatically (blocking "moakt.cc" also blocks "mail.moakt.cc"). Leave empty to allow all domains.', 'paywallproject' ); ?></p>
							</div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_free_heading"><?php esc_html_e( 'Heading', 'paywallproject' ); ?></label>
							<div><input type="text" id="paywall_free_heading" name="paywall_free_heading" class="large-text" value="<?php echo esc_attr( $free_heading ); ?>" placeholder="<?php echo esc_attr( $preview_free_heading ); ?>"></div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_free_subhead"><?php esc_html_e( 'Subhead', 'paywallproject' ); ?></label>
							<div><textarea id="paywall_free_subhead" name="paywall_free_subhead" class="large-text" rows="3" placeholder="<?php echo esc_attr( $preview_free_subhead ); ?>"><?php echo esc_textarea( $free_subhead ); ?></textarea></div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_free_cta_label"><?php esc_html_e( 'Button label', 'paywallproject' ); ?></label>
							<div><input type="text" id="paywall_free_cta_label" name="paywall_free_cta_label" class="regular-text" value="<?php echo esc_attr( $free_cta ); ?>" placeholder="<?php echo esc_attr( $preview_free_cta ); ?>"></div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_free_cta_url"><?php esc_html_e( 'Button URL', 'paywallproject' ); ?></label>
							<div><input type="url" id="paywall_free_cta_url" name="paywall_free_cta_url" class="large-text" value="<?php echo esc_attr( $free_url ); ?>" placeholder="<?php esc_attr_e( 'Defaults to your register page', 'paywallproject' ); ?>"></div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_free_footer_link_label"><?php esc_html_e( 'Subscription-options link', 'paywallproject' ); ?></label>
							<div>
								<input type="text" id="paywall_free_footer_text" name="paywall_free_footer_text" class="regular-text" value="<?php echo esc_attr( $free_ft_note ); ?>" placeholder="<?php esc_attr_e( 'Enjoy unlimited access.', 'paywallproject' ); ?>">
								<input type="text" id="paywall_free_footer_link_label" name="paywall_free_footer_link_label" class="regular-text" value="<?php echo esc_attr( $free_ft_link ); ?>" placeholder="<?php esc_attr_e( 'See subscription options', 'paywallproject' ); ?>">
								<p class="description"><?php esc_html_e( 'Optional note + link shown below the form, linking to your subscribe page. Leave the link label blank to hide it.', 'paywallproject' ); ?></p>
							</div>
						</div>
						<div class="ppaccess-form-row">
							<label><?php esc_html_e( '"Already a subscriber?" link', 'paywallproject' ); ?></label>
							<div><label><input type="checkbox" name="paywall_free_show_login" value="1" <?php checked( $free_login, 1 ); ?>> <?php esc_html_e( 'Show the secondary "Log in here" link below the button.', 'paywallproject' ); ?></label></div>
						</div>
						<?php
						$this->render_category_overrides_block(
							'free',
							'paywall_category_copy_free',
							PaywallCategoryCopy::rows_for_box( $category_overrides, PaywallCategoryCopy::BOX_FREE ),
							$all_categories
						);
						?>
					<?php $this->close_section(); ?>

					<?php $this->open_section( 5, __( 'Subscribe box', 'paywallproject' ), __( 'Shown when a logged-out reader hits the paywall and free registration is disabled. Leave any field blank to use the default copy.', 'paywallproject' ) ); ?>
					<div class="ppaccess-form-row">
						<label for="paywall_subscribe_heading"><?php esc_html_e( 'Heading', 'paywallproject' ); ?></label>
						<div><input type="text" id="paywall_subscribe_heading" name="paywall_subscribe_heading" class="large-text" value="<?php echo esc_attr( $sub_heading ); ?>" placeholder="<?php echo esc_attr( $preview_sub_heading ); ?>"></div>
					</div>
					<div class="ppaccess-form-row">
						<label for="paywall_subscribe_subhead"><?php esc_html_e( 'Subhead', 'paywallproject' ); ?></label>
						<div><textarea id="paywall_subscribe_subhead" name="paywall_subscribe_subhead" class="large-text" rows="3" placeholder="<?php echo esc_attr( $preview_sub_subhead ); ?>"><?php echo esc_textarea( $sub_subhead ); ?></textarea></div>
					</div>
					<div class="ppaccess-form-row">
						<label for="paywall_subscribe_cta_label"><?php esc_html_e( 'Button label', 'paywallproject' ); ?></label>
						<div><input type="text" id="paywall_subscribe_cta_label" name="paywall_subscribe_cta_label" class="regular-text" value="<?php echo esc_attr( $sub_cta ); ?>" placeholder="<?php echo esc_attr( $preview_sub_cta ); ?>"></div>
					</div>
					<div class="ppaccess-form-row">
						<label for="paywall_subscribe_cta_url"><?php esc_html_e( 'Button URL', 'paywallproject' ); ?></label>
						<div><input type="url" id="paywall_subscribe_cta_url" name="paywall_subscribe_cta_url" class="large-text" value="<?php echo esc_attr( $sub_url ); ?>" placeholder="<?php esc_attr_e( 'Defaults to your subscribe page', 'paywallproject' ); ?>"></div>
					</div>
					<div class="ppaccess-form-row">
						<label><?php esc_html_e( '"Already a subscriber?" link', 'paywallproject' ); ?></label>
						<div><label><input type="checkbox" name="paywall_subscribe_show_login" value="1" <?php checked( $sub_login, 1 ); ?>> <?php esc_html_e( 'Show the secondary "Log in here" link below the button.', 'paywallproject' ); ?></label></div>
					</div>
						<?php
						$this->render_category_overrides_block(
							'subscribe',
							'paywall_category_copy_subscribe',
							PaywallCategoryCopy::rows_for_box( $category_overrides, PaywallCategoryCopy::BOX_SUBSCRIBE ),
							$all_categories
						);
						?>
				<?php $this->close_section(); ?>

				<?php $this->open_section( 7, __( 'Upgrade box (signed-in subscribers)', 'paywallproject' ), __( "Shown when a logged-in subscriber's plan doesn't include the post, or they have used up their plan's article limit. Leave any field blank to use the default copy. The default heading matches the reason: \"Your plan doesn't include this story\" or \"You've reached your plan's article limit\".", 'paywallproject' ) ); ?>
						<div class="ppaccess-form-row">
							<label for="paywall_upgrade_heading"><?php esc_html_e( 'Heading', 'paywallproject' ); ?></label>
							<div><input type="text" id="paywall_upgrade_heading" name="paywall_upgrade_heading" class="large-text" value="<?php echo esc_attr( $up_heading ); ?>" placeholder="<?php echo esc_attr( $preview_up_heading ); ?>"></div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_upgrade_subhead"><?php esc_html_e( 'Subhead', 'paywallproject' ); ?></label>
							<div><textarea id="paywall_upgrade_subhead" name="paywall_upgrade_subhead" class="large-text" rows="3" placeholder="<?php echo esc_attr( $preview_up_subhead ); ?>"><?php echo esc_textarea( $up_subhead ); ?></textarea></div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_upgrade_cta_label"><?php esc_html_e( 'Button label', 'paywallproject' ); ?></label>
							<div><input type="text" id="paywall_upgrade_cta_label" name="paywall_upgrade_cta_label" class="regular-text" value="<?php echo esc_attr( $up_cta ); ?>" placeholder="<?php echo esc_attr( $preview_up_cta ); ?>"></div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_upgrade_cta_url"><?php esc_html_e( 'Button URL', 'paywallproject' ); ?></label>
							<div>
								<input type="url" id="paywall_upgrade_cta_url" name="paywall_upgrade_cta_url" class="large-text" value="<?php echo esc_attr( $up_url ); ?>" placeholder="<?php esc_attr_e( 'Defaults to your subscribe page', 'paywallproject' ); ?>">
								<p class="description"><?php esc_html_e( 'Override the upgrade button destination. Leave blank to use the configured subscribe page.', 'paywallproject' ); ?></p>
							</div>
						</div>
					<?php $this->close_section(); ?>

					<?php $this->open_section( 7, __( 'Failed payment box', 'paywallproject' ), __( 'Shown instead of the subscribe box to a subscriber whose card was declined. Its button opens the card form in My Account. Leave any field blank to use the default copy.', 'paywallproject' ) ); ?>
						<div class="ppaccess-form-row">
							<label for="paywall_past_due_heading"><?php esc_html_e( 'Heading', 'paywallproject' ); ?></label>
							<div><input type="text" id="paywall_past_due_heading" name="paywall_past_due_heading" class="large-text" value="<?php echo esc_attr( $pd_heading ); ?>" placeholder="<?php echo esc_attr( $preview_pd_heading ); ?>"></div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_past_due_subhead"><?php esc_html_e( 'Subhead', 'paywallproject' ); ?></label>
							<div>
								<textarea id="paywall_past_due_subhead" name="paywall_past_due_subhead" class="large-text" rows="3" placeholder="<?php echo esc_attr( $preview_pd_subhead ); ?>"><?php echo esc_textarea( $pd_subhead ); ?></textarea>
								<p class="description"><?php esc_html_e( '{date} becomes the date the payment was due.', 'paywallproject' ); ?></p>
							</div>
						</div>
						<div class="ppaccess-form-row">
							<label for="paywall_past_due_cta_label"><?php esc_html_e( 'Button label', 'paywallproject' ); ?></label>
							<div><input type="text" id="paywall_past_due_cta_label" name="paywall_past_due_cta_label" class="regular-text" value="<?php echo esc_attr( $pd_cta ); ?>" placeholder="<?php echo esc_attr( $preview_pd_cta ); ?>"></div>
						</div>
					<?php $this->close_section(); ?>

					<?php $this->open_section( 7, __( 'Comment box — logged out', 'paywallproject' ), __( 'Shown in place of the comment form when commenting is restricted (Restrictions → Comments) and the visitor is logged out. Leave any field blank to use the default copy.', 'paywallproject' ) ); ?>
							<div class="ppaccess-form-row">
								<label for="comment_gate_guest_heading"><?php esc_html_e( 'Heading', 'paywallproject' ); ?></label>
								<div><input type="text" id="comment_gate_guest_heading" name="comment_gate_guest_heading" class="large-text" value="<?php echo esc_attr( $cg_g_heading ); ?>" placeholder="<?php esc_attr_e( 'Become a member to comment', 'paywallproject' ); ?>"></div>
							</div>
							<div class="ppaccess-form-row">
								<label for="comment_gate_guest_subhead"><?php esc_html_e( 'Subhead', 'paywallproject' ); ?></label>
								<div><textarea id="comment_gate_guest_subhead" name="comment_gate_guest_subhead" class="large-text" rows="2" placeholder="<?php esc_attr_e( 'Join the discussion and support local journalism.', 'paywallproject' ); ?>"><?php echo esc_textarea( $cg_g_subhead ); ?></textarea></div>
							</div>
							<div class="ppaccess-form-row">
								<label for="comment_gate_guest_cta_label"><?php esc_html_e( 'Button label', 'paywallproject' ); ?></label>
								<div><input type="text" id="comment_gate_guest_cta_label" name="comment_gate_guest_cta_label" class="regular-text" value="<?php echo esc_attr( $cg_g_cta ); ?>" placeholder="<?php esc_attr_e( 'Become a member', 'paywallproject' ); ?>"></div>
							</div>
							<div class="ppaccess-form-row">
								<label for="comment_gate_guest_cta_url"><?php esc_html_e( 'Button URL', 'paywallproject' ); ?></label>
								<div><input type="url" id="comment_gate_guest_cta_url" name="comment_gate_guest_cta_url" class="large-text" value="<?php echo esc_attr( $cg_g_url ); ?>" placeholder="<?php esc_attr_e( 'Defaults to your subscribe page', 'paywallproject' ); ?>"></div>
							</div>
							<div class="ppaccess-form-row">
								<label><?php esc_html_e( '"Already a member?" link', 'paywallproject' ); ?></label>
								<div><label><input type="checkbox" name="comment_gate_guest_show_login" value="1" <?php checked( $cg_g_login, 1 ); ?>> <?php esc_html_e( 'Show the secondary "Log in here" link below the button.', 'paywallproject' ); ?></label></div>
							</div>
						<?php $this->close_section(); ?>

					<?php $this->open_section( 8, __( 'Comment box — members', 'paywallproject' ), __( 'Shown in place of the comment form when commenting is restricted and a logged-in member is not on an allowed level. Leave any field blank to use the default copy.', 'paywallproject' ) ); ?>
							<div class="ppaccess-form-row">
								<label for="comment_gate_upgrade_heading"><?php esc_html_e( 'Heading', 'paywallproject' ); ?></label>
								<div><input type="text" id="comment_gate_upgrade_heading" name="comment_gate_upgrade_heading" class="large-text" value="<?php echo esc_attr( $cg_u_heading ); ?>" placeholder="<?php esc_attr_e( 'Upgrade to join the discussion', 'paywallproject' ); ?>"></div>
							</div>
							<div class="ppaccess-form-row">
								<label for="comment_gate_upgrade_subhead"><?php esc_html_e( 'Subhead', 'paywallproject' ); ?></label>
								<div><textarea id="comment_gate_upgrade_subhead" name="comment_gate_upgrade_subhead" class="large-text" rows="2" placeholder="<?php esc_attr_e( "Your plan doesn't include commenting.", 'paywallproject' ); ?>"><?php echo esc_textarea( $cg_u_subhead ); ?></textarea></div>
							</div>
							<div class="ppaccess-form-row">
								<label for="comment_gate_upgrade_cta_label"><?php esc_html_e( 'Button label', 'paywallproject' ); ?></label>
								<div><input type="text" id="comment_gate_upgrade_cta_label" name="comment_gate_upgrade_cta_label" class="regular-text" value="<?php echo esc_attr( $cg_u_cta ); ?>" placeholder="<?php esc_attr_e( 'View upgrade options', 'paywallproject' ); ?>"></div>
							</div>
							<div class="ppaccess-form-row">
								<label for="comment_gate_upgrade_cta_url"><?php esc_html_e( 'Button URL', 'paywallproject' ); ?></label>
								<div><input type="url" id="comment_gate_upgrade_cta_url" name="comment_gate_upgrade_cta_url" class="large-text" value="<?php echo esc_attr( $cg_u_url ); ?>" placeholder="<?php esc_attr_e( 'Defaults to your subscribe page', 'paywallproject' ); ?>"></div>
							</div>
						<?php $this->close_section(); ?>

					<?php $this->open_section( 9, __( 'Printing', 'paywallproject' ), __( 'Articles always print cleanly: headline, byline, date, featured image and story, with the article link, site name and print date at the bottom. A locked article prints only the teaser and a line asking the reader to subscribe.', 'paywallproject' ) ); ?>
							<div class="ppaccess-form-row">
								<label><?php esc_html_e( 'Print button', 'paywallproject' ); ?></label>
								<div><label><input type="checkbox" name="print_button_enabled" value="1" <?php checked( $print_button, 1 ); ?>> <?php esc_html_e( 'Show a Print button at the top of each article.', 'paywallproject' ); ?></label></div>
							</div>
							<div class="ppaccess-form-row">
								<label for="print_hide_selectors"><?php esc_html_e( 'Also hide when printing', 'paywallproject' ); ?></label>
								<div>
									<textarea id="print_hide_selectors" name="print_hide_selectors" class="large-text code" rows="2" placeholder=".my-theme-banner, #newsletter-box"><?php echo esc_textarea( $print_hide ); ?></textarea>
									<p class="description"><?php esc_html_e( 'Optional. CSS selectors for theme parts that still show up on paper, separated by commas. Headers, menus, sidebars, footers, ads, comments and share buttons are already hidden.', 'paywallproject' ); ?></p>
								</div>
							</div>
						<?php $this->close_section(); ?>


					<div class="ppaccess-page-toolbar" style="display:flex;gap:8px">
						<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save changes', 'paywallproject' ); ?></button>
						<a class="button button-secondary" href="<?php echo esc_url( $reset_url ); ?>" onclick="return confirm('<?php esc_attr_e( 'Reset all paywall settings to defaults?', 'paywallproject' ); ?>');"><?php esc_html_e( 'Reset changes', 'paywallproject' ); ?></a>
					</div>
				</div>

				<?php
				// Sidebar preview: card paywall is rendered at its real article width (780px) inside a fixed
				// 780px stage, then the stage is CSS-scaled down so it fits the sidebar. This way visitors
				// see the same proportions admins see — only the optical size shrinks.
				$preview_real_width = 780;
				$preview_visible    = 360;
				$scale              = $preview_visible / $preview_real_width;
				?>
				<aside class="ppaccess-paywall-preview-col" style="position:sticky;top:32px">
					<div class="ppaccess-card" style="padding:16px">
						<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;margin-bottom:10px;flex-wrap:wrap">
							<div>
								<h3 style="margin:0 0 2px 0;font-size:14px"><?php esc_html_e( 'Live preview', 'paywallproject' ); ?></h3>
								<p class="description" style="margin:0;font-size:11px">
								<?php
									/* translators: %d%% of real width — e.g. 46% scale */
									printf( esc_html__( 'Scaled to %d%% — proportions match the live article.', 'paywallproject' ), (int) round( $scale * 100 ) );
								?>
								</p>
							</div>
						</div>
						<div class="ppaccess-preview-tabs" role="tablist" style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:4px;background:#f6f7f7;padding:3px;border-radius:6px;margin-bottom:12px">
								<button type="button" role="tab" data-ppaccess-preview-tab="subscribe" class="is-active" style="border:0;background:#fff;padding:6px 8px;border-radius:4px;font-size:12px;font-weight:500;cursor:pointer;box-shadow:0 1px 2px rgba(0,0,0,.06)"><?php esc_html_e( 'Anonymous', 'paywallproject' ); ?></button>
							<button type="button" role="tab" data-ppaccess-preview-tab="upgrade" style="border:0;background:transparent;padding:6px 8px;border-radius:4px;font-size:12px;font-weight:500;cursor:pointer;color:#50575e"><?php esc_html_e( 'Upgrade', 'paywallproject' ); ?></button>
							<button type="button" role="tab" data-ppaccess-preview-tab="past-due" style="border:0;background:transparent;padding:6px 8px;border-radius:4px;font-size:12px;font-weight:500;cursor:pointer;color:#50575e"><?php esc_html_e( 'Payment failed', 'paywallproject' ); ?></button>
						</div>
						<?php
						// Render all 4 combinations (variant × layout) up front so the user
						// can switch tab or layout without saving. JS toggles visibility.
						foreach ( array( 'subscribe', 'upgrade', 'past-due' ) as $idx => $variant ) :
							foreach ( array( 'inline', 'modal' ) as $layout_view ) :
								$is_active_variant = ( 0 === $idx );
								$is_active_layout  = ( $layout_view === $layout );
								$display           = ( $is_active_variant && $is_active_layout ) ? '' : 'display:none';
								?>
								<div data-ppaccess-preview="<?php echo esc_attr( $variant ); ?>" data-ppaccess-preview-layout="<?php echo esc_attr( $layout_view ); ?>" style="<?php echo esc_attr( $display ); ?>">
									<?php /* Scaling box: child is real-width, then transformed. Outer container compensates the scale-down with reduced height/width so the sidebar layout doesn't have an empty gap. */ ?>
									<div class="ppaccess-preview-scale-wrap" style="overflow:hidden;border-radius:6px;width:100%">
										<div class="ppaccess-preview-stage" style="width:<?php echo (int) $preview_real_width; ?>px;transform:scale(<?php echo esc_attr( (string) $scale ); ?>);transform-origin:top left;height:auto">
											<div class="ppaccess-preview-frame" style="background:<?php echo esc_attr( $fade_color ); ?>;padding:32px;border-radius:6px">
												<?php echo wp_kses( $preview_html( $variant, $layout_view ), \PaywallProjectAccess\Support\AllowedHtml::forms() ); ?>
											</div>
										</div>
									</div>
								</div>
								<?php
							endforeach;
						endforeach;
						?>
					</div>
				</aside>
			</div>
		</form>

		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		// Compensate the scale-wrap height to match the scaled stage. Without this the
		// sidebar would reserve full real-width height (780px tall stage) even though
		// only a fraction is visible after scale().
		(function () {
			function fitScale() {
				document.querySelectorAll('.ppaccess-preview-scale-wrap').forEach(function (wrap) {
					var stage = wrap.querySelector('.ppaccess-preview-stage');
					if (!stage) { return; }
					// Read scale from inline transform; fall back to 1.
					var m = (stage.style.transform || '').match(/scale\(([^)]+)\)/);
					var s = m ? parseFloat( m[1] ) : 1;
					// scrollHeight is 0 when an ancestor is display:none, so temporarily
					// reveal the closest hidden pane to measure, then restore visibility.
					var pane = stage.closest('[data-ppaccess-preview]');
					var hidden = pane && pane.style.display === 'none';
					if (hidden) { pane.style.visibility = 'hidden'; pane.style.display = ''; }
					var realH = stage.scrollHeight;
					if (hidden) { pane.style.display = 'none'; pane.style.visibility = ''; }
					wrap.style.height = ( realH * s ) + 'px';
				});
			}
			window.ppaccessFitScale = fitScale;
			window.addEventListener( 'load', fitScale );
			window.addEventListener( 'resize', fitScale );
			document.addEventListener( 'input', function () { setTimeout( fitScale, 30 ); } );
			document.addEventListener( 'change', function () { setTimeout( fitScale, 30 ); } );
		})();
		PPACCESS_JS
		);
		?>

		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
				var DEFAULTS = {
					subscribe: {
						heading: __PPACCESS_YOU_VE_REACHED_PREMIUM__,
						subhead: __PPACCESS_SIGN_UP_FOR_A__,
						cta:     __PPACCESS_VIEW_SUBSCRIPTION_OPTIONS__
					},
					register: {
						heading: __PPACCESS_CREATE_A_FREE_ACCOUNT__,
						subhead: __PPACCESS_GAIN_ACCESS_TO_THIS__,
						cta:     __PPACCESS_CONTINUE__
					},
					upgrade: {
						heading: __PPACCESS_YOU_VE_REACHED_YOUR__,
						subhead: __PPACCESS_UPGRADE_TO_A_HIGHER__,
						cta:     __PPACCESS_VIEW_UPGRADE_OPTIONS__
				},
					'past-due': {
						heading: __PPACCESS_PAST_DUE_HEADING__,
						subhead: __PPACCESS_PAST_DUE_SUBHEAD__,
						cta:     __PPACCESS_PAST_DUE_CTA__
				}
			};
			var PRESETS = __PPACCESS_PRESETS__;

			function val(name) {
				var el = document.querySelector('[name="' + name + '"]');
				return el ? el.value : '';
			}
			function checked(name) {
				var el = document.querySelector('input[type="checkbox"][name="' + name + '"]') || document.querySelector('[name="' + name + '"]');
				return el ? el.checked : false;
			}
			function selectedPreset() {
				var el = document.querySelector('input[name="paywall_preset"]:checked');
				return el ? el.value : 'default';
			}

			/**
			 * Look up heading+subhead for the selected preview category from the
			 * matching box section (free or subscribe).
			 */
			function findCategoryOverrideFields(box) {
				var previewCat = document.querySelector('[data-ppaccess-preview-category]');
				var termId = previewCat ? String(previewCat.value || '') : '';
				if (!termId) { return null; }

				var root = document.querySelector('[data-ppaccess-cat-overrides="' + box + '"]');
				if (!root) { return null; }

				var rows = root.querySelectorAll('[data-ppaccess-cat-override-row]');
				for (var i = 0; i < rows.length; i++) {
					var row = rows[i];
					var select = row.querySelector('[data-ppaccess-cat-term]');
					if (!select || String(select.value) !== termId) { continue; }
					var headingEl = row.querySelector('[data-ppaccess-cat-field="heading"]');
					var subheadEl = row.querySelector('[data-ppaccess-cat-field="subhead"]');
					return {
						heading: headingEl ? headingEl.value.trim() : '',
						subhead: subheadEl ? subheadEl.value.trim() : ''
					};
				}
				return null;
			}

			function updatePreviewVariant(variant) {
				var root = document.querySelector('[data-ppaccess-preview="' + variant + '"]');
				if (!root) { return; }

				// Frame background follows fade color so the fade-into-bg illusion is accurate.
				var fade = val('paywall_fade_color') || '#ffffff';
				var frame = root.querySelector('.ppaccess-preview-frame');
				if (frame) {
					frame.style.background = fade;
					frame.style.setProperty('--ppaccess-fade-color', fade);
				}

				var aside = root.querySelector('.ppaccess-paywall');
				if (!aside) { return; }

				// Swap preset class.
				var preset = selectedPreset();
				PRESETS.forEach(function (p) { aside.classList.remove('ppaccess-paywall--preset-' + p); });
				aside.classList.add('ppaccess-paywall--preset-' + preset);
				aside.setAttribute('data-preset', preset);

				// Apply custom color CSS variables to the preview element.
				var colorMap = {
					'--ppaccess-box-bg':          val('paywall_box_bg'),
					'--ppaccess-box-text':         val('paywall_box_text'),
					'--ppaccess-box-button-bg':    val('paywall_box_button_bg'),
					'--ppaccess-box-button-text':  val('paywall_box_button_text'),
					'--ppaccess-box-terms-text':   val('paywall_box_terms_text')
				};
				var hasAnyColor = false;
				Object.keys(colorMap).forEach(function (prop) {
					var v = colorMap[prop];
					if (v && /^#[0-9A-Fa-f]{6}$/.test(v)) {
						aside.style.setProperty(prop, v);
						hasAnyColor = true;
					} else {
						aside.style.removeProperty(prop);
					}
				});
				if (hasAnyColor) {
					aside.setAttribute('data-custom-colors', '');
				} else {
					aside.removeAttribute('data-custom-colors');
				}

				// Heading / subhead / CTA — fall back to defaults when blank.
				// Category overrides (when a preview category is selected) win over globals.
				var isRegister = 'subscribe' === variant && checked('paywall_free_registration_enabled');
				var prefix = 'upgrade' === variant ? 'paywall_upgrade_' : ('past-due' === variant ? 'paywall_past_due_' : (isRegister ? 'paywall_free_' : 'paywall_subscribe_'));
				var defaultsKey = isRegister ? 'register' : ('upgrade' === variant || 'past-due' === variant ? variant : 'subscribe');
				var heading = val(prefix + 'heading') || DEFAULTS[defaultsKey].heading;
				var subhead = val(prefix + 'subhead') || DEFAULTS[defaultsKey].subhead;
				if ('past-due' === variant) { subhead = subhead.split('{date}').join(__PPACCESS_SAMPLE_DATE__); }
				var cta     = val(prefix + 'cta_label') || DEFAULTS[defaultsKey].cta;

				if ('subscribe' === variant) {
					var catOverride = findCategoryOverrideFields(isRegister ? 'free' : 'subscribe');
					if (catOverride) {
						if (catOverride.heading) { heading = catOverride.heading; }
						if (catOverride.subhead) { subhead = catOverride.subhead; }
					}
				}

				['subscribe', 'upgrade', 'register', 'past-due'].forEach(function (v) {
					aside.classList.remove('ppaccess-paywall--' + v);
				});
				aside.classList.toggle('ppaccess-paywall--slideup', isRegister);
				aside.classList.add('ppaccess-paywall--' + defaultsKey);

				var headingEl = aside.querySelector('.ppaccess-paywall-heading');
				if (headingEl) { headingEl.textContent = heading; }

				var subheadEl = aside.querySelector('.ppaccess-paywall-subhead');
				if (subheadEl) {
					if (subhead) { subheadEl.textContent = subhead; subheadEl.style.display = ''; }
					else { subheadEl.style.display = 'none'; }
				}

				aside.querySelectorAll('.ppaccess-paywall-cta').forEach(function (ctaEl) {
					ctaEl.textContent = cta;
				});

				// "Already a subscriber?" link visibility.
				if ('subscribe' === variant) {
					var showLogin = isRegister ? checked('paywall_free_show_login') : checked('paywall_subscribe_show_login');
					var loginEl   = aside.querySelector('.ppaccess-paywall-secondary');
					if (loginEl) { loginEl.style.display = showLogin ? '' : 'none'; }
				}
			}

			function updatePreviews() {
				updatePreviewVariant('subscribe');
				updatePreviewVariant('upgrade');
				updatePreviewVariant('past-due');
				syncPreviewPanes();
			}

				// Wire change/input on every relevant field.
				var fields = [
					'paywall_preset', 'paywall_fade_color',
					'paywall_box_bg', 'paywall_box_text', 'paywall_box_button_bg', 'paywall_box_button_text', 'paywall_box_terms_text',
					'paywall_free_registration_enabled',
					'paywall_free_heading', 'paywall_free_subhead', 'paywall_free_cta_label', 'paywall_free_show_login',
					'paywall_subscribe_heading', 'paywall_subscribe_subhead', 'paywall_subscribe_cta_label', 'paywall_subscribe_show_login',
					'paywall_upgrade_heading', 'paywall_upgrade_subhead', 'paywall_upgrade_cta_label',
					'paywall_past_due_heading', 'paywall_past_due_subhead', 'paywall_past_due_cta_label'
				];
			fields.forEach(function (name) {
				document.querySelectorAll('[name="' + name + '"]').forEach(function (el) {
					el.addEventListener('input', updatePreviews);
					el.addEventListener('change', updatePreviews);
				});
			});

			var layoutInputs = document.querySelectorAll('input[name="paywall_layout"]');
			var modalOptions = document.querySelector('.ppaccess-modal-options');
			if (layoutInputs.length && modalOptions) {
				function syncLayout() {
					var checkedRadio = document.querySelector('input[name="paywall_layout"]:checked');
					modalOptions.style.display = (checkedRadio && checkedRadio.value === 'modal') ? '' : 'none';
				}
				layoutInputs.forEach(function (i) { i.addEventListener('change', syncLayout); });
			}

			var presetInputs = document.querySelectorAll('input[name="paywall_preset"]');
			presetInputs.forEach(function (input) {
				input.addEventListener('change', function () {
					document.querySelectorAll('.ppaccess-preset-option').forEach(function (opt) {
						opt.classList.remove('is-active');
					});
					var label = input.closest('.ppaccess-preset-option');
					if (label) { label.classList.add('is-active'); }
				});
			});

			// Two-way sync for custom box color pickers.
			document.querySelectorAll('[data-ppaccess-color-picker]').forEach(function (picker) {
				var name = picker.getAttribute('data-ppaccess-color-picker');
				var text = document.querySelector('[data-ppaccess-color-text="' + name + '"]');
				if (!text) { return; }
				picker.addEventListener('input', function () {
					text.value = picker.value;
					updatePreviews();
				});
				text.addEventListener('input', function () {
					if (/^#[0-9A-Fa-f]{6}$/.test(text.value)) {
						picker.value = text.value;
						updatePreviews();
					}
				});
			});
			document.querySelectorAll('[data-ppaccess-color-clear]').forEach(function (btn) {
				var name = btn.getAttribute('data-ppaccess-color-clear');
				btn.addEventListener('click', function () {
					var text = document.querySelector('[data-ppaccess-color-text="' + name + '"]');
					if (text) { text.value = ''; }
					btn.style.display = 'none';
					updatePreviews();
				});
			});

			// Two-way sync between the color picker and the hex text input.
			var fadePicker = document.querySelector('[data-ppaccess-fade-picker]');
			var fadeText   = document.querySelector('[data-ppaccess-fade-text]');
			if (fadePicker && fadeText) {
				fadePicker.addEventListener('input', function () {
					fadeText.value = fadePicker.value;
					updatePreviews();
				});
				fadeText.addEventListener('input', function () {
					if (/^#[0-9A-Fa-f]{6}$/.test(fadeText.value)) {
						fadePicker.value = fadeText.value;
						updatePreviews();
					}
				});
			}

			// Preview pane visibility — keyed on (variant × layout). Both the
			// Subscribe/Upgrade tabs and the Inline/Modal radio drive this.
			var currentVariant = 'subscribe';
			function currentLayout() {
				var l = document.querySelector('input[name="paywall_layout"]:checked');
				return l ? l.value : 'inline';
			}
			function effectivePreviewLayout() {
				return currentVariant === 'subscribe' && checked('paywall_free_registration_enabled') ? 'inline' : currentLayout();
			}
			function syncPreviewPanes() {
				document.querySelectorAll('[data-ppaccess-preview]').forEach(function (pane) {
					var v = pane.getAttribute('data-ppaccess-preview');
					var lay = pane.getAttribute('data-ppaccess-preview-layout');
					pane.style.display = ( v === currentVariant && lay === effectivePreviewLayout() ) ? '' : 'none';
				});
				if (typeof window.ppaccessFitScale === 'function') { window.ppaccessFitScale(); }
			}

			var tabButtons = document.querySelectorAll('[data-ppaccess-preview-tab]');
			tabButtons.forEach(function (btn) {
				btn.addEventListener('click', function () {
					currentVariant = btn.getAttribute('data-ppaccess-preview-tab');
					tabButtons.forEach(function (b) {
						var active = b === btn;
						b.classList.toggle('is-active', active);
						b.style.background = active ? '#fff' : 'transparent';
						b.style.color       = active ? '#1f2937' : '#50575e';
						b.style.boxShadow   = active ? '0 1px 2px rgba(0,0,0,.06)' : 'none';
					});
					syncPreviewPanes();
				});
			});
			document.querySelectorAll('input[name="paywall_layout"]').forEach(function (r) {
				r.addEventListener('change', syncPreviewPanes);
			});
			syncPreviewPanes();

			// --- Per-section category overrides: add / remove / reindex / preview ---
			(function initCategoryOverrides() {
				var fieldPrefixByBox = {
					free: 'paywall_category_copy_free',
					subscribe: 'paywall_category_copy_subscribe'
				};

				function reindex(root) {
					var box = root.getAttribute('data-ppaccess-cat-overrides');
					var prefix = fieldPrefixByBox[box];
					if (!prefix) { return; }
					var list = root.querySelector('[data-ppaccess-cat-overrides-list]');
					if (!list) { return; }
					Array.prototype.forEach.call(list.querySelectorAll('[data-ppaccess-cat-override-row]'), function (row, index) {
						row.querySelectorAll('[name]').forEach(function (field) {
							field.name = field.name.replace(
								new RegExp(prefix.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\[\\d+\\]'),
								prefix + '[' + index + ']'
							);
						});
					});
				}

				function wireRow(root, row) {
					row.querySelectorAll('input, textarea, select').forEach(function (el) {
						el.addEventListener('input', updatePreviews);
						el.addEventListener('change', updatePreviews);
					});
					var removeBtn = row.querySelector('[data-ppaccess-cat-override-remove]');
					if (removeBtn) {
						removeBtn.addEventListener('click', function () {
							row.remove();
							reindex(root);
							updatePreviews();
						});
					}
				}

				document.querySelectorAll('[data-ppaccess-cat-overrides]').forEach(function (root) {
					var list = root.querySelector('[data-ppaccess-cat-overrides-list]');
					var template = root.querySelector('[data-ppaccess-cat-overrides-template]');
					var addBtn = root.querySelector('[data-ppaccess-cat-overrides-add]');

					if (list) {
						Array.prototype.forEach.call(list.querySelectorAll('[data-ppaccess-cat-override-row]'), function (row) {
							wireRow(root, row);
						});
					}

					if (addBtn && template && list) {
						addBtn.addEventListener('click', function () {
							var node = template.content.cloneNode(true);
							var row = node.querySelector('[data-ppaccess-cat-override-row]');
							list.appendChild(node);
							if (row) { wireRow(root, row); }
							reindex(root);
							updatePreviews();
						});
					}
				});

				var previewSelects = document.querySelectorAll('[data-ppaccess-preview-category]');
				previewSelects.forEach(function (previewCat) {
					previewCat.addEventListener('change', function () {
						var value = previewCat.value;
						previewSelects.forEach(function (other) {
							if (other !== previewCat) { other.value = value; }
						});
						updatePreviews();
					});
				});
			})();
		})();
		PPACCESS_JS,
			array(),
			array(
				'__PPACCESS_YOU_VE_REACHED_PREMIUM__'    => __( "You've reached premium local news content", 'paywallproject' ),
				'__PPACCESS_SIGN_UP_FOR_A__'             => __( 'Sign up for a free account or subscribe to continue. We rely on reader support to keep our journalism going.', 'paywallproject' ),
				'__PPACCESS_VIEW_SUBSCRIPTION_OPTIONS__' => __( 'View subscription options', 'paywallproject' ),
				'__PPACCESS_CREATE_A_FREE_ACCOUNT__'     => __( 'Create a free account, or log in', 'paywallproject' ),
				'__PPACCESS_GAIN_ACCESS_TO_THIS__'       => __( 'Gain access to this article plus our newsletter.', 'paywallproject' ),
				'__PPACCESS_CONTINUE__'                  => __( 'Continue', 'paywallproject' ),
				'__PPACCESS_YOU_VE_REACHED_YOUR__'       => __( "You've reached your plan's article limit", 'paywallproject' ),
				'__PPACCESS_UPGRADE_TO_A_HIGHER__'       => __( 'Upgrade to a higher plan to keep reading.', 'paywallproject' ),
				'__PPACCESS_VIEW_UPGRADE_OPTIONS__'      => __( 'View upgrade options', 'paywallproject' ),
				'__PPACCESS_PAST_DUE_HEADING__'          => __( 'Your payment didn’t go through', 'paywallproject' ),
				'__PPACCESS_PAST_DUE_SUBHEAD__'          => __( 'Your renewal on {date} was declined, so reading is paused. Update your card and you’ll be back in right away.', 'paywallproject' ),
				'__PPACCESS_PAST_DUE_CTA__'              => __( 'Update card', 'paywallproject' ),
				'__PPACCESS_SAMPLE_DATE__'               => wp_date( (string) get_option( 'date_format' ), time() - 3 * DAY_IN_SECONDS ),
				'__PPACCESS_PRESETS__'                   => array_keys( self::PRESETS ),
			)
		);
		?>
		<?php
	}

	/**
	 * Render the per-category heading/subhead block inside a free or subscribe section.
	 *
	 * @param string            $box          'free' or 'subscribe'.
	 * @param string            $field_prefix POST field base name.
	 * @param array<int,array>  $rows         Flat rows for this box (term_id, heading, subhead).
	 * @param array<int,object> $categories   WP_Term list.
	 */
	private function render_category_overrides_block( string $box, string $field_prefix, array $rows, array $categories ): void {
		?>
		<div class="ppaccess-form-row" style="border-bottom:none;padding-top:18px">
			<label><?php esc_html_e( 'Per category', 'paywallproject' ); ?></label>
			<div style="width:100%">
				<?php if ( empty( $categories ) ) : ?>
					<p class="description" style="margin:0">
						<?php esc_html_e( 'No categories found. Create categories under Posts → Categories first.', 'paywallproject' ); ?>
					</p>
				<?php else : ?>
					<div
						class="ppaccess-category-overrides"
						data-ppaccess-cat-overrides="<?php echo esc_attr( $box ); ?>"
						style="border:1px solid #dcdcde;border-radius:6px;padding:14px;background:#f6f7f7"
					>
						<p class="description" style="margin:0 0 12px">
							<?php esc_html_e( 'Optional. Override heading and subhead for specific categories. Leave a field blank to inherit the global copy above. When a post matches multiple categories, primary category wins (if set), otherwise first matching row.', 'paywallproject' ); ?>
						</p>
						<div data-ppaccess-cat-overrides-list>
							<?php
							foreach ( $rows as $i => $row ) {
								$this->render_category_override_row( $field_prefix, (int) $i, (array) $row, $categories );
							}
							?>
						</div>
						<p style="margin:10px 0 0">
							<button type="button" class="button" data-ppaccess-cat-overrides-add>
								<?php esc_html_e( '+ Add category override', 'paywallproject' ); ?>
							</button>
						</p>
						<div style="margin-top:12px;padding-top:12px;border-top:1px solid #dcdcde;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
							<label for="ppaccess_preview_category_<?php echo esc_attr( $box ); ?>" style="margin:0;font-weight:600">
								<?php esc_html_e( 'Preview as category', 'paywallproject' ); ?>
							</label>
							<select
								id="ppaccess_preview_category_<?php echo esc_attr( $box ); ?>"
								data-ppaccess-preview-category
								style="max-width:280px"
							>
								<option value=""><?php esc_html_e( '— Default (global copy) —', 'paywallproject' ); ?></option>
								<?php foreach ( $categories as $cat ) : ?>
									<option value="<?php echo esc_attr( (string) $cat->term_id ); ?>"><?php echo esc_html( $cat->name ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<template data-ppaccess-cat-overrides-template>
							<?php
							$this->render_category_override_row(
								$field_prefix,
								0,
								array(
									'term_id' => 0,
									'heading' => '',
									'subhead' => '',
								),
								$categories
							);
							?>
						</template>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render one flat category override row (heading + subhead for a single box).
	 *
	 * @param string              $field_prefix POST field base name.
	 * @param int                 $index        Row index.
	 * @param array<string,mixed> $row          Flat row: term_id, heading, subhead.
	 * @param array<int,object>   $categories   WP_Term list.
	 */
	private function render_category_override_row( string $field_prefix, int $index, array $row, array $categories ): void {
		$term_id = (int) ( $row['term_id'] ?? 0 );
		$heading = (string) ( $row['heading'] ?? '' );
		$subhead = (string) ( $row['subhead'] ?? '' );
		$base    = $field_prefix . '[' . $index . ']';
		?>
		<div
			class="ppaccess-cat-override-row"
			data-ppaccess-cat-override-row
			style="border:1px solid #dcdcde;border-radius:6px;padding:12px 14px;margin-bottom:8px;background:#fff"
		>
			<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:10px;flex-wrap:wrap">
				<div style="flex:1;min-width:180px">
					<label style="display:block;font-weight:600;margin-bottom:4px;font-size:12px"><?php esc_html_e( 'Category', 'paywallproject' ); ?></label>
					<select
						name="<?php echo esc_attr( $base . '[term_id]' ); ?>"
						data-ppaccess-cat-term
						style="max-width:100%;width:100%"
					>
						<option value=""><?php esc_html_e( '— Select a category —', 'paywallproject' ); ?></option>
						<?php foreach ( $categories as $cat ) : ?>
							<option value="<?php echo esc_attr( (string) $cat->term_id ); ?>" <?php selected( $term_id, (int) $cat->term_id ); ?>>
								<?php echo esc_html( $cat->name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>
				<button
					type="button"
					class="button-link-delete"
					data-ppaccess-cat-override-remove
					style="color:#b32d2e;margin-top:20px"
				><?php esc_html_e( 'Remove', 'paywallproject' ); ?></button>
			</div>
			<label style="display:block;margin-bottom:4px;font-size:12px"><?php esc_html_e( 'Heading', 'paywallproject' ); ?></label>
			<input
				type="text"
				class="large-text"
				name="<?php echo esc_attr( $base . '[heading]' ); ?>"
				value="<?php echo esc_attr( $heading ); ?>"
				placeholder="<?php esc_attr_e( 'Inherit global', 'paywallproject' ); ?>"
				data-ppaccess-cat-field="heading"
				style="margin-bottom:8px;max-width:100%"
			>
			<label style="display:block;margin-bottom:4px;font-size:12px"><?php esc_html_e( 'Subhead', 'paywallproject' ); ?></label>
			<textarea
				class="large-text"
				rows="2"
				name="<?php echo esc_attr( $base . '[subhead]' ); ?>"
				placeholder="<?php esc_attr_e( 'Inherit global', 'paywallproject' ); ?>"
				data-ppaccess-cat-field="subhead"
				style="max-width:100%"
			><?php echo esc_textarea( $subhead ); ?></textarea>
		</div>
		<?php
	}

	/**
	 * Open a numbered section card. Optional helper text shows under the title.
	 *
	 * @param int    $number Section number displayed visually.
	 * @param string $title  Section heading text.
	 * @param string $help   Optional helper/description text shown beneath the heading.
	 */
	private function open_section( int $number, string $title, string $help = '' ): void {
		?>
		<div class="ppaccess-card ppaccess-paywall-section" style="margin-bottom:16px">
			<div style="margin-bottom:14px">
				<h3 style="margin:0;font-size:15px;font-weight:600;color:#1f2937"><?php echo esc_html( $title ); ?></h3>
				<?php if ( '' !== $help ) : ?>
					<p class="description" style="margin:4px 0 0 0"><?php echo esc_html( $help ); ?></p>
				<?php endif; ?>
			</div>
			<div class="ppaccess-section-body">
		<?php
	}

	/**
	 * Close the currently open section card.
	 */
	private function close_section(): void {
		?>
			</div>
		</div>
		<?php
	}

	/**
	 * Format a monetary amount using the site currency formatter.
	 *
	 * @param float  $amount   Amount to format.
	 * @param string $currency ISO currency code.
	 * @return string Formatted money string.
	 */
	private function format_money( float $amount, string $currency ): string {
		/** @var CurrencyFormatter $formatter */
		$formatter = $this->container->get( CurrencyFormatter::class );

		return $formatter->format( $amount, $currency );
	}

	/**
	 * Render the preview using the same template the frontend ships, with a
	 * fake post and decision so admins see the exact card visitors will see.
	 *
	 * Pass $layout_override to force inline/modal regardless of saved setting,
	 * so the page can render both layouts up front and toggle client-side.
	 *
	 * @param string      $variant         'subscribe', 'upgrade' or 'past-due'.
	 * @param Settings    $settings        Site settings instance.
	 * @param string      $preset          Paywall preset slug.
	 * @param string      $fade_color      Fade overlay color hex value.
	 * @param string|null $layout_override Optional layout override ('inline' or 'modal').
	 * @return string Rendered HTML for the preview card.
	 */
	private function render_preview( string $variant, Settings $settings, string $preset, string $fade_color, ?string $layout_override = null ): string {
		$reason = 'upgrade' === $variant ? 'level_cap_exceeded' : 'restriction_match';
		// 'past-due' is passed through as the variant: the builder shows the failed-payment box.

		// Use the most recently published post as a stand-in so things like
		// permalinks and titles in the data array make sense. Fall back to a
		// faux WP_Post if the site has no posts yet.
		$posts = get_posts(
			array(
				'posts_per_page' => 1,
				'post_status'    => 'publish',
				'no_found_rows'  => true,
			)
		);
		if ( ! empty( $posts ) ) {
			$post = $posts[0];
		} else {
			$post              = new \WP_Post( (object) array() );
			$post->ID          = 0;
			$post->post_title  = __( 'Sample article', 'paywallproject' );
			$post->post_status = 'publish';
		}

		$decision = array(
			'action'         => 'block',
			'reason'         => $reason,
			'required_level' => null,
		);

		/** @var PaywallCardDataBuilder $builder */
		$builder = $this->container->get( PaywallCardDataBuilder::class );

		// Pick template based on the chosen layout so the modal preview
		// renders the same shell visitors see (no icon, top "Sign in" link,
		// optional plan tiles + inline checkout mount).
		$layout = $layout_override ?? (string) $settings->get( 'paywall_layout', 'inline' );
		$data   = $builder->build(
			$post,
			$decision,
			array(
				'variant'               => $variant,
				'preset'                => $preset,
				'layout'                => $layout,
				'logged_in'             => 'subscribe' !== $variant,
				'include_register_form' => 'subscribe' === $variant,
				'include_source_post'   => false,
			)
		);
		// Mirror the override into $data so the template's modal-only branches
		// (e.g. $data['modal']['inline_checkout']) reflect the requested view.
		$data['layout'] = $layout;
		$template       = 'modal' === $layout
			? PPACCESS_PLUGIN_DIR . 'templates/paywall-card-modal.php'
			: PPACCESS_PLUGIN_DIR . 'templates/paywall-card.php';

		ob_start();
		try {
			if ( file_exists( $template ) ) {
				include $template;
			}
		} finally {
			$html = (string) ob_get_clean();
		}

		// For the modal preview we strip the fixed-position overlay backdrop —
		// in the real frontend it covers the whole viewport, but in the admin
		// sidebar we want the card to sit inline and visible without obscuring
		// the rest of the page.
		if ( 'modal' === $layout ) {
			$html = preg_replace( '#<div\s+class="ppaccess-paywall-modal-backdrop"[^>]*></div>#', '', (string) $html );
			// Force the modal off its `hidden` + `position:fixed` so the inner card flows in the preview frame.
			$html = (string) str_replace(
				'<div class="ppaccess-paywall-modal',
				'<div data-preview-modal style="position:static" class="ppaccess-paywall-modal',
				(string) $html
			);
			$html = (string) str_replace( ' hidden>', '>', (string) $html );
		}

		// Wrap in a CSS variable holder so the fade-color preview matches the saved value.
		return '<div style="--ppaccess-fade-color:' . esc_attr( $fade_color ) . '">' . $html . '</div>';
	}

	/**
	 * Return the background swatch color for the given preset.
	 *
	 * @param string $preset Preset slug.
	 * @return string CSS hex color string.
	 */
	private function preset_swatch( string $preset ): string {
		return array(
			'default'    => '#ffffff',
			'economist'  => '#fff8f3',
			'wsj'        => '#f6f4ee',
			'minimal'    => '#fafafa',
			'ft-classic' => '#fff1e5',
		)[ $preset ] ?? '#ffffff';
	}

	/**
	 * Return the CSS font-family stack for the given preset.
	 *
	 * @param string $preset Preset slug.
	 * @return string CSS font-family value.
	 */
	private function preset_font( string $preset ): string {
		return array(
			'default'    => 'system-ui, sans-serif',
			'economist'  => 'Georgia, serif',
			'wsj'        => '"Escrow", Georgia, serif',
			'minimal'    => 'system-ui, sans-serif',
			'ft-classic' => '"Financier", Georgia, serif',
		)[ $preset ] ?? 'system-ui, sans-serif';
	}

	/**
	 * Return the button background color for the given preset.
	 *
	 * @param string $preset Preset slug.
	 * @return string CSS hex color string.
	 */
	private function preset_button_bg( string $preset ): string {
		return array(
			'default'    => '#1f2937',
			'economist'  => '#1f3a5f',
			'wsj'        => '#0274be',
			'minimal'    => '#000000',
			'ft-classic' => '#990f3d',
		)[ $preset ] ?? '#1f2937';
	}

	/**
	 * Return the button foreground (text) color for the given preset.
	 *
	 * @param string $preset Preset slug.
	 * @return string CSS hex color string.
	 */
	private function preset_button_fg( string $preset ): string {
		return '#ffffff';
	}

	/**
	 * Return the button border-radius for the given preset.
	 *
	 * @param string $preset Preset slug.
	 * @return string CSS border-radius value.
	 */
	private function preset_radius( string $preset ): string {
		return array(
			'default'    => '6px',
			'economist'  => '0',
			'wsj'        => '2px',
			'minimal'    => '999px',
			'ft-classic' => '0',
		)[ $preset ] ?? '6px';
	}
}
