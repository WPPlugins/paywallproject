<?php
/**
 * Account shortcode renderer.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Rss\SubscriberFeed;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\ScriptTranslations;
use PaywallProjectAccess\Support\Settings;

/**
 * Account shortcode renderer.
 *
 * @package PaywallProjectAccess
 */
final class AccountShortcode {

	/**
	 * Constructor.
	 *
	 * @param LevelRepository         $levels             The level repository.
	 * @param Settings                $settings           The settings service.
	 * @param SubscriberFeed          $feed               The subscriber feed service.
	 * @param CurrencyFormatter|null  $currency_formatter The currency formatter (optional).
	 * @param ArticleGiftService|null $article_gifts      The gift-article service (optional).
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly Settings $settings,
		private readonly SubscriberFeed $feed,
		private readonly ?CurrencyFormatter $currency_formatter = null,
		private readonly ?ArticleGiftService $article_gifts = null
	) {}

	/**
	 * Account shortcode handler.
	 *
	 * @param array       $atts    Shortcode attributes.
	 * @param string|null $content Inner shortcode content (nested shortcodes).
	 * @return string The rendered account page.
	 */
	public function account( array $atts = array(), ?string $content = null ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $atts required by WP shortcode callback signature.
		// Password-reset landing (reached from the emailed link) renders even for
		// signed-out visitors; the forgot form is a signed-out view as well.
		$ppaccess_action = isset( $_GET['ppaccess_action'] ) ? sanitize_key( wp_unslash( $_GET['ppaccess_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view routing, no state change.
		if ( 'resetpass' === $ppaccess_action ) {
			return $this->render_reset_password();
		}
		if ( ! is_user_logged_in() ) {
			if ( 'forgot' === $ppaccess_action ) {
				return $this->render_forgot_form();
			}
			return $this->render_login_gate();
		}
		$user_id    = get_current_user_id();
		$user       = get_user_by( 'id', $user_id );
		$subscriber = Subscriber::for_user( $user_id );

		// Check group role before requiring a subscriber record.
		$group             = GroupAccount::for_user( $user_id );
		$user_group_role   = $group ? (string) get_user_meta( $user_id, GroupAccount::USER_META_ROLE, true ) : '';
		$user_group_status = $group ? (string) get_user_meta( $user_id, GroupAccount::USER_META_STATUS, true ) : '';

		$is_group_member = $group
			&& GroupAccount::ROLE_MEMBER === $user_group_role
			&& GroupAccount::MEMBER_STATUS_ACTIVE === $user_group_status;

		$is_group_owner = $group
			&& GroupAccount::ROLE_OWNER === $user_group_role;

		// Group owners without a subscriber record: show group management only.
		if ( $is_group_owner && ! $subscriber ) {
			return $this->render_group_only_account( $user_id, $user, $content );
		}

		// Former group member with no subscription of their own — show a clear
		// inactive message. The removed-member meta can linger after someone
		// leaves a group, so only surface this when they have no subscriber
		// record at all; anyone with their own subscription (active or lapsed)
		// should see their normal account page instead.
		$former_member_status = (string) get_user_meta( $user_id, GroupAccount::USER_META_STATUS, true );
		if ( ! $group && GroupAccount::MEMBER_STATUS_REMOVED === $former_member_status && ! $subscriber ) {
			return '<div class="ppaccess-account"><p>' . esc_html__( 'Your group membership has ended. Please subscribe to regain access.', 'paywallproject' ) . '</p></div>';
		}

		if ( ! $subscriber ) {
			return '';
		}

		$level  = $subscriber->level_id() ? $this->levels->find( $subscriber->level_id() ) : null;
		$status = $subscriber->status() ? $subscriber->status() : 'expired';

		// Group members: skip subscription UI entirely and jump straight to the group section.
		if ( $is_group_member ) {
			return $this->render_group_only_account( $user_id, $user, $content );
		}

		$management_url      = (string) apply_filters( 'ppaccess_subscription_management_url', '', $user_id, $subscriber, $level );
		$is_external_managed = (bool) apply_filters( 'ppaccess_subscription_is_external', '' !== $management_url, $user_id, $subscriber );
		$show_billing_portal = ! $is_external_managed && 1 === (int) $this->settings->get( 'stripe_customer_portal', 0 ) && '' !== $subscriber->customer_id();

		// Determine subscription type.
		$is_recurring     = '' !== $subscriber->subscription_id();
		$is_non_recurring = ! $is_recurring;
		$is_canceled      = Subscriber::STATUS_CANCELED === $status;
		$is_free          = $level && $level->price <= 0;

		// Subscribe page URL for "Start New Subscription".
		$subscribe_page_id  = (int) $this->settings->get( 'page_for_subscribe', 0 );
		$subscribe_page_url = $subscribe_page_id ? (string) get_permalink( $subscribe_page_id ) : home_url( '/' );

		// Show resume/renew only when meaningful. "Resume" un-cancels a live Stripe
		// subscription (cancel_at_period_end=false), which only works while Stripe
		// still considers it active — i.e. pending_cancel. An expired recurring
		// subscriber's Stripe subscription has actually finished canceling by then
		// (Stripe subscriptions are terminal once canceled — there's nothing left
		// to un-cancel), so offering "Resume" there always fails at Stripe. Treat
		// it the same as a canceled subscriber and offer a fresh subscription
		// instead.
		$show_resume       = Subscriber::STATUS_PENDING_CANCEL === $status && $is_recurring;
		$show_renew        = in_array( $status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_EXPIRED ), true ) && $is_non_recurring && ! $is_free;
		$show_upgrade      = $is_free && ! $is_canceled;
		$is_pending_cancel = Subscriber::STATUS_PENDING_CANCEL === $status;
		// A subscription the user can currently use (and therefore cancel). Expired /
		// canceled records have no active access, so cancel must not be offered.
		// Trialing counts as active access (mirrors Subscriber::is_active) so the
		// card shows the plan instead of a contradictory "No active subscription".
		$has_active_sub = in_array( $status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_PAST_DUE ), true );
		$show_cancel    = $has_active_sub && ! $is_free && ! $is_pending_cancel;
		$show_new_sub   = $is_canceled || ( Subscriber::STATUS_EXPIRED === $status && $is_recurring );
		// Offered to one-time subscribers too. The button is a plain link to the
		// subscribe page, which they can already reach from the menu, and the
		// checkout behind it already handles them: with no Stripe subscription id
		// preview_plan_change() returns fresh_checkout, so they get a normal
		// checkout with any Stripe credit netted off. Requiring a recurring plan
		// only hid a route that already worked.
		$show_change_plan = $level
			&& ! $is_free
			&& in_array( $status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ), true );
		if ( $is_external_managed ) {
			// WooCommerce (and future external gateways) own cancellation,
			// resumption, plan changes, and billing. The account page offers one
			// neutral management link instead of Stripe actions.
			$show_resume         = false;
			$show_renew          = false;
			$show_upgrade        = false;
			$show_new_sub        = false;
			$show_change_plan    = false;
			$show_cancel         = false;
			$show_billing_portal = false;
		}

		// Present trialing as Active to the subscriber. A "trialing" state can be
		// produced as a side effect of an admin adjusting the expiration date
		// (which creates a Stripe trial); surfacing "Trialing" would confuse the
		// subscriber, so the badge and label mirror an active subscription.
		$display_status   = ( Subscriber::STATUS_TRIALING === $status ) ? Subscriber::STATUS_ACTIVE : $status;
		$status_labels    = array(
			Subscriber::STATUS_ACTIVE         => _x( 'Active', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_PENDING_CANCEL => _x( 'Pending cancel', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_PAST_DUE       => _x( 'Past due', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_CANCELED       => _x( 'Canceled', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_EXPIRED        => _x( 'Expired', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_PENDING        => _x( 'Pending confirmation', 'account page plan status', 'paywallproject' ),
		);
		$status_label     = $status_labels[ $display_status ] ?? ucwords( str_replace( '_', ' ', $display_status ) );
		$expires_statuses = array( Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_CANCELED, Subscriber::STATUS_EXPIRED );
		$expires_val      = $subscriber->expires_at();
		$show_expiry      = $expires_val > 0 || ! in_array( $status, array( Subscriber::STATUS_EXPIRED, Subscriber::STATUS_CANCELED ), true );
		$date_label       = ( $is_non_recurring || in_array( $status, $expires_statuses, true ) )
			? __( 'Expires', 'paywallproject' )
			: __( 'Renews', 'paywallproject' );
		$show_management  = $is_external_managed && '' !== $management_url;
		$has_actions      = $show_management || $show_resume || $show_renew || $show_upgrade || $show_new_sub || $show_change_plan || $show_billing_portal;
		$inactive_note    = Subscriber::STATUS_CANCELED === $status
			? __( 'Your subscription was canceled.', 'paywallproject' )
			: __( 'Your subscription has expired.', 'paywallproject' );

		// Collect the subscription actions once so the same buttons can sit in
		// either hero variant.
		$actions = array();
		if ( $show_resume ) {
			$actions[] = array(
				'action' => 'resume',
				'label'  => __( 'Resume', 'paywallproject' ),
			);
		}
		if ( $show_renew ) {
			$actions[] = array(
				'url'   => $level ? add_query_arg( 'ppaccess_level', $level->slug, $subscribe_page_url ) : $subscribe_page_url,
				'label' => __( 'Renew subscription', 'paywallproject' ),
			);
		}
		if ( $show_upgrade ) {
			$actions[] = array(
				'url'   => $subscribe_page_url,
				'label' => __( 'Upgrade', 'paywallproject' ),
			);
		}
		if ( $show_new_sub ) {
			$actions[] = array(
				'url'   => $subscribe_page_url,
				'label' => __( 'Start new subscription', 'paywallproject' ),
			);
		}
		if ( $show_change_plan ) {
			$actions[] = array(
				'url'   => $subscribe_page_url,
				'label' => __( 'Change plan', 'paywallproject' ),
			);
		}
		if ( $show_billing_portal ) {
			$actions[] = array(
				'action' => 'update-card',
				'label'  => __( 'Update payment method', 'paywallproject' ),
			);
		}
		if ( $show_management ) {
			$actions[] = array(
				'url'   => $management_url,
				'label' => __( 'Manage subscription', 'paywallproject' ),
			);
		}

		ob_start();
		try {
			?>
			<header class="ppaccess-account-header">
				<h2><?php esc_html_e( 'My account', 'paywallproject' ); ?></h2>
				<p class="ppaccess-account-sub"><?php esc_html_e( 'Manage your subscription and personal details.', 'paywallproject' ); ?></p>
			</header>

			<section class="ppaccess-account-card ppaccess-sub-card<?php echo $has_active_sub ? '' : ' ppaccess-sub-card--inactive'; ?>">
				<div class="ppaccess-sub-card-head">
					<span class="ppaccess-sub-card-eyebrow"><?php echo esc_html( $has_active_sub ? __( 'Your plan', 'paywallproject' ) : __( 'Subscription', 'paywallproject' ) ); ?></span>
					<span class="ppaccess-status-badge ppaccess-status-<?php echo esc_attr( $display_status ); ?>"><?php echo esc_html( $status_label ); ?></span>
				</div>
				<?php if ( $has_active_sub ) : ?>
					<p class="ppaccess-sub-plan"><?php echo esc_html( $level ? $level->name : __( 'Subscription', 'paywallproject' ) ); ?></p>
					<?php if ( $level && $level->recurring ) : ?>
						<p class="ppaccess-sub-plan-billing">
							<?php if ( ! $level->custom_amount_active() ) : ?>
								<span><?php echo esc_html( $this->formatter()->format( $level->price, $level->currency ) ); ?></span>
								<span class="ppaccess-sub-plan-billing-separator" aria-hidden="true">&middot;</span>
							<?php endif; ?>
							<span><?php echo esc_html( self::billing_cadence_label( $level ) ); ?></span>
							<?php if ( $show_billing_portal ) : ?>
								<span class="ppaccess-sub-plan-billing-history">
									<span class="ppaccess-sub-plan-billing-separator" aria-hidden="true">&middot;</span>
									<?php $this->print_billing_history_link(); ?>
								</span>
							<?php endif; ?>
						</p>
					<?php elseif ( $show_billing_portal ) : ?>
						<p class="ppaccess-sub-plan-billing">
							<?php $this->print_billing_history_link(); ?>
						</p>
					<?php endif; ?>
					<?php if ( $is_pending_cancel ) : ?>
						<p class="ppaccess-sub-note"><?php esc_html_e( 'Your subscription is set to cancel at the end of the current billing period.', 'paywallproject' ); ?></p>
					<?php endif; ?>
					<?php if ( Subscriber::STATUS_PAST_DUE === $status ) : ?>
						<p class="ppaccess-sub-note ppaccess-sub-note--warn"><?php esc_html_e( 'Your last payment failed. Please update your payment method to restore access.', 'paywallproject' ); ?></p>
					<?php endif; ?>
					<?php if ( $show_expiry || $has_actions ) : ?>
						<div class="ppaccess-sub-card-footer">
							<?php if ( $show_expiry ) : ?>
								<div class="ppaccess-sub-meta">
									<div class="ppaccess-sub-meta-item">
										<span class="ppaccess-sub-meta-label"><?php echo esc_html( $date_label ); ?></span>
										<span class="ppaccess-sub-meta-value"><?php echo $expires_val ? esc_html( wp_date( get_option( 'date_format' ), $expires_val ) ) : esc_html__( 'Never', 'paywallproject' ); ?></span>
									</div>
								</div>
							<?php endif; ?>
							<?php if ( $has_actions ) : ?>
								<div class="ppaccess-sub-card-actions"><?php $this->print_action_buttons( $actions ); ?></div>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				<?php else : ?>
					<p class="ppaccess-sub-plan"><?php esc_html_e( 'No active subscription', 'paywallproject' ); ?></p>
					<p class="ppaccess-sub-note"><?php echo esc_html( $inactive_note ); ?></p>
					<?php if ( $has_actions ) : ?>
						<div class="ppaccess-sub-card-actions"><?php $this->print_action_buttons( $actions ); ?></div>
					<?php endif; ?>
				<?php endif; ?>
			</section>
			<?php
		} finally {
			$subscription_card = (string) ob_get_clean();
		}

		$html  = '<div class="ppaccess-account">';
		$html .= $subscription_card;
		$html .= $this->render_profile_card( $user_id, $user );
		$html .= $this->render_feed_card( $user_id );
		$html .= $this->render_gifts_card( $user_id );
		$html .= $this->render_integration_cards( $user_id );
		$html .= $this->render_extra_content_card( $content );
		$html .= '<div class="ppaccess-form-result" role="status" aria-live="polite"></div>';
		$html .= $this->render_account_footer( $show_cancel );
		if ( $show_cancel ) {
			$html .= $this->render_cancel_modal();
		}
		$html .= '</div>';

		// Append group account section if this user has a group.
		return $html . $this->render_group_section( $user_id );
	}

	/**
	 * Account page for a group owner without a subscriber record, or a group
	 * member: profile, extra content and footer, then the group section.
	 *
	 * @param int            $user_id Current user ID.
	 * @param \WP_User|false $user    Current user object.
	 * @param string|null    $content Inner shortcode content.
	 * @return string HTML.
	 */
	private function render_group_only_account( int $user_id, $user, ?string $content ): string {
		$html  = '<div class="ppaccess-account">';
		$html .= '<header class="ppaccess-account-header"><h2>' . esc_html__( 'My account', 'paywallproject' ) . '</h2></header>';
		$html .= $this->render_profile_card( $user_id, $user );
		$html .= $this->render_extra_content_card( $content );
		$html .= '<div class="ppaccess-form-result" role="status" aria-live="polite"></div>';
		$html .= $this->render_account_footer();
		$html .= '</div>';

		return $html . $this->render_group_section( $user_id );
	}

	/**
	 * Cards added by integrations (e.g. Newsletter Glue preferences), captured
	 * from the ppaccess_account_cards action.
	 *
	 * @param int $user_id Current user ID.
	 * @return string HTML.
	 */
	private function render_integration_cards( int $user_id ): string {
		ob_start();
		try {
			/**
			 * Fires after the built-in account cards, for integrations that add
			 * their own (e.g. Newsletter Glue preferences). Echo a
			 * `<section class="ppaccess-account-card">`.
			 *
			 * @param int $user_id Current user ID.
			 */
			do_action( 'ppaccess_account_cards', $user_id );
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Print the subscription card's action buttons. The first is the primary
	 * (solid) action; later ones render as secondary (ghost) actions via CSS.
	 *
	 * @param array<int,array{label:string,url?:string,action?:string}> $actions Link (url) or button (action) entries.
	 * @return void
	 */
	private function print_action_buttons( array $actions ): void {
		foreach ( $actions as $action ) {
			if ( isset( $action['url'] ) ) {
				echo '<a href="' . esc_url( $action['url'] ) . '" class="ppaccess-button">' . esc_html( $action['label'] ) . '</a>';
			} else {
				echo '<button type="button" class="ppaccess-button" data-ppaccess-account-action="' . esc_attr( (string) ( $action['action'] ?? '' ) ) . '">' . esc_html( $action['label'] ) . '</button>';
			}
		}
	}

	/**
	 * Print the small "Billing history" link on the plan card. It opens the
	 * same Stripe customer portal as "Update payment method" (via the shared
	 * account-action handler), where past invoices and receipts are listed.
	 */
	private function print_billing_history_link(): void {
		echo '<a href="#" class="ppaccess-sub-billing-history-link" data-ppaccess-account-action="update-card">'
			. esc_html__( 'Billing history', 'paywallproject' )
			. '<svg aria-hidden="true" focusable="false" viewBox="0 0 12 12" width="11" height="11" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M4 2h6v6M10 2 3 9"/></svg>'
			. '</a>';
	}

	/**
	 * Build the customer-facing billing cadence for a recurring level.
	 *
	 * @param Level $level Subscription level.
	 * @return string Billing cadence label.
	 */
	public static function billing_cadence_label( Level $level ): string {
		$interval_count = max( 1, $level->interval_count );
		$interval       = sanitize_key( $level->interval );

		if ( 1 === $interval_count ) {
			return match ( $interval ) {
				'day'   => __( 'Billed daily', 'paywallproject' ),
				'week'  => __( 'Billed weekly', 'paywallproject' ),
				'year'  => __( 'Billed annually', 'paywallproject' ),
				default => __( 'Billed monthly', 'paywallproject' ),
			};
		}

		$unit = match ( $interval ) {
			'day'   => __( 'days', 'paywallproject' ),
			'week'  => __( 'weeks', 'paywallproject' ),
			'year'  => __( 'years', 'paywallproject' ),
			default => __( 'months', 'paywallproject' ),
		};

		return sprintf(
			/* translators: 1: billing interval count, 2: billing interval unit. */
			__( 'Billed every %1$d %2$s', 'paywallproject' ),
			$interval_count,
			$unit
		);
	}

	/**
	 * Get the configured currency formatter.
	 *
	 * @return CurrencyFormatter Currency formatter.
	 */
	private function formatter(): CurrencyFormatter {
		return $this->currency_formatter ?? new CurrencyFormatter( $this->settings );
	}

	/**
	 * Wrap arbitrary shortcode content in a styled account card, identical to the
	 * Profile card container. Returns an empty string when $content is absent so
	 * callers that pass null produce no output.
	 *
	 * @param string|null $content Inner shortcode content (may include nested shortcodes).
	 * @return string HTML or empty string.
	 */
	private function render_extra_content_card( ?string $content ): string {
		if ( ! $content || '' === trim( $content ) ) {
			return '';
		}
		return '<section class="ppaccess-account-card">' . do_shortcode( $content ) . '</section>';
	}

	/**
	 * Login shortcode handler ([ppaccess_login]).
	 *
	 * Renders the same polished signed-out experience as the account page — the
	 * login card plus the forgot/reset-password views routed by ppaccess_action —
	 * so [ppaccess_login] matches [ppaccess_account]. Signed-in visitors get a
	 * short "already signed in" card instead of a pointless login form.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string The rendered form.
	 */
	public function login( array $atts = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- required by WP shortcode callback signature.
		$ppaccess_action = isset( $_GET['ppaccess_action'] ) ? sanitize_key( wp_unslash( $_GET['ppaccess_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view routing, no state change.
		if ( 'resetpass' === $ppaccess_action ) {
			return $this->render_reset_password();
		}
		if ( is_user_logged_in() ) {
			return $this->render_signed_in_notice();
		}
		if ( 'forgot' === $ppaccess_action ) {
			return $this->render_forgot_form();
		}
		// Honor an explicit same-site redirect (e.g. the paywall "Log in here" link
		// passes the gated article as ppaccess_redirect) so the reader is returned
		// there after signing in. Off-site targets are rejected.
		$redirect_arg = isset( $_GET['ppaccess_redirect'] ) ? esc_url_raw( wp_unslash( (string) $_GET['ppaccess_redirect'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect target, validated same-site below.
		$redirect_arg = '' !== $redirect_arg ? (string) wp_validate_redirect( $redirect_arg, '' ) : '';
		if ( '' !== $redirect_arg ) {
			return $this->render_login_gate( $redirect_arg );
		}
		// Prefer the configured account page as the post-login destination so a
		// dedicated login page doesn't simply reload itself. The nag_loc and
		// login_redirect settings still take precedence via ppaccess_login_redirect.
		$account_page_id  = (int) $this->settings->get( 'page_for_account', 0 );
		$account_page_url = $account_page_id ? (string) get_permalink( $account_page_id ) : '';
		return $this->render_login_gate( $account_page_url );
	}

	/**
	 * Render a short "already signed in" card for [ppaccess_login] when the
	 * visitor is logged in (a login form would be meaningless to them).
	 *
	 * @return string HTML.
	 */
	private function render_signed_in_notice(): string {
		$account_page_id  = (int) $this->settings->get( 'page_for_account', 0 );
		$account_page_url = $account_page_id ? (string) get_permalink( $account_page_id ) : '';
		ob_start();
		try {
			?>
		<div class="ppaccess-account ppaccess-account--signedout">
			<header class="ppaccess-account-header">
				<h2><?php esc_html_e( 'My account', 'paywallproject' ); ?></h2>
			</header>
			<section class="ppaccess-account-card">
				<p class="ppaccess-auth-text"><?php esc_html_e( 'You’re already signed in.', 'paywallproject' ); ?></p>
				<div class="ppaccess-login-actions">
					<?php if ( '' !== $account_page_url ) : ?>
						<a class="ppaccess-button ppaccess-login-submit" href="<?php echo esc_url( $account_page_url ); ?>"><?php esc_html_e( 'Go to my account', 'paywallproject' ); ?></a>
					<?php endif; ?>
					<a class="ppaccess-login-forgot" href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>"><?php esc_html_e( 'Sign out', 'paywallproject' ); ?></a>
				</div>
			</section>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the signed-out account page: a login card matching the account
	 * layout. Reuses the #ppaccess-login-form id so the existing login JS
	 * (bindForm → /public/login) handles submission.
	 *
	 * @param string $login_redirect Post-login redirect URL; defaults to the
	 *                               current page when empty.
	 * @return string HTML.
	 */
	private function render_login_gate( string $login_redirect = '' ): string {
		$current = get_permalink();
		if ( ! $current ) {
			$current = home_url( '/' );
		}
		if ( '' === $login_redirect ) {
			$login_redirect = $current;
		}
		$notice = isset( $_GET['ppaccess_notice'] ) ? sanitize_key( wp_unslash( $_GET['ppaccess_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag.
		ob_start();
		try {
			?>
		<div class="ppaccess-account ppaccess-account--signedout">
			<header class="ppaccess-account-header">
				<h2><?php esc_html_e( 'My account', 'paywallproject' ); ?></h2>
				<p class="ppaccess-account-sub"><?php esc_html_e( 'Sign in to manage your subscription and account details.', 'paywallproject' ); ?></p>
			</header>
			<section class="ppaccess-account-card">
				<?php if ( 'password-reset' === $notice ) : ?>
					<p class="ppaccess-auth-notice"><?php esc_html_e( 'Your password has been reset. Please sign in with your new password.', 'paywallproject' ); ?></p>
				<?php endif; ?>
				<h3 class="ppaccess-account-card-title"><?php esc_html_e( 'Sign in', 'paywallproject' ); ?></h3>
				<form id="ppaccess-login-form" class="ppaccess-login-form">
					<input type="hidden" name="redirect" value="<?php echo esc_url( $login_redirect ); ?>">
					<div class="ppaccess-form-grid">
						<div class="ppaccess-form-field ppaccess-full">
							<label for="ppaccess-login-email"><?php esc_html_e( 'Email or username', 'paywallproject' ); ?></label>
							<input id="ppaccess-login-email" type="text" name="email" class="ppaccess-input" autocomplete="username" required>
						</div>
						<div class="ppaccess-form-field ppaccess-full">
							<label for="ppaccess-login-password"><?php esc_html_e( 'Password', 'paywallproject' ); ?></label>
							<input id="ppaccess-login-password" type="password" name="password" class="ppaccess-input" autocomplete="current-password" required>
						</div>
					</div>
					<div class="ppaccess-login-actions">
						<button type="submit" class="ppaccess-button ppaccess-login-submit"><?php esc_html_e( 'Sign in', 'paywallproject' ); ?></button>
						<a class="ppaccess-login-forgot" href="<?php echo esc_url( add_query_arg( 'ppaccess_action', 'forgot', $current ) ); ?>"><?php esc_html_e( 'Forgot password?', 'paywallproject' ); ?></a>
					</div>
					<div class="ppaccess-form-result" role="status" aria-live="polite"></div>
				</form>
			</section>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the "forgot password" request card (signed-out). Submits to
	 * /public/lost-password via the shared bindForm handler; passes the current
	 * page so the emailed reset link returns here.
	 *
	 * @return string HTML.
	 */
	private function render_forgot_form(): string {
		$page = get_permalink();
		if ( ! $page ) {
			$page = home_url( '/' );
		}
		ob_start();
		try {
			?>
		<div class="ppaccess-account ppaccess-account--signedout">
			<header class="ppaccess-account-header">
				<h2><?php esc_html_e( 'Reset password', 'paywallproject' ); ?></h2>
				<p class="ppaccess-account-sub"><?php esc_html_e( 'Enter your email and we’ll send you a link to reset your password.', 'paywallproject' ); ?></p>
			</header>
			<section class="ppaccess-account-card">
				<h3 class="ppaccess-account-card-title"><?php esc_html_e( 'Forgot password', 'paywallproject' ); ?></h3>
				<form id="ppaccess-lostpassword-form" class="ppaccess-login-form">
					<input type="hidden" name="page" value="<?php echo esc_url( $page ); ?>">
					<div class="ppaccess-form-grid">
						<div class="ppaccess-form-field ppaccess-full">
							<label for="ppaccess-forgot-email"><?php esc_html_e( 'Email address', 'paywallproject' ); ?></label>
							<input id="ppaccess-forgot-email" type="email" name="email" class="ppaccess-input" autocomplete="email" required>
						</div>
					</div>
					<div class="ppaccess-login-actions">
						<button type="submit" class="ppaccess-button ppaccess-login-submit"><?php esc_html_e( 'Send reset link', 'paywallproject' ); ?></button>
						<a class="ppaccess-login-forgot" href="<?php echo esc_url( $page ); ?>"><?php esc_html_e( 'Back to sign in', 'paywallproject' ); ?></a>
					</div>
					<div class="ppaccess-form-result" role="status" aria-live="polite"></div>
				</form>
			</section>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the "choose a new password" card reached from the emailed link.
	 * Validates the WordPress reset key; on failure shows an expired-link card
	 * with a link to request a new one. Submits to /public/reset-password.
	 *
	 * @return string HTML.
	 */
	private function render_reset_password(): string {
		$page = get_permalink();
		if ( ! $page ) {
			$page = home_url( '/' );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- key is validated by check_password_reset_key() below.
		$login = isset( $_GET['login'] ) ? sanitize_user( wp_unslash( $_GET['login'] ) ) : '';
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$user = ( '' !== $login && '' !== $key ) ? check_password_reset_key( $key, $login ) : new \WP_Error( 'ppaccess_reset_missing' );
		ob_start();
		try {
			?>
		<div class="ppaccess-account ppaccess-account--signedout">
			<header class="ppaccess-account-header">
				<h2><?php esc_html_e( 'Reset password', 'paywallproject' ); ?></h2>
			</header>
			<section class="ppaccess-account-card">
			<?php if ( is_wp_error( $user ) ) : ?>
				<h3 class="ppaccess-account-card-title"><?php esc_html_e( 'Link expired', 'paywallproject' ); ?></h3>
				<p class="ppaccess-auth-text"><?php esc_html_e( 'This password reset link is invalid or has expired. Request a new one to continue.', 'paywallproject' ); ?></p>
				<div class="ppaccess-login-actions">
					<a class="ppaccess-button ppaccess-login-submit" href="<?php echo esc_url( add_query_arg( 'ppaccess_action', 'forgot', $page ) ); ?>"><?php esc_html_e( 'Request a new link', 'paywallproject' ); ?></a>
				</div>
			<?php else : ?>
				<h3 class="ppaccess-account-card-title"><?php esc_html_e( 'Choose a new password', 'paywallproject' ); ?></h3>
				<form id="ppaccess-resetpass-form" class="ppaccess-login-form">
					<input type="hidden" name="page" value="<?php echo esc_url( $page ); ?>">
					<input type="hidden" name="login" value="<?php echo esc_attr( $login ); ?>">
					<input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>">
					<div class="ppaccess-form-grid">
						<div class="ppaccess-form-field ppaccess-full">
							<label for="ppaccess-reset-new"><?php esc_html_e( 'New password', 'paywallproject' ); ?></label>
							<input id="ppaccess-reset-new" type="password" name="new_password" class="ppaccess-input" autocomplete="new-password" required>
						</div>
						<div class="ppaccess-form-field ppaccess-full">
							<label for="ppaccess-reset-confirm"><?php esc_html_e( 'Confirm new password', 'paywallproject' ); ?></label>
							<input id="ppaccess-reset-confirm" type="password" name="confirm_password" class="ppaccess-input" autocomplete="new-password" required>
						</div>
					</div>
					<div class="ppaccess-login-actions">
						<button type="submit" class="ppaccess-button ppaccess-login-submit"><?php esc_html_e( 'Save new password', 'paywallproject' ); ?></button>
						<a class="ppaccess-login-forgot" href="<?php echo esc_url( $page ); ?>"><?php esc_html_e( 'Back to sign in', 'paywallproject' ); ?></a>
					</div>
					<div class="ppaccess-form-result" role="status" aria-live="polite"></div>
				</form>
			<?php endif; ?>
			</section>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the editable profile card: name, email, and optional new-password
	 * fields. Blank password fields leave the password unchanged; saving is
	 * handled by the single update-profile account action.
	 *
	 * @param int            $user_id Current user ID.
	 * @param \WP_User|false $user    Current user object.
	 * @return string HTML.
	 */
	private function render_profile_card( int $user_id, $user ): string {
		$first = (string) get_user_meta( $user_id, 'first_name', true );
		$last  = (string) get_user_meta( $user_id, 'last_name', true );
		$email = $user ? (string) $user->user_email : '';
		$photo = ( new ProfilePhoto() )->url( $user_id );
		ob_start();
		try {
			?>
		<section class="ppaccess-account-card">
			<h3 class="ppaccess-account-card-title"><?php esc_html_e( 'Profile', 'paywallproject' ); ?></h3>
			<div class="ppaccess-profile-photo" data-ppaccess-profile-photo>
				<div class="ppaccess-profile-photo-avatar" aria-hidden="true">
					<img class="ppaccess-profile-photo-img" alt=""<?php echo '' !== $photo ? ' src="' . esc_url( $photo ) . '"' : ' hidden'; ?>>
					<span class="ppaccess-profile-photo-initials"<?php echo '' !== $photo ? ' hidden' : ''; ?>><?php echo esc_html( ProfilePhoto::initials( $first, $last, $email ) ); ?></span>
				</div>
				<div class="ppaccess-profile-photo-body">
					<div class="ppaccess-profile-photo-actions">
						<label class="ppaccess-button ppaccess-button--secondary ppaccess-profile-photo-upload">
							<span data-ppaccess-photo-label-upload<?php echo '' !== $photo ? ' hidden' : ''; ?>><?php esc_html_e( 'Upload photo', 'paywallproject' ); ?></span>
							<span data-ppaccess-photo-label-change<?php echo '' === $photo ? ' hidden' : ''; ?>><?php esc_html_e( 'Change photo', 'paywallproject' ); ?></span>
							<input type="file" name="profile_photo" accept="image/jpeg,image/png,image/gif,image/webp" class="ppaccess-visually-hidden" data-ppaccess-photo-input>
						</label>
						<button type="button" class="ppaccess-button ppaccess-button--link" data-ppaccess-photo-remove<?php echo '' === $photo ? ' hidden' : ''; ?>><?php esc_html_e( 'Remove', 'paywallproject' ); ?></button>
					</div>
					<p class="ppaccess-field-hint"><?php esc_html_e( 'JPG, PNG, GIF or WebP, up to 2 MB.', 'paywallproject' ); ?></p>
					<p class="ppaccess-profile-photo-error" role="alert" hidden></p>
				</div>
			</div>
			<div class="ppaccess-profile-fields">
				<div class="ppaccess-form-grid">
					<div class="ppaccess-form-field">
						<label for="ppaccess-first-name"><?php esc_html_e( 'First name', 'paywallproject' ); ?></label>
						<input id="ppaccess-first-name" type="text" name="first_name" class="ppaccess-input" value="<?php echo esc_attr( $first ); ?>">
					</div>
					<div class="ppaccess-form-field">
						<label for="ppaccess-last-name"><?php esc_html_e( 'Last name', 'paywallproject' ); ?></label>
						<input id="ppaccess-last-name" type="text" name="last_name" class="ppaccess-input" value="<?php echo esc_attr( $last ); ?>">
					</div>
					<div class="ppaccess-form-field ppaccess-full">
						<label for="ppaccess-email"><?php esc_html_e( 'Email address', 'paywallproject' ); ?></label>
						<input id="ppaccess-email" type="email" name="email" class="ppaccess-input" value="<?php echo esc_attr( $email ); ?>">
					</div>
					<div class="ppaccess-form-field">
						<label for="ppaccess-new-password"><?php esc_html_e( 'New password', 'paywallproject' ); ?></label>
						<input id="ppaccess-new-password" type="password" name="new_password" class="ppaccess-input" autocomplete="new-password">
					</div>
					<div class="ppaccess-form-field">
						<label for="ppaccess-confirm-password"><?php esc_html_e( 'Confirm new password', 'paywallproject' ); ?></label>
						<input id="ppaccess-confirm-password" type="password" name="confirm_password" class="ppaccess-input" autocomplete="new-password">
					</div>
				</div>
				<p class="ppaccess-field-hint"><?php esc_html_e( 'Leave the password fields blank to keep your current password.', 'paywallproject' ); ?></p>
				<div class="ppaccess-profile-actions">
					<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-account-action="update-profile"><?php esc_html_e( 'Save profile', 'paywallproject' ); ?></button>
				</div>
			</div>
		</section>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the "your personal RSS feed" card for an active subscriber.
	 * Returns an empty string when the feature is disabled in settings, or
	 * for anyone without an active subscription.
	 *
	 * @param int $user_id Current user ID.
	 * @return string HTML or empty string.
	 */
	private function render_feed_card( int $user_id ): string {
		if ( ! $this->feed->is_enabled() ) {
			return '';
		}
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber || ! $subscriber->is_active() ) {
			return '';
		}
		$feed_url = $this->feed->feed_url_for_user( $user_id );
		ob_start();
		try {
			?>
		<section class="ppaccess-account-card">
			<h3 class="ppaccess-account-card-title"><?php esc_html_e( 'RSS feed', 'paywallproject' ); ?></h3>
			<p class="ppaccess-field-hint"><?php esc_html_e( 'Add this personal link to your feed reader to get full articles, including subscriber-only content.', 'paywallproject' ); ?></p>
			<div class="ppaccess-form-grid">
				<div class="ppaccess-form-field ppaccess-full">
					<label for="ppaccess-rss-feed-url"><?php esc_html_e( 'Your feed URL', 'paywallproject' ); ?></label>
					<input id="ppaccess-rss-feed-url" type="text" class="ppaccess-input" value="<?php echo esc_attr( $feed_url ); ?>" readonly>
				</div>
			</div>
			<div class="ppaccess-profile-actions">
				<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-account-action="copy-rss-feed"><?php esc_html_e( 'Copy link', 'paywallproject' ); ?></button>
				<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-account-action="regenerate-rss-feed"><?php esc_html_e( 'Regenerate link', 'paywallproject' ); ?></button>
			</div>
		</section>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the gift-articles card: this month's allowance and the gifts
	 * already sent, with a revoke link for any that haven't been opened yet.
	 *
	 * Gifts are created from the article itself, so this card is deliberately
	 * read-only apart from revoking.
	 *
	 * @param int $user_id Current user ID.
	 * @return string HTML, or an empty string when the plan has no gifts.
	 */
	private function render_gifts_card( int $user_id ): string {
		if ( ! $this->article_gifts || ! $this->article_gifts->can_gift( $user_id ) ) {
			return '';
		}
		$quota   = $this->article_gifts->quota( $user_id );
		$history = $this->article_gifts->history( $user_id );

		// The revoke buttons below are handled by the gift script. Enqueuing
		// from inside a shortcode still lands in the footer.
		wp_enqueue_script(
			'ppaccess-article-gifts',
			PPACCESS_PLUGIN_URL . 'assets/frontend/js/article-gifts.js',
			array( 'wp-i18n', 'ppaccess-frontend' ),
			PPACCESS_VERSION,
			true
		);
		ScriptTranslations::attach( 'ppaccess-article-gifts' );

		$status_labels = array(
			'active'   => __( 'Not opened yet', 'paywallproject' ),
			'redeemed' => __( 'Read', 'paywallproject' ),
			'revoked'  => __( 'Revoked', 'paywallproject' ),
			'expired'  => __( 'Expired', 'paywallproject' ),
		);
		$remaining     = (int) $quota['remaining'];
		// Site-local, not UTC — a UTC boundary reads as the last day of the month
		// for any site west of Greenwich.
		$resets_on = wp_date( get_option( 'date_format' ), ArticleGiftService::next_reset_timestamp() );

		ob_start();
		try {
			?>
		<section class="ppaccess-account-card">
			<h3 class="ppaccess-account-card-title"><?php esc_html_e( 'Gift articles', 'paywallproject' ); ?></h3>

			<div class="ppaccess-agift-summary">
				<span class="ppaccess-agift-count<?php echo 0 === $remaining ? ' ppaccess-agift-count--empty' : ''; ?>"><?php echo esc_html( (string) $remaining ); ?></span>
				<div class="ppaccess-agift-summary-text">
					<strong>
						<?php
						printf(
							/* translators: %d: monthly gift allowance */
							esc_html( _n( 'gift left of %d this month', 'gifts left of %d this month', $remaining, 'paywallproject' ) ),
							(int) $quota['quota']
						);
						?>
					</strong>
					<span>
						<?php
						printf(
							/* translators: %s: date the allowance resets */
							esc_html__( 'Resets %s', 'paywallproject' ),
							esc_html( $resets_on )
						);
						?>
					</span>
				</div>
			</div>

			<p class="ppaccess-field-hint"><?php esc_html_e( 'Open any article and choose “Gift this article” to send one. Each gift unlocks that article for one person, once — to share with several people, send each of them their own.', 'paywallproject' ); ?></p>

			<?php if ( empty( $history ) ) : ?>
				<p class="ppaccess-agift-empty"><?php esc_html_e( 'You haven’t sent any gifts this month.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<ul class="ppaccess-agift-list">
					<?php foreach ( $history as $gift ) : ?>
						<?php $status = (string) $gift['status']; ?>
						<li class="ppaccess-agift-item" data-ppaccess-agift-row>
							<div class="ppaccess-agift-item-main">
								<a class="ppaccess-agift-item-title" href="<?php echo esc_url( (string) get_permalink( (int) $gift['post_id'] ) ); ?>"><?php echo esc_html( (string) $gift['post_title'] ); ?></a>
								<p class="ppaccess-agift-item-meta">
									<span class="ppaccess-agift-pill ppaccess-agift-pill--<?php echo esc_attr( $status ); ?>" data-ppaccess-agift-row-status><?php echo esc_html( $status_labels[ $status ] ?? $status ); ?></span>
									<?php if ( '' !== $gift['recipient_email'] ) : ?>
										<span class="ppaccess-agift-item-to"><?php echo esc_html( (string) $gift['recipient_email'] ); ?></span>
									<?php else : ?>
										<span class="ppaccess-agift-item-to"><?php esc_html_e( 'Shared by link', 'paywallproject' ); ?></span>
									<?php endif; ?>
								</p>
							</div>
							<?php if ( $gift['can_revoke'] ) : ?>
								<button type="button" class="ppaccess-agift-revoke" data-ppaccess-agift-revoke data-gift-id="<?php echo esc_attr( (string) $gift['id'] ); ?>"><?php esc_html_e( 'Revoke', 'paywallproject' ); ?></button>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the account footer links (optional cancel + sign out).
	 *
	 * @param bool $show_cancel Whether to show the cancel-subscription link.
	 * @return string HTML.
	 */
	private function render_account_footer( bool $show_cancel = false ): string {
		ob_start();
		try {
			?>
		<div class="ppaccess-account-footer">
			<a href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>" class="ppaccess-account-footer-link">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M14 8V6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h7a2 2 0 0 0 2-2v-2"/><path d="M9 12h12l-3-3"/><path d="M18 15l3-3"/></svg>
				<?php esc_html_e( 'Sign out', 'paywallproject' ); ?>
			</a>
			<?php if ( $show_cancel ) : ?>
				<a href="#" class="ppaccess-account-footer-link ppaccess-account-footer-link--danger" data-ppaccess-account-action="cancel">
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M10 10l4 4m0-4l-4 4"/></svg>
					<?php esc_html_e( 'Cancel subscription', 'paywallproject' ); ?>
				</a>
			<?php endif; ?>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the cancel-subscription confirmation modal (hidden until triggered).
	 *
	 * @return string HTML.
	 */
	private function render_cancel_modal(): string {
		ob_start();
		try {
			?>
		<div class="ppaccess-modal" data-ppaccess-modal="cancel" hidden>
			<div class="ppaccess-modal__backdrop" data-ppaccess-modal-close></div>
			<div class="ppaccess-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="ppaccess-cancel-modal-title" aria-describedby="ppaccess-cancel-modal-desc">
				<div class="ppaccess-modal__icon" aria-hidden="true">
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4"/><path d="M10.24 3.957l-8.422 14.06a1.989 1.989 0 0 0 1.7 2.983h16.845a1.989 1.989 0 0 0 1.7 -2.983l-8.423 -14.06a1.989 1.989 0 0 0 -3.4 0z"/><path d="M12 16h.01"/></svg>
				</div>
				<h3 class="ppaccess-modal__title" id="ppaccess-cancel-modal-title"><?php esc_html_e( 'Cancel subscription?', 'paywallproject' ); ?></h3>
				<p class="ppaccess-modal__body" id="ppaccess-cancel-modal-desc"><?php esc_html_e( 'Your access stays active until the end of the current billing period, then your subscription won\'t renew. You can resubscribe anytime.', 'paywallproject' ); ?></p>
				<div class="ppaccess-modal__actions">
					<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-modal-close><?php esc_html_e( 'Keep subscription', 'paywallproject' ); ?></button>
					<button type="button" class="ppaccess-button ppaccess-button--danger" data-ppaccess-account-action="cancel" data-ppaccess-confirmed="1"><?php esc_html_e( 'Yes, cancel', 'paywallproject' ); ?></button>
				</div>
			</div>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the group account section for the account page.
	 *
	 * @param int $user_id Current user ID.
	 * @return string HTML or empty string.
	 */
	private function render_group_section( int $user_id ): string {
		$group = GroupAccount::for_user( $user_id );
		if ( ! $group ) {
			return '';
		}

		$role    = (string) get_user_meta( $user_id, GroupAccount::USER_META_ROLE, true );
		$members = $group->members();

		ob_start();
		try {
			if ( isset( $_GET['ppaccess_group_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice text, escaped on output.
				echo '<div class="ppaccess-notice" style="margin:12px 0;padding:10px 14px;background:#f0fdf4;border:1px solid #86efac;border-radius:4px;color:#166534"><p style="margin:0">' . esc_html( sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_group_notice'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice text, escaped on output.
			}
			?>
		<div class="ppaccess-account ppaccess-account--card">
			<h2><?php esc_html_e( 'Group Account', 'paywallproject' ); ?></h2>

			<?php if ( GroupAccount::ROLE_OWNER === $role ) : ?>
				<p>
					<?php
					printf(
						/* translators: 1: used seats, 2: total seats */
						esc_html__( 'Using %1$d of %2$d seats.', 'paywallproject' ),
						(int) count( $members ),
						(int) $group->seats
					);
					?>
				</p>

				<hr>
				<h3><?php esc_html_e( 'Members', 'paywallproject' ); ?></h3>
				<table style="width:100%;border-collapse:collapse;font-size:0.9em">
					<thead>
						<tr style="text-align:left;border-bottom:1px solid #e5e7eb">
							<th style="padding:6px 8px"><?php esc_html_e( 'Name', 'paywallproject' ); ?></th>
							<th style="padding:6px 8px"><?php esc_html_e( 'Email', 'paywallproject' ); ?></th>
							<th style="padding:6px 8px"><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
							<th style="padding:6px 8px"></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $members as $member ) : ?>
							<?php
							$m_role         = (string) get_user_meta( $member->ID, GroupAccount::USER_META_ROLE, true );
							$m_status       = (string) get_user_meta( $member->ID, GroupAccount::USER_META_STATUS, true );
							$m_name         = trim( $member->first_name . ' ' . $member->last_name );
							$m_display_name = '' !== $m_name ? $m_name : $member->user_email;
							?>
							<tr style="border-bottom:1px solid #f3f4f6">
								<td style="padding:6px 8px"><?php echo esc_html( $m_display_name ); ?></td>
								<td style="padding:6px 8px"><?php echo esc_html( $member->user_email ); ?></td>
								<td style="padding:6px 8px"><?php echo esc_html( $m_status ); ?></td>
								<td style="padding:6px 8px">
									<?php if ( GroupAccount::ROLE_MEMBER === $m_role ) : ?>
										<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'ppaccess_group_remove', $member->ID ), 'ppaccess_group_remove', 'ppaccess_remove_nonce' ) ); ?>" style="color:#dc2626;font-size:0.85em"><?php esc_html_e( 'Remove', 'paywallproject' ); ?></a>
									<?php endif; ?>
									<?php if ( GroupAccount::MEMBER_STATUS_PENDING === $m_status ) : ?>
										&nbsp;<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'ppaccess_group_resend', $member->ID ), 'ppaccess_group_resend', 'ppaccess_resend_nonce' ) ); ?>" style="font-size:0.85em"><?php esc_html_e( 'Resend invite', 'paywallproject' ); ?></a>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php if ( $group->has_open_seats() ) : ?>
					<hr>
					<h3><?php esc_html_e( 'Add a Member', 'paywallproject' ); ?></h3>
					<form class="ppaccess-group-add-member" method="post" action="">
						<?php wp_nonce_field( 'ppaccess_group_add_member', 'ppaccess_group_nonce' ); ?>
						<div class="ppaccess-profile-fields">
							<p>
								<label><?php esc_html_e( 'First name', 'paywallproject' ); ?><br>
								<input type="text" name="ppaccess_first_name" required class="ppaccess-input"></label>
							</p>
							<p>
								<label><?php esc_html_e( 'Last name', 'paywallproject' ); ?><br>
								<input type="text" name="ppaccess_last_name" required class="ppaccess-input"></label>
							</p>
							<p>
								<label><?php esc_html_e( 'Email address', 'paywallproject' ); ?><br>
								<input type="email" name="ppaccess_email" required class="ppaccess-input"></label>
							</p>
							<button type="submit" class="ppaccess-button" style="display:inline-block;padding:10px 20px;background:#1e2747;color:#fff;border:0;border-radius:6px;font-weight:500;cursor:pointer;font-family:inherit;font-size:inherit;line-height:normal;-webkit-appearance:none;appearance:none;"><?php esc_html_e( 'Add Member', 'paywallproject' ); ?></button>
						</div>
					</form>
				<?php else : ?>
					<p style="font-size:0.9em;opacity:0.7"><?php esc_html_e( 'All seats are filled.', 'paywallproject' ); ?></p>
				<?php endif; ?>

			<?php else : ?>
				<?php
				$owner = get_user_by( 'id', $group->owner_id );
				?>
				<p>
					<?php
					printf(
						/* translators: %s: group name */
						esc_html__( 'You are a member of %s.', 'paywallproject' ),
						'<strong>' . esc_html( $group->name ) . '</strong>'
					);
					?>
				</p>
				<?php if ( $owner ) : ?>
					<p style="font-size:0.9em;opacity:0.7"><?php esc_html_e( 'Group owner:', 'paywallproject' ); ?> <?php echo esc_html( $owner->user_email ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}
}
