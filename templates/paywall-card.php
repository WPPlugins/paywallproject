<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are scoped to included template files.
/**
 * Default paywall card template (inline layout).
 *
 * To customize this card in your theme, copy this file to:
 *   wp-content/themes/<your-theme>/paywall-project-access/paywall-card.php
 *
 * Variables available in scope:
 *   $data    array  Built by RestrictionEngine::build_paywall_data().
 *                   Keys: variant ('subscribe'|'upgrade'|'register'), reason, preset,
 *                   layout, heading, subhead, cta_label, cta_url,
 *                   show_login_link, login_url, plans, modal, and
 *                   meter_opt_out (label, post_id, nonce, url) when the reader's
 *                   level lets them continue without upgrading.
 *   $post    WP_Post  The post being gated.
 *   $decision array  The decision returned from decide_with_views().
 *
 * @package PaywallProjectAccess
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$preset    = isset( $data['preset'] ) ? sanitize_html_class( (string) $data['preset'] ) : 'default';
$variant   = isset( $data['variant'] ) ? sanitize_html_class( (string) $data['variant'] ) : 'subscribe';
$has_plans = ! empty( $data['plans'] ) && is_array( $data['plans'] );
$is_register_variant = 'register' === $variant;
$is_register_preview = ! empty( $data['include_register_form'] );
$has_register_form   = $is_register_variant || $is_register_preview;
$email_input_id      = function_exists( 'wp_unique_id' )
	? wp_unique_id( 'ppaccess-paywall-register-email-' )
	: 'ppaccess-paywall-register-email-' . wp_rand( 1000, 9999 );

$ppaccess_settings  = new \PaywallProjectAccess\Support\Settings();
$currency_formatter = new \PaywallProjectAccess\Support\CurrencyFormatter( $ppaccess_settings );
// A padlock tells the reader the door is shut. On a donation site it never is.
$is_donation_wording = \PaywallProjectAccess\Brand\Wording::is_donation( $ppaccess_settings );
$format_price       = static function ( float $amount, string $currency ) use ( $currency_formatter ): string {
	return $currency_formatter->format( $amount, $currency );
};

$custom_colors = isset( $data['custom_colors'] ) && is_array( $data['custom_colors'] ) ? $data['custom_colors'] : array();
$color_style   = '';
$has_colors    = false;
if ( ! empty( $custom_colors['box_bg'] ) )      { $color_style .= '--ppaccess-box-bg:' . $custom_colors['box_bg'] . ';'; $has_colors = true; }
if ( ! empty( $custom_colors['text'] ) )         { $color_style .= '--ppaccess-box-text:' . $custom_colors['text'] . ';'; $has_colors = true; }
if ( ! empty( $custom_colors['button_bg'] ) )    { $color_style .= '--ppaccess-box-button-bg:' . $custom_colors['button_bg'] . ';'; $has_colors = true; }
if ( ! empty( $custom_colors['button_text'] ) )  { $color_style .= '--ppaccess-box-button-text:' . $custom_colors['button_text'] . ';'; $has_colors = true; }
if ( ! empty( $custom_colors['terms_text'] ) )   { $color_style .= '--ppaccess-box-terms-text:' . $custom_colors['terms_text'] . ';'; $has_colors = true; }
?>
<aside class="ppaccess-paywall ppaccess-paywall--<?php echo esc_attr( $variant ); ?><?php echo $is_register_variant ? ' ppaccess-paywall--slideup' : ''; ?> ppaccess-paywall--preset-<?php echo esc_attr( $preset ); ?>"<?php echo $color_style ? ' style="' . esc_attr( $color_style ) . '"' : ''; ?><?php echo $has_colors ? ' data-custom-colors' : ''; ?> data-reason="<?php echo esc_attr( $data['reason'] ); ?>" data-preset="<?php echo esc_attr( $preset ); ?>" data-ppaccess-wall="<?php echo $is_register_variant ? 'free' : 'paid'; ?>" role="region" aria-label="<?php echo esc_attr( $data['heading'] ); ?>">
	<div class="ppaccess-paywall-card">
		<div class="ppaccess-paywall-icon" aria-hidden="true">
			<?php if ( $is_donation_wording ) : ?>
			<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="32" height="32"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"></path></svg>
			<?php else : ?>
			<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="32" height="32"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
			<?php endif; ?>
		</div>
		<h2 class="ppaccess-paywall-heading"><?php echo esc_html( $data['heading'] ); ?></h2>
		<?php if ( '' !== $data['subhead'] ) : ?>
			<p class="ppaccess-paywall-subhead"><?php echo nl2br( esc_html( $data['subhead'] ) ); ?></p>
		<?php endif; ?>
		<?php if ( $has_plans ) : ?>
			<div class="ppaccess-paywall-plans" role="list">
				<?php foreach ( $data['plans'] as $plan ) : ?>
					<div class="ppaccess-paywall-plan" role="listitem">
						<h3 class="ppaccess-paywall-plan-name"><?php echo esc_html( $plan['name'] ); ?></h3>
						<p class="ppaccess-paywall-plan-price">
							<strong><?php echo esc_html( $format_price( (float) $plan['price'], (string) $plan['currency'] ) ); ?></strong>
							<?php if ( $plan['recurring'] ) : ?>
								<span class="ppaccess-paywall-plan-interval">/ <?php echo esc_html( (string) ( $plan['interval_label'] ?? $plan['interval'] ) ); ?></span>
							<?php endif; ?>
						</p>
						<?php
						$plan_desc_plain = array();
						$plan_desc_items = array();
						if ( '' !== (string) $plan['description'] ) {
							$plan_raw_lines = preg_split( '/\r\n|\r|\n/', wp_strip_all_tags( (string) $plan['description'] ) );
							$plan_all_lines = array_values( array_filter( array_map( 'trim', is_array( $plan_raw_lines ) ? $plan_raw_lines : array() ) ) );
							foreach ( $plan_all_lines as $plan_line ) {
								if ( preg_match( '/^[-*]\s+(.+)/', $plan_line, $plan_m ) ) {
									$plan_desc_items[] = $plan_m[1];
								} else {
									$plan_desc_plain[] = $plan_line;
								}
							}
						}
						?>
						<?php foreach ( $plan_desc_plain as $plan_line ) : ?>
							<p class="ppaccess-paywall-plan-description"><?php echo esc_html( $plan_line ); ?></p>
						<?php endforeach; ?>
						<?php if ( ! empty( $plan_desc_items ) ) : ?>
							<ul class="ppaccess-paywall-plan-features">
								<?php foreach ( $plan_desc_items as $plan_item ) : ?>
									<li><?php echo esc_html( $plan_item ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<a class="ppaccess-button ppaccess-paywall-plan-cta" href="<?php echo esc_url( (string) $plan['url'] ); ?>"<?php echo \PaywallProjectAccess\Integrations\Minilytics\Tracker::goal_attributes( 'paywall_plan_select', array( 'plan' => (string) $plan['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in goal_attributes(). ?>><?php esc_html_e( 'Select', 'paywallproject' ); ?></a>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( $has_register_form ) : ?>
			<div class="ppaccess-paywall-register-actions">
				<?php if ( $is_register_preview ) : ?>
					<div class="ppaccess-paywall-register-form" aria-hidden="true">
						<div class="ppaccess-paywall-register-field">
							<label for="<?php echo esc_attr( $email_input_id ); ?>"><?php esc_html_e( 'Email Address', 'paywallproject' ); ?></label>
							<input id="<?php echo esc_attr( $email_input_id ); ?>" type="email" placeholder="<?php esc_attr_e( 'Enter your email', 'paywallproject' ); ?>" disabled>
						</div>
						<button type="button" class="ppaccess-button ppaccess-paywall-cta"><?php echo esc_html( $data['cta_label'] ); ?></button>
						<div class="ppaccess-form-result" aria-hidden="true"></div>
					</div>
				<?php else : ?>
					<form class="ppaccess-form ppaccess-quick-register ppaccess-paywall-register-form" data-quick="1">
						<input type="hidden" name="source_post_id" value="<?php echo esc_attr( (string) ( $post->ID ?? 0 ) ); ?>">
						<?php if ( ! empty( $data['free_registration_level'] ) ) : ?>
						<input type="hidden" name="level" value="<?php echo esc_attr( $data['free_registration_level'] ); ?>">
						<?php endif; ?>
						<div class="ppaccess-paywall-register-field">
							<label for="<?php echo esc_attr( $email_input_id ); ?>"><?php esc_html_e( 'Email Address', 'paywallproject' ); ?></label>
							<input id="<?php echo esc_attr( $email_input_id ); ?>" type="email" name="email" required autocomplete="email" placeholder="<?php esc_attr_e( 'Enter your email', 'paywallproject' ); ?>">
						</div>
						<?php // Widget above the button (a reader shown Turnstile's checkbox sees it before clicking); no reCAPTCHA notice here. ?>
						<?php do_action( 'ppaccess_captcha_fields', 'quick_register', false ); ?>
						<button type="submit" class="ppaccess-button ppaccess-paywall-cta"<?php echo \PaywallProjectAccess\Integrations\Minilytics\Tracker::goal_attributes( 'paywall_register' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in goal_attributes(). ?>><?php echo esc_html( $data['cta_label'] ); ?></button>
						<div class="ppaccess-form-result" role="status" aria-live="polite"></div>
					</form>
				<?php endif; ?>
				<?php if ( ! empty( $data['footer_link_label'] ) && ! empty( $data['footer_link_url'] ) ) : ?>
					<div class="ppaccess-paywall-or" aria-hidden="true"><span><?php esc_html_e( 'or', 'paywallproject' ); ?></span></div>
					<p class="ppaccess-paywall-register-footer">
						<?php if ( '' !== (string) ( $data['footer_note'] ?? '' ) ) : ?>
							<span class="ppaccess-paywall-register-footer-note"><?php echo esc_html( (string) $data['footer_note'] ); ?></span>
						<?php endif; ?>
						<a href="<?php echo esc_url( (string) $data['footer_link_url'] ); ?>"><?php echo esc_html( (string) $data['footer_link_label'] ); ?></a>
					</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( ! $is_register_variant ) : ?>
			<div class="ppaccess-paywall-actions">
				<a class="ppaccess-button ppaccess-paywall-cta" href="<?php echo esc_url( $data['cta_url'] ); ?>"<?php echo \PaywallProjectAccess\Integrations\Minilytics\Tracker::goal_attributes( 'paywall_cta' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in goal_attributes(). ?>><?php echo esc_html( $data['cta_label'] ); ?></a>
				<?php if ( ! empty( $data['addon_offer']['url'] ) ) : ?>
					<?php
					$ppaccess_offer       = $data['addon_offer'];
					$ppaccess_offer_price = $format_price( (float) $ppaccess_offer['price'], (string) $ppaccess_offer['currency'] );
					$ppaccess_offer_label = $ppaccess_offer['recurring']
						/* translators: 1: add-on name, 2: price, 3: billing unit such as "month". */
						? sprintf( __( 'Add %1$s · %2$s/%3$s', 'paywallproject' ), (string) $ppaccess_offer['name'], $ppaccess_offer_price, (string) $ppaccess_offer['interval_label'] )
						/* translators: 1: add-on name, 2: price. */
						: sprintf( __( 'Add %1$s · %2$s', 'paywallproject' ), (string) $ppaccess_offer['name'], $ppaccess_offer_price );
					?>
					<a class="ppaccess-button ppaccess-button--secondary ppaccess-paywall-addon-cta" href="<?php echo esc_url( (string) $ppaccess_offer['url'] ); ?>"><?php echo esc_html( $ppaccess_offer_label ); ?></a>
					<p class="ppaccess-paywall-addon-note"><?php esc_html_e( 'Keeps your current plan.', 'paywallproject' ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $data['show_login_link'] ) ) : ?>
					<p class="ppaccess-paywall-secondary">
						<?php
						printf(
							/* translators: %s: login URL */
							esc_html__( 'Already a subscriber? %s.', 'paywallproject' ),
							'<a href="' . esc_url( $data['login_url'] ) . '">' . esc_html__( 'Log in here', 'paywallproject' ) . '</a>'
						);
						?>
					</p>
				<?php endif; ?>
				<?php if ( ! empty( $data['meter_opt_out']['post_id'] ) ) : ?>
					<form class="ppaccess-paywall-opt-out" method="post" action="<?php echo esc_url( (string) $data['meter_opt_out']['url'] ); ?>">
						<input type="hidden" name="<?php echo esc_attr( \PaywallProjectAccess\Restrictions\MeterOptOut::FIELD ); ?>" value="<?php echo esc_attr( (string) (int) $data['meter_opt_out']['post_id'] ); ?>">
						<input type="hidden" name="<?php echo esc_attr( \PaywallProjectAccess\Restrictions\MeterOptOut::NONCE_FIELD ); ?>" value="<?php echo esc_attr( (string) $data['meter_opt_out']['nonce'] ); ?>">
						<button type="submit" class="ppaccess-paywall-opt-out-button"><?php echo esc_html( (string) $data['meter_opt_out']['label'] ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</div>
</aside>
