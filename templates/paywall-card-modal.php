<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are scoped to included template files.
/**
 * Paywall card template (modal layout).
 *
 * Mounted by restriction-resolver.js into a fixed-position overlay rather
 * than replacing the article container. The article behind it remains
 * readable until JS is ready, at which point CSS locks scrolling.
 *
 * To customize this modal in your theme, copy this file to:
 *   wp-content/themes/<your-theme>/paywall-project-access/paywall-card-modal.php
 *
 * Variables in scope match paywall-card.php.
 *
 * @package PaywallProjectAccess
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$preset            = isset( $data['preset'] ) ? sanitize_html_class( (string) $data['preset'] ) : 'default';
$variant           = isset( $data['variant'] ) ? sanitize_html_class( (string) $data['variant'] ) : 'subscribe';
$has_plans         = ! empty( $data['plans'] ) && is_array( $data['plans'] );
$inline_checkout   = ! empty( $data['modal']['inline_checkout'] );
$first_plan        = $has_plans ? $data['plans'][0] : null;
$inline_form_level = $first_plan['slug'] ?? '';

$currency_formatter = new \PaywallProjectAccess\Support\CurrencyFormatter( new \PaywallProjectAccess\Support\Settings() );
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
<div class="ppaccess-paywall-modal ppaccess-paywall--preset-<?php echo esc_attr( $preset ); ?>"<?php echo $color_style ? ' style="' . esc_attr( $color_style ) . '"' : ''; ?><?php echo $has_colors ? ' data-custom-colors' : ''; ?> role="dialog" aria-modal="true" aria-label="<?php echo esc_attr( $data['heading'] ); ?>" data-trigger="<?php echo esc_attr( (string) ( $data['modal']['trigger'] ?? 'load' ) ); ?>" data-delay="<?php echo esc_attr( (string) (int) ( $data['modal']['delay'] ?? 6 ) ); ?>" data-reason="<?php echo esc_attr( $data['reason'] ); ?>" data-ppaccess-wall="<?php echo 'register' === $variant ? 'free' : 'paid'; ?>" hidden>
	<div class="ppaccess-paywall-modal-backdrop" data-ppaccess-modal-close></div>
	<div class="ppaccess-paywall-modal-card">
		<?php if ( ! empty( $data['show_login_link'] ) ) : ?>
			<p class="ppaccess-paywall-modal-toplink">
				<?php
				printf(
					/* translators: %s: login URL */
					esc_html__( 'Already a subscriber? %s', 'paywallproject' ),
					'<a href="' . esc_url( $data['login_url'] ) . '">' . esc_html__( 'Sign in', 'paywallproject' ) . '</a>'
				);
				?>
			</p>
		<?php endif; ?>

		<h2 class="ppaccess-paywall-heading"><?php echo esc_html( $data['heading'] ); ?></h2>
		<?php if ( '' !== $data['subhead'] ) : ?>
			<p class="ppaccess-paywall-subhead"><?php echo nl2br( esc_html( $data['subhead'] ) ); ?></p>
		<?php endif; ?>

		<?php if ( $has_plans ) : ?>
			<div class="ppaccess-paywall-modal-plans" role="list">
				<?php foreach ( $data['plans'] as $plan ) : ?>
					<a class="ppaccess-paywall-modal-plan" role="listitem" href="<?php echo esc_url( (string) $plan['url'] ); ?>"<?php echo \PaywallProjectAccess\Integrations\Minilytics\Tracker::goal_attributes( 'paywall_plan_select', array( 'plan' => (string) $plan['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in goal_attributes(). ?>>
						<span class="ppaccess-paywall-modal-plan-name"><?php echo esc_html( $plan['name'] ); ?></span>
						<span class="ppaccess-paywall-modal-plan-price"><?php echo esc_html( $format_price( (float) $plan['price'], (string) $plan['currency'] ) ); ?></span>
						<?php if ( $plan['recurring'] ) : ?>
							<span class="ppaccess-paywall-modal-plan-interval"><?php echo esc_html( sprintf( '/ %s', (string) ( $plan['interval_label'] ?? $plan['interval'] ) ) ); ?></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( $inline_checkout && '' !== $inline_form_level ) : ?>
			<div class="ppaccess-paywall-modal-checkout" data-ppaccess-checkout-mount data-level="<?php echo esc_attr( $inline_form_level ); ?>">
				<?php
				// The resolver script swaps in the [ppaccess_subscribe] form for the
				// first selected plan. We just leave a mount point + a graceful
				// fallback link in case JS fails.
				?>
				<a class="ppaccess-button ppaccess-paywall-cta" href="<?php echo esc_url( (string) ( $first_plan['url'] ?? $data['cta_url'] ) ); ?>"<?php echo \PaywallProjectAccess\Integrations\Minilytics\Tracker::goal_attributes( 'paywall_cta' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in goal_attributes(). ?>><?php echo esc_html( $data['cta_label'] ); ?></a>
			</div>
		<?php else : ?>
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
			</div>
		<?php endif; ?>
		<?php if ( ! empty( $data['meter_opt_out']['post_id'] ) ) : ?>
			<form class="ppaccess-paywall-opt-out" method="post" action="<?php echo esc_url( (string) $data['meter_opt_out']['url'] ); ?>">
				<input type="hidden" name="<?php echo esc_attr( \PaywallProjectAccess\Restrictions\MeterOptOut::FIELD ); ?>" value="<?php echo esc_attr( (string) (int) $data['meter_opt_out']['post_id'] ); ?>">
				<input type="hidden" name="<?php echo esc_attr( \PaywallProjectAccess\Restrictions\MeterOptOut::NONCE_FIELD ); ?>" value="<?php echo esc_attr( (string) $data['meter_opt_out']['nonce'] ); ?>">
				<button type="submit" class="ppaccess-paywall-opt-out-button"><?php echo esc_html( (string) $data['meter_opt_out']['label'] ); ?></button>
			</form>
		<?php endif; ?>
	</div>
</div>
