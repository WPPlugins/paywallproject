<?php
/**
 * Subscribe and levels shortcodes.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Integrations\Minilytics\Tracker as MinilyticsTracker;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Subscribe and levels shortcodes.
 *
 * @package PaywallProjectAccess
 */
final class SubscribeShortcode {

	/**
	 * Constructor.
	 *
	 * @param LevelRepository        $levels             The level repository.
	 * @param Settings               $settings           The settings service.
	 * @param CheckoutRenderer       $checkout           The checkout renderer.
	 * @param FrontendUrlResolver    $urls               The URL resolver.
	 * @param CurrencyFormatter|null $currency_formatter The currency formatter (optional).
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly Settings $settings,
		private readonly CheckoutRenderer $checkout,
		private readonly FrontendUrlResolver $urls,
		private readonly ?CurrencyFormatter $currency_formatter = null
	) {}

	/**
	 * Display levels grid shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string The rendered grid.
	 */
	public function levels_grid( array $atts = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP shortcode callback signature.
		$levels = array_values( array_filter( $this->levels->all(), static fn( $l ) => ! $l->hidden_from_subscribe && ! $l->addon ) );
		if ( empty( $levels ) ) {
			return '<div class="ppaccess-empty">' . esc_html__( 'No subscription levels are configured yet.', 'paywallproject' ) . '</div>';
		}

		$current_level_id = 0;
		if ( is_user_logged_in() ) {
			$subscriber = Subscriber::for_user( get_current_user_id() );
			if ( $subscriber && in_array( $subscriber->status(), array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_PAST_DUE ), true ) ) {
				$current_level_id = $subscriber->level_id();
			}
		}

		ob_start();
		try {
			echo '<div class="ppaccess-levels-grid">';
			foreach ( $levels as $level ) {
				$is_current = $current_level_id === $level->id;
				$desc_plain = array();
				$desc_items = array();
				if ( '' !== $level->description ) {
					$raw_lines = preg_split( '/\r\n|\r|\n/', wp_strip_all_tags( $level->description ) );
					$all_lines = array_values( array_filter( array_map( 'trim', is_array( $raw_lines ) ? $raw_lines : array() ) ) );
					foreach ( $all_lines as $line ) {
						if ( preg_match( '/^[-*]\s+(.+)/', $line, $m ) ) {
							$desc_items[] = $m[1];
						} else {
							$desc_plain[] = $line;
						}
					}
				}
				?>
				<div class="ppaccess-level-card<?php echo $is_current ? ' ppaccess-level-card--current' : ''; ?>">
					<div class="ppaccess-level-card__header">
						<?php if ( $is_current ) : ?>
							<span class="ppaccess-level-card__badge"><?php esc_html_e( 'Current plan', 'paywallproject' ); ?></span>
						<?php endif; ?>
						<h3><?php echo esc_html( $level->name ); ?></h3>
						<p class="ppaccess-level-price">
							<?php if ( $level->custom_amount_active() ) : ?>
								<?php // "From" is the least a reader can pay, not the suggested amount. ?>
								<?php if ( $level->custom_amount_min > 0 ) : ?>
									<span class="ppaccess-level-from"><?php esc_html_e( 'From', 'paywallproject' ); ?></span>
									<strong><?php echo esc_html( $this->format_money( $level->custom_amount_min, $level->currency ) ); ?></strong>
									<?php if ( $level->recurring ) : ?>
										<span class="ppaccess-level-interval">/ <?php echo esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->interval ) ); ?></span>
									<?php endif; ?>
								<?php else : ?>
									<strong><?php esc_html_e( 'Pay what you want', 'paywallproject' ); ?></strong>
								<?php endif; ?>
							<?php elseif ( $level->price <= 0 ) : ?>
								<strong><?php esc_html_e( 'Free', 'paywallproject' ); ?></strong>
							<?php else : ?>
								<strong><?php echo esc_html( $this->format_money( $level->price, $level->currency ) ); ?></strong>
								<?php if ( $level->recurring ) : ?>
									<span class="ppaccess-level-interval">/ <?php echo esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->interval ) ); ?></span>
								<?php endif; ?>
							<?php endif; ?>
						</p>
					</div>
					<?php $included = IncludedLevels::line( $level ); ?>
					<?php if ( '' !== $included ) : ?>
						<p class="ppaccess-includes-free"><?php echo esc_html( $included ); ?></p>
					<?php endif; ?>
					<?php if ( ! empty( $desc_plain ) ) : ?>
						<?php foreach ( $desc_plain as $line ) : ?>
							<p class="ppaccess-level-description"><?php echo esc_html( $line ); ?></p>
						<?php endforeach; ?>
					<?php endif; ?>
					<?php if ( ! empty( $desc_items ) ) : ?>
						<ul class="ppaccess-level-features">
							<?php foreach ( $desc_items as $item ) : ?>
								<li><?php echo esc_html( $item ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<?php
					// A reader who has a plan swaps it, so the button says so.
					if ( $current_level_id > 0 ) {
						$cta_label = __( 'Switch plan', 'paywallproject' );
					} else {
						// A free level isn't bought (or donated to), it's joined.
						$cta_label = '' !== trim( (string) $level->subscribe_button_label )
							? $level->subscribe_button_label
							: ( $level->price <= 0 && ! $level->custom_amount_active() ? __( 'Sign up', 'paywallproject' ) : __( 'Subscribe', 'paywallproject' ) );
					}
					?>
					<?php if ( $is_current ) : ?>
						<span class="ppaccess-level-card__cta ppaccess-level-card__current" aria-current="true"><?php esc_html_e( 'Current plan', 'paywallproject' ); ?></span>
					<?php else : ?>
						<a class="ppaccess-button ppaccess-level-card__cta" href="<?php echo esc_url( $this->urls->subscribe_level_url( (string) $level->slug ) ); ?>"<?php echo MinilyticsTracker::goal_attributes( 'plan_select', array( 'plan' => (string) $level->name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in goal_attributes(). ?>>
							<?php echo esc_html( $cta_label ); ?>
						</a>
					<?php endif; ?>
				</div>
				<?php
			}
			echo '</div>';
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Subscribe shortcode handler.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string The rendered shortcode.
	 */
	public function subscribe( array $atts = array() ): string {
		$atts           = shortcode_atts(
			array(
				'level'         => '',
				'form_layout'   => '',
				'page_template' => '',
			),
			$atts
		);
		$from_url       = isset( $_GET['ppaccess_level'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only checkout prefill (level/coupon); no state change.
		$slug           = $from_url ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_level'] ) ) : sanitize_key( $atts['level'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only checkout prefill (level/coupon); no state change.
		$prefill_coupon = isset( $_GET['ppaccess_coupon'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_coupon'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only checkout prefill (level/coupon); no state change.
		$level          = '' !== $slug ? $this->levels->find_by_slug( $slug ) : null;

		if ( ! $level || ( $from_url && $level->disable_direct_signup ) ) {
			return $this->levels_grid();
		}
		if ( $level->addon ) {
			$refusal = AddOns::purchase_refusal( get_current_user_id(), $level );
			if ( null !== $refusal ) {
				return $this->render_addon_notice( $level, $refusal );
			}
		}

		$mode           = (string) $this->settings->get( 'stripe_checkout_mode', 'redirect' );
		$layout         = $this->checkout->checkout_form_layout( sanitize_key( (string) $atts['form_layout'] ), (string) $level->checkout_form_layout, $mode );
		$page_template  = $this->checkout->checkout_page_template( sanitize_key( (string) $atts['page_template'] ), (string) $level->checkout_page_template, $mode );
		$logged_in      = is_user_logged_in();
		$source_post_id = $this->urls->source_post_id_from_request();

		// Free levels resolve their template the same way paid ones do, so a
		// site with a designed checkout gets that checkout for every plan.
		// Previously they returned a bare form before this point, which on a
		// standalone-checkout site looked like a different website.
		if ( in_array( $page_template, array( 'full_page', 'standalone', 'standalone_full' ), true ) ) {
			return $this->checkout->render_full_page_checkout( $level, $mode, $layout, $logged_in, $source_post_id, $page_template, $prefill_coupon );
		}

		if ( $level->price <= 0 && ! $level->custom_amount_active() ) {
			return $this->render_free_signup( $level );
		}

		ob_start();
		try {
			?>
		<div class="ppaccess-subscribe ppaccess-subscribe--layout-<?php echo esc_attr( $layout ); ?> ppaccess-subscribe--template-default" data-level="<?php echo esc_attr( $level->slug ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" data-layout="<?php echo esc_attr( $layout ); ?>" data-template="<?php echo esc_attr( $page_template ); ?>">
			<h2><?php echo esc_html( $level->name ); ?></h2>
			<?php $headline_amount = $level->custom_amount_active() ? $level->resolve_amount_cents( null ) / 100 : $level->price; ?>
			<p class="ppaccess-level-price">
				<strong data-ppaccess-amount-due><?php echo esc_html( $this->format_money( (float) $headline_amount, $level->currency ) ); ?></strong>
				<?php if ( $level->recurring ) : ?>
					/ <?php echo esc_html( \PaywallProjectAccess\Support\IntervalLabels::unit( $level->interval ) ); ?>
				<?php endif; ?>
			</p>
			<?php $included = IncludedLevels::line( $level ); ?>
			<?php if ( '' !== $included ) : ?>
				<p class="ppaccess-includes-free"><?php echo esc_html( $included ); ?></p>
			<?php endif; ?>
			<?php $this->checkout->render_subscribe_form( $level, $mode, $layout, $logged_in, $source_post_id, $prefill_coupon ); ?>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Why the reader cannot buy an add-on now, with the one link that helps.
	 *
	 * @param \PaywallProjectAccess\Domain\Level $level   The add-on level.
	 * @param OperationException                 $refusal The purchase rule's answer.
	 * @return string The rendered notice.
	 */
	private function render_addon_notice( $level, OperationException $refusal ): string {
		$account_id = (int) $this->settings->get( 'page_for_account', 0 );
		switch ( $refusal->operation_code() ) {
			case 'ppaccess_addon_sign_in':
				$url   = wp_login_url( $this->urls->subscribe_level_url( (string) $level->slug ) );
				$label = __( 'Sign in', 'paywallproject' );
				break;
			case 'ppaccess_addon_owned':
				$url   = $account_id ? (string) get_permalink( $account_id ) : '';
				$label = __( 'Go to my account', 'paywallproject' );
				break;
			default:
				$url   = $this->urls->subscribe_page_url();
				$label = __( 'See plans', 'paywallproject' );
				break;
		}
		$html = '<div class="ppaccess-subscribe ppaccess-subscribe--addon-notice" data-level="' . esc_attr( (string) $level->slug ) . '" data-addon-refusal="' . esc_attr( $refusal->operation_code() ) . '">'
			. '<h2>' . esc_html( $level->name ) . '</h2>'
			. '<p class="ppaccess-addon-notice">' . esc_html( $refusal->getMessage() ) . '</p>';
		if ( '' !== $url ) {
			$html .= '<p><a class="ppaccess-button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
		}
		return $html . '</div>';
	}

	/**
	 * Render free signup form.
	 *
	 * @param mixed $level The subscription level.
	 * @return string The rendered form.
	 */
	private function render_free_signup( $level ): string {
		$source_post_id = $this->urls->source_post_id_from_request();
		$logged_in      = is_user_logged_in();

		ob_start();
		try {
			?>
		<div class="ppaccess-subscribe ppaccess-subscribe--free" data-level="<?php echo esc_attr( $level->slug ); ?>" data-mode="free">
			<h2><?php echo esc_html( $level->name ); ?></h2>
			<?php if ( '' !== $level->description ) : ?>
				<p class="ppaccess-level-description"><?php echo esc_html( $level->description ); ?></p>
			<?php endif; ?>
			<?php $this->checkout->render_free_signup_form( $level, $logged_in, $source_post_id ); ?>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Format money amount.
	 *
	 * @param float  $amount   The amount.
	 * @param string $currency The currency code.
	 * @return string The formatted amount.
	 */
	private function format_money( float $amount, string $currency ): string {
		return $this->formatter()->format( $amount, $currency );
	}

	/**
	 * Get currency formatter.
	 *
	 * @return CurrencyFormatter The currency formatter.
	 */
	private function formatter(): CurrencyFormatter {
		return $this->currency_formatter ?? new CurrencyFormatter( $this->settings );
	}
}
