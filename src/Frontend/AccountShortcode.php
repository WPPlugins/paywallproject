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
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Rss\SubscriberFeed;
use PaywallProjectAccess\Subscriptions\FormFields;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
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
	 * @param ExtrasView|null         $extras_view        Add-ons and orders cards (optional; read from the container when null).
	 */
	public function __construct(
		private readonly LevelRepository $levels,
		private readonly Settings $settings,
		private readonly SubscriberFeed $feed,
		private readonly ?CurrencyFormatter $currency_formatter = null,
		private readonly ?ArticleGiftService $article_gifts = null,
		private readonly ?ExtrasView $extras_view = null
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

		// Group owners with no plan of their own (an admin made them the owner of a group the
		// publisher set up by hand): show group management only. Subscriber::for_user() returns
		// a record for any signed-in user, so "no plan" is "no level", not "no record".
		if ( $is_group_owner && ( ! $subscriber || 0 === $subscriber->level_id() ) ) {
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
			$show_resume      = false;
			$show_renew       = false;
			$show_upgrade     = false;
			$show_new_sub     = false;
			$show_change_plan = false;
			$show_cancel      = false;
		}

		// Present trialing as Active to the subscriber. A "trialing" state can be
		// produced as a side effect of an admin adjusting the expiration date
		// (which creates a Stripe trial); surfacing "Trialing" would confuse the
		// subscriber, so the badge and label mirror an active subscription.
		$display_status   = ( Subscriber::STATUS_TRIALING === $status ) ? Subscriber::STATUS_ACTIVE : $status;
		$status_labels    = self::status_labels();
		$status_label     = $status_labels[ $display_status ] ?? ucwords( str_replace( '_', ' ', $display_status ) );
		$expires_statuses = array( Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_CANCELED, Subscriber::STATUS_EXPIRED );
		$expires_val      = $subscriber->expires_at();
		$show_expiry      = $expires_val > 0 || ! in_array( $status, array( Subscriber::STATUS_EXPIRED, Subscriber::STATUS_CANCELED ), true );
		$date_label       = ( $is_non_recurring || in_array( $status, $expires_statuses, true ) )
			? __( 'Expires', 'paywallproject' )
			: __( 'Renews', 'paywallproject' );
		$show_management  = $is_external_managed && '' !== $management_url;
		$inactive_note    = Subscriber::STATUS_CANCELED === $status
			? __( 'Your subscription was canceled.', 'paywallproject' )
			: __( 'Your subscription has expired.', 'paywallproject' );

		// A reader with add-ons holds several subscriptions, so the card names
		// the plan and says what its state means for the rest.
		$extras_view   = $this->extras_view();
		$addon_summary = $extras_view ? $extras_view->addon_summary( $user_id ) : array(
			'live'     => 0,
			'renewing' => 0,
			'past_due' => 0,
		);
		$has_addons    = $addon_summary['live'] > 0;
		$plan_name     = $level ? $level->name : '';
		$plan_date     = $subscriber->expires_at() > 0 ? wp_date( (string) get_option( 'date_format' ), $subscriber->expires_at() ) : '';
		$ending_note   = '';
		$past_due_note = '';
		if ( $has_addons ) {
			$ending_note   = $addon_summary['renewing'] > 0
				? __( 'Your add-ons keep renewing until you cancel them.', 'paywallproject' )
				: __( 'Your add-ons end on their own dates.', 'paywallproject' );
			$past_due_note = 0 === $addon_summary['past_due'] ? __( 'Your add-ons aren’t affected.', 'paywallproject' ) : '';
			if ( '' !== $plan_name ) {
				if ( '' !== $plan_date && $subscriber->expires_at() > time() ) {
					/* translators: 1: plan name, 2: date its access ends. */
					$inactive_note = sprintf( __( 'Your %1$s plan was canceled. You keep what it includes until %2$s. Your add-ons below are still active.', 'paywallproject' ), $plan_name, $plan_date );
				} else {
					$inactive_note = '' !== $plan_date
					/* translators: 1: plan name, 2: date it ended. */
					? sprintf( __( 'Your %1$s plan ended on %2$s. Your add-ons below are still active.', 'paywallproject' ), $plan_name, $plan_date )
					/* translators: %s: plan name. */
					: sprintf( __( 'Your %s plan has ended. Your add-ons below are still active.', 'paywallproject' ), $plan_name );
				}
			}
		}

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
				'label' => $has_addons ? __( 'Choose a plan', 'paywallproject' ) : __( 'Start new subscription', 'paywallproject' ),
			);
		}
		if ( $show_change_plan ) {
			$actions[] = array(
				'url'   => $subscribe_page_url,
				'label' => __( 'Change plan', 'paywallproject' ),
			);
		}
		// Update card when a payment failed, else Update payment method.
		$show_update_card = ! $is_external_managed && $is_recurring && $has_active_sub && '' !== $subscriber->customer_id();
		if ( $show_management ) {
			$actions[] = array(
				'url'   => $management_url,
				'label' => __( 'Manage subscription', 'paywallproject' ),
			);
		}

		// The plan card keeps the 4.5.x hero: plan, price and Billing history
		// on top, the date and the buttons along the bottom. Cancel sits in the
		// Manage menu beside them.
		$menu        = $show_cancel
			? '<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-account-action="cancel">' . esc_html__( 'Cancel subscription', 'paywallproject' ) . '</button>'
			: '';
		$is_past_due = $has_active_sub && Subscriber::STATUS_PAST_DUE === $status;
		$is_ending   = $has_active_sub && $is_pending_cancel;
		ob_start();
		if ( $show_update_card && $is_past_due ) {
			echo '<button type="button" class="ppaccess-button" data-ppaccess-fix-card>' . esc_html__( 'Update card', 'paywallproject' ) . '</button>';
		}
		$this->print_action_buttons( $actions );
		if ( $show_update_card && ! $is_past_due ) {
			echo '<button type="button" class="ppaccess-button" data-ppaccess-fix-card>' . esc_html__( 'Update payment method', 'paywallproject' ) . '</button>';
		}
		$buttons = (string) ob_get_clean();

		$notes = array();
		if ( $is_ending ) {
			// The date is in the footer, so the note only says what it means.
			$notes[] = array( __( 'Your subscription is set to cancel at the end of the current billing period.', 'paywallproject' ), false );
			if ( '' !== $ending_note ) {
				$notes[] = array( $ending_note, false );
			}
		}
		if ( $is_past_due ) {
			$notes[] = array(
				'' !== $plan_date
					/* translators: %s: date the renewal was due. */
					? sprintf( __( 'Your renewal on %s didn’t go through. Update your card to keep reading.', 'paywallproject' ), $plan_date )
					: __( 'Your last payment didn’t go through. Update your card to keep reading.', 'paywallproject' ),
				true,
			);
			if ( '' !== $past_due_note ) {
				$notes[] = array( $past_due_note, false );
			}
		}
		if ( ! $has_active_sub ) {
			$notes[] = array( $inactive_note, false );
		}
		$priced            = $has_active_sub && $level && $level->recurring;
		$billing           = $this->render_billing_section( $user_id );
		$history_link      = '' !== $billing ? $this->billing_history_link() : '';
		$show_date         = $has_active_sub && $show_expiry && ! $is_past_due;
		$subscription_card = $this->render_plan_card(
			array(
				'active'  => $has_active_sub,
				'status'  => $display_status,
				'badge'   => $status_label,
				'title'   => $has_active_sub
					? ( $level ? $level->name : __( 'Subscription', 'paywallproject' ) )
					: ( $has_addons ? __( 'No active plan', 'paywallproject' ) : __( 'No active subscription', 'paywallproject' ) ),
				'price'   => $priced && ! $level->custom_amount_active() ? $this->formatter()->format( $level->price, $level->currency ) : '',
				'cadence' => $priced ? self::billing_cadence_label( $level ) : '',
				'history' => $has_active_sub ? $history_link : '',
				'include' => $has_active_sub ? IncludedLevels::line( $level, $this->levels ) : '',
				'notes'   => $notes,
				'label'   => $show_date ? $date_label : '',
				'date'    => $show_date ? ( $expires_val ? wp_date( (string) get_option( 'date_format' ), $expires_val ) : __( 'Never', 'paywallproject' ) ) : '',
				'buttons' => $buttons,
				'menu'    => $menu,
			)
		);

		$view    = $this->extras_view();
		$addons  = trim( $this->render_extras_cards( $user_id ) );
		$orders  = $view ? trim( $view->orders_section( $user_id ) ) : '';
		$payment = $this->render_payment_section( $user_id, $subscriber, $show_update_card || '' !== $addons );
		$gifts   = trim( $this->render_gifts_card( $user_id ) );
		$group   = trim( $this->render_group_section( $user_id ) );
		$more    = trim( $this->render_integration_cards( $user_id ) );
		$profile = $this->render_profile_card( $user_id, $user, $this->render_feed_card( $user_id ) );

		// One section per tab, NYT style: the side nav switches what shows.
		// Without the script every panel shows, one after another.
		$panels = array(
			'subscriptions' => array(
				__( 'Subscriptions', 'paywallproject' ),
				'<section class="ppaccess-account-section" id="ppaccess-subscriptions"><h2 class="ppaccess-account-section-title ppaccess-visually-hidden">' . esc_html__( 'Your subscriptions', 'paywallproject' ) . '</h2>' . $subscription_card . $addons . '</section>'
				. $payment
				. $this->render_extra_content_card( $content ),
			),
		);
		if ( '' !== $orders ) {
			$panels['orders'] = array( __( 'Orders & delivery', 'paywallproject' ), $orders );
		}
		if ( '' !== $billing ) {
			$panels['billing'] = array( __( 'Billing history', 'paywallproject' ), $billing );
		}
		if ( '' !== $gifts ) {
			$panels['gifts'] = array( __( 'Gifts', 'paywallproject' ), $gifts );
		}
		if ( '' !== $group ) {
			$panels['group'] = array( __( 'Group account', 'paywallproject' ), $group );
		}
		$panels['profile'] = array( __( 'Profile', 'paywallproject' ), $profile . $more );

		$modals = ( $show_cancel ? $this->render_cancel_modal( $user_id ) : '' )
			. ( $show_resume ? $this->render_resume_modal( $user_id ) : '' );
		return $this->render_tabbed_account( $user, $panels, $modals );
	}

	/**
	 * The page around the tabs: greeting, tab row, one panel per tab, Sign
	 * out, then any dialogs.
	 *
	 * @param \WP_User|false                         $user   Current user.
	 * @param array<string,array{0:string,1:string}> $panels Tab key => label and escaped HTML.
	 * @param string                                 $modals Dialogs, escaped HTML.
	 * @return string HTML.
	 */
	private function render_tabbed_account( $user, array $panels, string $modals = '' ): string {
		$html  = '<div class="ppaccess-account ppaccess-account--sections" data-ppaccess-account-tabs>';
		$html .= $this->render_greeting( $user );
		$html .= $this->render_account_nav( array_map( static fn( array $p ): string => $p[0], $panels ) );
		$html .= '<div class="ppaccess-account-main">';
		$html .= '<div class="ppaccess-form-result" role="status" aria-live="polite" data-ppaccess-account-result></div>';
		foreach ( $panels as $key => $panel ) {
			$html .= '<div class="ppaccess-account-panel" id="ppaccess-' . esc_attr( $key ) . '-tab" data-ppaccess-panel="' . esc_attr( $key ) . '">' . $panel[1] . '</div>';
		}
		$html .= $this->render_account_footer();
		$html .= '</div>';
		$html .= $modals;
		$html .= $this->render_card_panel( $html );
		$html .= '</div>';
		return $html;
	}

	/**
	 * The plan card: plan, price and Billing history on top, then any notes,
	 * then the date and the buttons along the bottom.
	 *
	 * @param array{active:bool,status:string,badge:string,title:string,price:string,cadence:string,history:string,include:string,notes:array<int,array{0:string,1:bool}>,label:string,date:string,buttons:string,menu:string} $card Card parts; history, buttons and menu are escaped HTML.
	 * @return string HTML.
	 */
	private function render_plan_card( array $card ): string {
		$html  = '<section class="ppaccess-account-card ppaccess-sub-card' . ( $card['active'] ? '' : ' ppaccess-sub-card--inactive' ) . '" data-ppaccess-plan data-plan-status="' . esc_attr( $card['status'] ) . '">';
		$html .= '<div class="ppaccess-sub-card-head"><span class="ppaccess-sub-card-eyebrow">' . esc_html( $card['active'] ? __( 'Your plan', 'paywallproject' ) : __( 'Subscription', 'paywallproject' ) ) . '</span>';
		$html .= '<span class="ppaccess-status-badge ppaccess-status-' . esc_attr( $card['status'] ) . '">' . esc_html( $card['badge'] ) . '</span></div>';
		$html .= '<h3 class="ppaccess-sub-plan">' . esc_html( $card['title'] ) . '</h3>';
		$bits  = array_filter( array( esc_html( $card['price'] ), esc_html( $card['cadence'] ), $card['history'] ), static fn( string $bit ): bool => '' !== $bit );
		if ( $bits ) {
			$html .= '<p class="ppaccess-sub-plan-billing"><span>' . implode( '</span><span class="ppaccess-sub-plan-billing-separator" aria-hidden="true">&middot;</span><span>', $bits ) . '</span></p>';
		}
		if ( '' !== $card['include'] ) {
			$html .= '<p class="ppaccess-includes-free">' . esc_html( $card['include'] ) . '</p>';
		}
		foreach ( $card['notes'] as $note ) {
			$html .= '<p class="ppaccess-sub-note' . ( $note[1] ? ' ppaccess-sub-note--warn' : '' ) . '">' . esc_html( $note[0] ) . '</p>';
		}
		$actions = '' !== trim( $card['buttons'] . $card['menu'] )
			? '<div class="ppaccess-sub-card-actions">' . $card['buttons'] . ExtrasView::menu( $card['menu'] ) . '</div>'
			: '';
		if ( '' !== $card['date'] || '' !== $actions ) {
			$html .= '<div class="ppaccess-sub-card-footer">';
			if ( '' !== $card['date'] ) {
				$html .= '<div class="ppaccess-sub-meta"><div class="ppaccess-sub-meta-item"><span class="ppaccess-sub-meta-label">' . esc_html( $card['label'] ) . '</span><span class="ppaccess-sub-meta-value">' . esc_html( $card['date'] ) . '</span></div></div>';
			}
			$html .= $actions . '</div>';
		}
		return $html . '</section>';
	}

	/**
	 * "Billing history ↗" on the plan card, opening the Billing history tab.
	 *
	 * @return string HTML.
	 */
	private function billing_history_link(): string {
		return '<a href="#billing" class="ppaccess-sub-billing-history-link" data-ppaccess-tab-link="billing">'
			. esc_html__( 'Billing history', 'paywallproject' )
			. '<svg aria-hidden="true" focusable="false" viewBox="0 0 12 12" width="11" height="11" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M4 2h6v6M10 2 3 9"/></svg></a>';
	}

	/**
	 * The side nav: one link per section on the page, then Sign out. A row
	 * of links across the top on phones.
	 *
	 * @param array<string,string> $sections Labels by tab key.
	 * @return string HTML.
	 */
	private function render_account_nav( array $sections ): string {
		$html  = '<nav class="ppaccess-account-nav" aria-label="' . esc_attr__( 'My account', 'paywallproject' ) . '"><ul>';
		$first = true;
		foreach ( $sections as $id => $label ) {
			$html .= '<li><a href="#' . esc_attr( $id ) . '" data-ppaccess-tab="' . esc_attr( $id ) . '"' . ( $first ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
			$first = false;
		}
		$html .= '</ul></nav>';
		return $html;
	}

	/**
	 * The header: photo or initials, "Hi, Ana", and how long they've been a
	 * member. Sign out is a row at the bottom of the page.
	 *
	 * @param \WP_User|false $user Reader.
	 * @return string HTML.
	 */
	private function render_greeting( $user ): string {
		$user_id = $user ? (int) $user->ID : 0;
		$first   = $user ? trim( (string) $user->first_name ) : '';
		$last    = $user ? trim( (string) $user->last_name ) : '';
		$photo   = $user_id > 0 ? ( new ProfilePhoto() )->url( $user_id ) : '';
		$since   = $user && ! empty( $user->user_registered ) ? strtotime( (string) $user->user_registered . ' UTC' ) : false;
		/* translators: %s: reader's first name. */
		$hello = '' !== $first ? sprintf( __( 'Hi, %s', 'paywallproject' ), $first ) : __( 'Hi there', 'paywallproject' );
		$html  = '<header class="ppaccess-account-header"><div class="ppaccess-account-avatar" aria-hidden="true">';
		$html .= '' !== $photo ? '<img src="' . esc_url( $photo ) . '" alt="">' : esc_html( ProfilePhoto::initials( $first, $last, $user ? (string) $user->user_email : '' ) );
		$html .= '</div><div class="ppaccess-account-hello"><h2>' . esc_html( $hello ) . '</h2>';
		if ( $since ) {
			/* translators: %s: month and year the reader joined. */
			$html .= '<p>' . esc_html( sprintf( __( 'Member since %s', 'paywallproject' ), wp_date( 'F Y', $since ) ) ) . '</p>';
		}
		$html .= '</div></header>';
		return $html;
	}

	/**
	 * What the payment row says under the card: where it is used, or that a
	 * payment on it failed and when.
	 *
	 * @param Subscriber $subscriber Reader.
	 * @param bool       $failed     Whether a plan or add-on payment failed.
	 * @return string
	 */
	private function payment_row_note( Subscriber $subscriber, bool $failed ): string {
		if ( ! $failed ) {
			return __( 'Used for all your subscriptions', 'paywallproject' );
		}
		if ( Subscriber::STATUS_PAST_DUE === $subscriber->status() && $subscriber->expires_at() > 0 ) {
			/* translators: %s: date the card was declined. */
			return sprintf( __( 'Declined on %s', 'paywallproject' ), wp_date( (string) get_option( 'date_format' ), $subscriber->expires_at() ) );
		}
		return __( 'A payment on this card was declined', 'paywallproject' );
	}

	/**
	 * Payment information: a note when something failed, the next payment
	 * with the billing history link, and the one payment method everything
	 * uses, with Update.
	 *
	 * @param int        $user_id    Reader.
	 * @param Subscriber $subscriber Their plan.
	 * @param bool       $show       Whether they have anything Stripe bills.
	 * @return string HTML.
	 */
	private function render_payment_section( int $user_id, Subscriber $subscriber, bool $show ): string {
		$view = $this->extras_view();
		if ( ! $show || null === $view || '' === $subscriber->customer_id() ) {
			return '';
		}
		$summary = $view->addon_summary( $user_id );
		$failed  = Subscriber::STATUS_PAST_DUE === $subscriber->status() || $summary['past_due'] > 0;
		// The soonest renewal of anything Stripe bills: the plan, an add-on
		// or a product, so a monthly add-on on a yearly plan, or add-ons that
		// carry on after the plan was cancelled, show the right date.
		$plan_renews = in_array( $subscriber->status(), array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ), true ) && '' !== $subscriber->subscription_id() && $subscriber->expires_at() > time();
		$dates       = array_filter( array( $plan_renews ? $subscriber->expires_at() : 0, $view->next_renewal( $user_id ) ) );
		$next        = $dates ? min( $dates ) : 0;
		$method      = $view->payment_label( $user_id, $subscriber->subscription_id() );
		ob_start();
		?>
		<section class="ppaccess-account-section ppaccess-payment-info" id="ppaccess-payment" data-ppaccess-payment-info>
			<h2 class="ppaccess-account-section-title"><?php esc_html_e( 'Payment', 'paywallproject' ); ?></h2>
			<div class="ppaccess-account-rows">
				<div class="ppaccess-account-row<?php echo $failed ? ' is-declined' : ''; ?>">
					<?php echo ExtrasView::brand_logo( $method ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup. ?>
					<div class="ppaccess-account-row-grow"><span class="ppaccess-account-row-label" data-ppaccess-payment-method><?php echo esc_html( '' !== $method ? $method : __( 'None on file', 'paywallproject' ) ); ?></span><span class="ppaccess-account-row-value"><?php echo esc_html( $this->payment_row_note( $subscriber, $failed ) ); ?></span></div>
					<button type="button" class="ppaccess-pill" data-ppaccess-fix-card><?php esc_html_e( 'Change', 'paywallproject' ); ?></button>
				</div>
				<?php if ( $next > 0 ) : ?>
					<a class="ppaccess-account-row ppaccess-account-row--link" href="#billing" data-ppaccess-tab-link="billing">
						<div class="ppaccess-account-row-grow"><span class="ppaccess-account-row-label"><?php esc_html_e( 'Next payment', 'paywallproject' ); ?></span><span class="ppaccess-account-row-value"><?php echo esc_html( wp_date( (string) get_option( 'date_format' ), $next ) ); ?></span></div>
						<span class="ppaccess-account-row-more"><?php esc_html_e( 'View billing history', 'paywallproject' ); ?> <span aria-hidden="true">›</span></span>
					</a>
				<?php endif; ?>
			</div>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Billing history: the reader's payments as recorded here, each with a
	 * link to Stripe's receipt. Empty when there are none.
	 *
	 * @param int $user_id Reader.
	 * @return string HTML.
	 */
	private function render_billing_section( int $user_id ): string {
		$rows = array_values(
			array_filter(
				( new \PaywallProjectAccess\Subscriptions\TransactionRepository() )->recent_for_user( $user_id, 24 ),
				static fn( $r ): bool => is_array( $r ) && in_array( (string) ( $r['status'] ?? '' ), array( 'succeeded', 'refunded', 'partially_refunded' ), true ) && (float) ( $r['amount'] ?? 0 ) > 0
			)
		);
		if ( array() === $rows ) {
			return '';
		}
		$view  = $this->extras_view();
		$date  = (string) get_option( 'date_format' );
		$nonce = wp_create_nonce( 'wp_rest' );
		ob_start();
		?>
		<section class="ppaccess-account-section ppaccess-billing" id="ppaccess-billing" data-ppaccess-billing>
			<h2 class="ppaccess-account-section-title"><?php esc_html_e( 'Billing history', 'paywallproject' ); ?></h2>
			<div class="ppaccess-account-rows">
			<?php foreach ( $rows as $row ) : ?>
				<?php
				$level = (int) $row['level_id'] > 0 ? $this->levels->find( (int) $row['level_id'] ) : null;
				$meta  = json_decode( (string) ( $row['metadata'] ?? '' ), true );
				$what  = $level ? $level->name : ( $view && is_array( $meta ) && ! empty( $meta['order_ids'] ) ? $view->order_names( array_map( 'intval', (array) $meta['order_ids'] ) ) : '' );
				$when  = strtotime( (string) $row['created_at'] . ' UTC' );
				$state = 'succeeded' === $row['status'] ? __( 'Paid', 'paywallproject' ) : __( 'Refunded', 'paywallproject' );
				?>
				<div class="ppaccess-account-row" data-ppaccess-billing-row>
					<div>
						<span class="ppaccess-account-row-label"><?php echo esc_html( '' !== $what ? $what : __( 'Payment', 'paywallproject' ) ); ?></span>
						<span class="ppaccess-account-row-value"><?php echo esc_html( ( $when ? wp_date( $date, $when ) : '' ) . ' · ' . $this->formatter()->format( (float) $row['amount'], (string) $row['currency'] ) . ' · ' . $state ); ?></span>
					</div>
					<?php if ( '' !== (string) ( $row['gateway_txn_id'] ?? '' ) && 'stripe' === (string) ( $row['gateway'] ?? '' ) ) : ?>
						<a href="
						<?php
						echo esc_url(
							add_query_arg(
								array(
									'txn'      => (int) $row['id'],
									'_wpnonce' => $nonce,
								),
								rest_url( 'ppaccess/v1/public/account/receipt' )
							)
						);
						?>
									" target="_blank" rel="noopener"><?php esc_html_e( 'Receipt', 'paywallproject' ); ?></a>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			</div>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Status labels readers see.
	 *
	 * @return array<string,string>
	 */
	private static function status_labels(): array {
		return array(
			Subscriber::STATUS_ACTIVE         => _x( 'Active', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_PENDING_CANCEL => _x( 'Ending', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_PAST_DUE       => _x( 'Past due', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_CANCELED       => _x( 'Canceled', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_EXPIRED        => _x( 'Expired', 'account page plan status', 'paywallproject' ),
			Subscriber::STATUS_PENDING        => _x( 'Pending confirmation', 'account page plan status', 'paywallproject' ),
		);
	}

	/**
	 * The reader's extras and orders cards.
	 *
	 * @param int $user_id Current user ID.
	 * @return string HTML, or '' when there is nothing to show.
	 */
	private function render_extras_cards( int $user_id ): string {
		$view = $this->extras_view();
		if ( null === $view ) {
			return '';
		}
		$subscriber = Subscriber::for_user( $user_id );
		// Add-ons are offered while the plan is live, as the plan card shows it,
		// not through the paid days left on a plan that was cancelled.
		$live = $subscriber && $subscriber->is_active() && in_array( $subscriber->status(), array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING, Subscriber::STATUS_PENDING_CANCEL, Subscriber::STATUS_PAST_DUE ), true );
		$html = $view->account_cards( $user_id, $subscriber ? $subscriber->level_id() : 0, $live );
		if ( '' !== $html ) {
			wp_enqueue_script( 'ppaccess-extras' );
		}
		return $html;
	}

	/**
	 * The card field every "Update card" and "Update payment method" opens,
	 * once per page and only when one of them is there.
	 *
	 * @param string $page The account page so far.
	 * @return string HTML.
	 */
	private function render_card_panel( string $page ): string {
		$view = $this->extras_view();
		if ( null === $view || ! preg_match( '/data-ppaccess-fix-card[\s>]/', $page ) ) {
			return '';
		}
		wp_enqueue_script( 'ppaccess-extras' );
		$plan  = Subscriber::for_user( get_current_user_id() );
		$level = $plan && $plan->level_id() ? $this->levels->find( $plan->level_id() ) : null;
		return $view->card_panel( $level ? (string) $level->currency : 'USD', $view->payment_label( get_current_user_id(), $plan ? $plan->subscription_id() : '' ) );
	}

	/**
	 * The add-ons and orders view, when extras are wired up.
	 *
	 * @return ExtrasView|null
	 */
	private function extras_view(): ?ExtrasView {
		if ( null !== $this->extras_view ) {
			return $this->extras_view;
		}
		$container = \PaywallProjectAccess\Plugin::instance()->container();
		return $container->has( ExtrasView::class ) ? $container->get( ExtrasView::class ) : null;
	}

	/**
	 * Account page for a group owner without a subscriber record, or a group
	 * member: the same tabs as everyone else, opening on Group account, then
	 * any add-ons, orders and billing history, and Profile.
	 *
	 * @param int            $user_id Current user ID.
	 * @param \WP_User|false $user    Current user object.
	 * @param string|null    $content Inner shortcode content.
	 * @return string HTML.
	 */
	private function render_group_only_account( int $user_id, $user, ?string $content ): string {
		$view   = $this->extras_view();
		$addons = trim( $this->render_extras_cards( $user_id ) );
		$orders = $view ? trim( $view->orders_section( $user_id ) ) : '';
		$panels = array( 'group' => array( __( 'Group account', 'paywallproject' ), $this->render_group_section( $user_id ) ) );
		if ( '' !== $addons ) {
			$panels['subscriptions'] = array( __( 'Subscriptions', 'paywallproject' ), $addons );
		}
		if ( '' !== $orders ) {
			$panels['orders'] = array( __( 'Orders & delivery', 'paywallproject' ), $orders );
		}
		$billing = $this->render_billing_section( $user_id );
		if ( '' !== $billing ) {
			$panels['billing'] = array( __( 'Billing history', 'paywallproject' ), $billing );
		}
		$panels['profile'] = array(
			__( 'Profile', 'paywallproject' ),
			$this->render_profile_card( $user_id, $user, $this->render_feed_card( $user_id ) )
				. trim( $this->render_integration_cards( $user_id ) )
				. $this->render_extra_content_card( $content ),
		);
		return $this->render_tabbed_account( $user, $panels );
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
	 * @param string         $more_rows More rows for the card, escaped.
	 * @return string HTML.
	 */
	private function render_profile_card( int $user_id, $user, string $more_rows = '' ): string {
		$first = (string) get_user_meta( $user_id, 'first_name', true );
		$last  = (string) get_user_meta( $user_id, 'last_name', true );
		$email = $user ? (string) $user->user_email : '';
		$photo = ( new ProfilePhoto() )->url( $user_id );
		$name  = trim( $first . ' ' . $last );
		ob_start();
		try {
			?>
		<section class="ppaccess-account-card ppaccess-account-section ppaccess-profile" data-ppaccess-profile>
			<h2 class="ppaccess-account-section-title"><?php esc_html_e( 'Your profile', 'paywallproject' ); ?></h2>
			<div class="ppaccess-account-rows">
			<div class="ppaccess-account-row ppaccess-profile-photo" data-ppaccess-profile-photo>
				<div class="ppaccess-profile-photo-main">
					<div class="ppaccess-profile-photo-avatar" aria-hidden="true">
						<img class="ppaccess-profile-photo-img" alt=""<?php echo '' !== $photo ? ' src="' . esc_url( $photo ) . '"' : ' hidden'; ?>>
						<span class="ppaccess-profile-photo-initials"<?php echo '' !== $photo ? ' hidden' : ''; ?>><?php echo esc_html( ProfilePhoto::initials( $first, $last, $email ) ); ?></span>
					</div>
					<div>
						<span class="ppaccess-account-row-label"><?php esc_html_e( 'Photo', 'paywallproject' ); ?></span>
						<span class="ppaccess-account-row-value"><?php esc_html_e( 'JPG, PNG, GIF or WebP, up to 2 MB.', 'paywallproject' ); ?></span>
						<p class="ppaccess-profile-photo-error" role="alert" hidden></p>
					</div>
				</div>
				<div class="ppaccess-account-row-links">
					<label class="ppaccess-link-button ppaccess-profile-photo-upload">
						<span data-ppaccess-photo-label-upload<?php echo '' !== $photo ? ' hidden' : ''; ?>><?php esc_html_e( 'Upload photo', 'paywallproject' ); ?></span>
						<span data-ppaccess-photo-label-change<?php echo '' === $photo ? ' hidden' : ''; ?>><?php esc_html_e( 'Change photo', 'paywallproject' ); ?></span>
						<input type="file" name="profile_photo" accept="image/jpeg,image/png,image/gif,image/webp" class="ppaccess-visually-hidden" data-ppaccess-photo-input>
					</label>
					<button type="button" class="ppaccess-link-button" data-ppaccess-photo-remove<?php echo '' === $photo ? ' hidden' : ''; ?>><?php esc_html_e( 'Remove', 'paywallproject' ); ?></button>
				</div>
			</div>
			<div class="ppaccess-account-row">
				<div><span class="ppaccess-account-row-label"><?php esc_html_e( 'Name', 'paywallproject' ); ?></span><span class="ppaccess-account-row-value"><?php echo esc_html( '' !== $name ? $name : __( 'Not set', 'paywallproject' ) ); ?></span></div>
				<button type="button" class="ppaccess-pill" data-ppaccess-open-modal="profile-name"><?php esc_html_e( 'Update', 'paywallproject' ); ?></button>
			</div>
			<div class="ppaccess-account-row">
				<div><span class="ppaccess-account-row-label"><?php esc_html_e( 'Email address', 'paywallproject' ); ?></span><span class="ppaccess-account-row-value"><?php echo esc_html( $email ); ?></span></div>
				<button type="button" class="ppaccess-pill" data-ppaccess-open-modal="profile-email"><?php esc_html_e( 'Update', 'paywallproject' ); ?></button>
			</div>
			<div class="ppaccess-account-row">
				<div><span class="ppaccess-account-row-label"><?php esc_html_e( 'Password', 'paywallproject' ); ?></span><span class="ppaccess-account-row-value">••••••••••••</span></div>
				<button type="button" class="ppaccess-pill" data-ppaccess-open-modal="profile-password"><?php esc_html_e( 'Update', 'paywallproject' ); ?></button>
			</div>
			<?php echo $this->render_shipping_row( $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render_shipping_row(). ?>
			<?php echo $more_rows; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped by this class. ?>
			</div>
			<?php
			$this->print_profile_dialog(
				'profile-name',
				__( 'Update your name', 'paywallproject' ),
				'<div class="ppaccess-form-field"><label for="ppaccess-first-name">' . esc_html__( 'First name', 'paywallproject' ) . '</label><input id="ppaccess-first-name" type="text" name="first_name" class="ppaccess-input" value="' . esc_attr( $first ) . '" autocomplete="given-name"></div>'
				. '<div class="ppaccess-form-field"><label for="ppaccess-last-name">' . esc_html__( 'Last name', 'paywallproject' ) . '</label><input id="ppaccess-last-name" type="text" name="last_name" class="ppaccess-input" value="' . esc_attr( $last ) . '" autocomplete="family-name"></div>'
			);
			$this->print_profile_dialog(
				'profile-email',
				__( 'Update your email address', 'paywallproject' ),
				'<div class="ppaccess-form-field"><label for="ppaccess-email">' . esc_html__( 'Email address', 'paywallproject' ) . '</label><input id="ppaccess-email" type="email" name="email" class="ppaccess-input" value="' . esc_attr( $email ) . '" autocomplete="email"></div>'
			);
			if ( $this->reader_edits_shipping() ) {
				$this->print_profile_dialog(
					'profile-shipping',
					__( 'Update your shipping address', 'paywallproject' ),
					ExtrasView::address_fields( ExtrasView::saved_address( $user_id ) ),
					'update-shipping'
				);
			}
			$this->print_profile_dialog(
				'profile-password',
				__( 'Update your password', 'paywallproject' ),
				'<div class="ppaccess-form-field"><label for="ppaccess-new-password">' . esc_html__( 'New password', 'paywallproject' ) . '</label><input id="ppaccess-new-password" type="password" name="new_password" class="ppaccess-input" autocomplete="new-password"></div>'
				. '<div class="ppaccess-form-field"><label for="ppaccess-confirm-password">' . esc_html__( 'Confirm new password', 'paywallproject' ) . '</label><input id="ppaccess-confirm-password" type="password" name="confirm_password" class="ppaccess-input" autocomplete="new-password"></div>'
			);
			?>
		</section>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Whether readers may change their own shipping address here.
	 *
	 * @return bool
	 */
	private function reader_edits_shipping(): bool {
		return 1 === (int) $this->settings->get( 'reader_edit_shipping', 0 );
	}

	/**
	 * The shipping address row, for a reader who has one or whose plan asks
	 * for one. Read-only unless the publisher lets readers change it; then
	 * Update opens a form and the admin is emailed the change.
	 *
	 * @param int $user_id Reader.
	 * @return string HTML, or '' when there is nothing to show.
	 */
	private function render_shipping_row( int $user_id ): string {
		$saved = get_user_meta( $user_id, SubscriberAdminService::META_SHIPPING, true );
		$saved = is_array( $saved ) ? array_filter( array_map( 'strval', $saved ) ) : array();
		if ( array() === $saved && ! $this->plan_asks_for_shipping( $user_id ) ) {
			return '';
		}
		$text = str_replace( "\n", ', ', EmailService::format_address( $saved ) );
		$html = '<div class="ppaccess-account-row ppaccess-shipping-row" data-ppaccess-shipping-row><div>'
			. '<span class="ppaccess-account-row-label">' . esc_html__( 'Shipping address', 'paywallproject' ) . '</span>'
			. '<span class="ppaccess-account-row-value">' . esc_html( '' !== $text ? $text : __( 'Not set', 'paywallproject' ) ) . '</span>';
		if ( $this->reader_edits_shipping() ) {
			return $html . '</div><button type="button" class="ppaccess-pill" data-ppaccess-open-modal="profile-shipping">' . esc_html__( 'Update', 'paywallproject' ) . '</button></div>';
		}
		$note = $this->shipping_note();
		return $html . ( '' !== $note ? '<span class="ppaccess-account-row-value ppaccess-shipping-ask">' . $note . '</span>' : '' ) . '</div></div>';
	}

	/**
	 * The note under a read-only address, as the publisher wrote it, with
	 * {email} as a link to their address. '' when switched off (the default).
	 *
	 * @return string HTML.
	 */
	private function shipping_note(): string {
		if ( 1 !== (int) $this->settings->get( 'shipping_note_enabled', 0 ) ) {
			return '';
		}
		$message = trim( (string) $this->settings->get( 'shipping_note_message', '' ) );
		$email   = sanitize_email( (string) $this->settings->get( 'shipping_note_email', '' ) );
		// Wording that points at {email} with no address to put there would
		// read "email us at ." so it falls back to the plain sentence.
		if ( '' === $message || ( '' === $email && str_contains( $message, '{email}' ) ) ) {
			$message = '' !== $email ? self::default_shipping_note() : __( 'To change your shipping address, contact us.', 'paywallproject' );
		}
		$link = '' !== $email ? '<a href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>' : '';
		return str_replace( esc_html( '{email}' ), $link, esc_html( $message ) );
	}

	/**
	 * The note's wording when the publisher hasn't written one.
	 *
	 * @return string
	 */
	public static function default_shipping_note(): string {
		return __( 'To change your shipping address, email us at {email}.', 'paywallproject' );
	}

	/**
	 * Whether the reader's plan collects a shipping address at checkout.
	 *
	 * @param int $user_id Reader.
	 * @return bool
	 */
	private function plan_asks_for_shipping( int $user_id ): bool {
		$subscriber = Subscriber::for_user( $user_id );
		$level      = $subscriber && $subscriber->level_id() > 0 ? $this->levels->find( $subscriber->level_id() ) : null;
		return $level && FormFields::HIDDEN !== (string) ( $level->form_fields['shipping'] ?? FormFields::HIDDEN );
	}

	/**
	 * One small dialog for a profile field, saved with the account's
	 * update-profile action.
	 *
	 * @param string $name   Dialog name.
	 * @param string $title  Title.
	 * @param string $fields Field markup, already escaped.
	 * @param string $action Account action the Save button runs.
	 * @return void
	 */
	private function print_profile_dialog( string $name, string $title, string $fields, string $action = 'update-profile' ): void {
		?>
		<div class="ppaccess-modal" data-ppaccess-modal="<?php echo esc_attr( $name ); ?>" hidden>
			<div class="ppaccess-modal__backdrop" data-ppaccess-modal-close></div>
			<div class="ppaccess-modal__dialog ppaccess-modal__dialog--wide ppaccess-profile-dialog" role="dialog" aria-modal="true" aria-label="<?php echo esc_attr( $title ); ?>">
				<h3 class="ppaccess-modal__title"><?php echo esc_html( $title ); ?></h3>
				<?php echo $fields; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?>
				<div class="ppaccess-modal__actions">
					<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-modal-close><?php esc_html_e( 'Not now', 'paywallproject' ); ?></button>
					<button type="button" class="ppaccess-button" data-ppaccess-account-action="<?php echo esc_attr( $action ); ?>"><?php esc_html_e( 'Save', 'paywallproject' ); ?></button>
				</div>
				<div class="ppaccess-form-result" role="status" aria-live="polite"></div>
			</div>
		</div>
		<?php
	}

	/**
	 * The personal RSS feed, as one row of the profile: Copy link, and Reset
	 * for the rare reader whose link leaked.
	 *
	 * @param int $user_id Current user ID.
	 * @return string HTML or empty string.
	 */
	private function render_feed_card( int $user_id ): string {
		if ( ! $this->feed->access_for( $user_id )->allowed() ) {
			return '';
		}
		$feed_url = $this->feed->feed_url_for_user( $user_id );
		ob_start();
		try {
			?>
		<div class="ppaccess-account-row ppaccess-feed-row" data-ppaccess-feed>
			<div>
				<span class="ppaccess-account-row-label"><?php esc_html_e( 'Personal RSS feed', 'paywallproject' ); ?></span>
				<span class="ppaccess-account-row-value"><?php esc_html_e( 'Full articles, including subscriber-only ones, in your feed reader.', 'paywallproject' ); ?></span>
				<label for="ppaccess-rss-feed-url" class="ppaccess-visually-hidden"><?php esc_html_e( 'Your feed URL', 'paywallproject' ); ?></label>
				<input id="ppaccess-rss-feed-url" type="text" class="ppaccess-visually-hidden" value="<?php echo esc_attr( $feed_url ); ?>" readonly tabindex="-1">
			</div>
			<div class="ppaccess-account-row-links">
				<button type="button" class="ppaccess-link-button" data-ppaccess-account-action="copy-rss-feed"><?php esc_html_e( 'Copy link', 'paywallproject' ); ?></button>
				<button type="button" class="ppaccess-link-button ppaccess-link-button--quiet" data-ppaccess-account-action="regenerate-rss-feed"><?php esc_html_e( 'Reset link', 'paywallproject' ); ?></button>
			</div>
		</div>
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
	 * A reader with add-ons is offered to cancel them too, ticked by default:
	 * each is its own subscription and would otherwise keep renewing.
	 *
	 * @param int $user_id Current user ID.
	 * @return string HTML.
	 */
	private function render_cancel_modal( int $user_id ): string {
		$view   = $this->extras_view();
		$addons = $view ? $view->renewing_names( $user_id ) : array();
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
				<?php if ( array() !== $addons ) : ?>
					<label class="ppaccess-modal__option">
						<input type="checkbox" data-ppaccess-cancel-addons checked>
						<span>
							<?php
							/* translators: %s: the reader's add-ons, comma separated. */
							echo esc_html( sprintf( __( 'Also cancel my add-ons (%s). Each one stays until the end of the period you paid for.', 'paywallproject' ), implode( ', ', $addons ) ) );
							?>
						</span>
					</label>
				<?php endif; ?>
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
	 * "Resume subscription?" with "Also keep my add-ons", ticked, when the
	 * reader has add-ons set to end: usually because they were cancelled
	 * along with the plan. Nothing when there are none; Resume then acts
	 * straight away.
	 *
	 * @param int $user_id Current user ID.
	 * @return string HTML.
	 */
	private function render_resume_modal( int $user_id ): string {
		$view   = $this->extras_view();
		$ending = $view ? $view->ending_names( $user_id ) : array();
		if ( array() === $ending ) {
			return '';
		}
		ob_start();
		?>
		<div class="ppaccess-modal" data-ppaccess-modal="resume" hidden>
			<div class="ppaccess-modal__backdrop" data-ppaccess-modal-close></div>
			<div class="ppaccess-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="ppaccess-resume-modal-title">
				<h3 class="ppaccess-modal__title" id="ppaccess-resume-modal-title"><?php esc_html_e( 'Resume your subscription?', 'paywallproject' ); ?></h3>
				<p class="ppaccess-modal__body"><?php esc_html_e( 'It will renew as usual at the end of the current period.', 'paywallproject' ); ?></p>
				<label class="ppaccess-modal__option">
					<input type="checkbox" data-ppaccess-resume-addons checked>
					<span>
						<?php
						/* translators: %s: the reader's add-ons that are set to end, comma separated. */
						echo esc_html( sprintf( __( 'Also keep my add-ons (%s). They renew as usual too.', 'paywallproject' ), implode( ', ', $ending ) ) );
						?>
					</span>
				</label>
				<div class="ppaccess-modal__actions">
					<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-modal-close><?php esc_html_e( 'Not now', 'paywallproject' ); ?></button>
					<button type="button" class="ppaccess-button" data-ppaccess-account-action="resume" data-ppaccess-confirmed="1"><?php esc_html_e( 'Resume', 'paywallproject' ); ?></button>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The Group account tab: the group and its seats, a row per member, and
	 * Add a member in a dialog. A member sees which group they belong to.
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
		$html    = '';
		usort(
			$members,
			static fn( $a, $b ): int => (int) ( GroupAccount::ROLE_OWNER !== get_user_meta( $a->ID, GroupAccount::USER_META_ROLE, true ) )
				<=> (int) ( GroupAccount::ROLE_OWNER !== get_user_meta( $b->ID, GroupAccount::USER_META_ROLE, true ) )
		);

		// After adding, removing or resending, the handler comes back here
		// with a notice; the tab script opens this tab when it finds one.
		if ( isset( $_GET['ppaccess_group_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice text, escaped on output.
			$html .= '<div class="ppaccess-account-notice" role="status" data-ppaccess-tab-notice>' . esc_html( sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_group_notice'] ) ) ) . '</div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice text, escaped on output.
		}

		if ( GroupAccount::ROLE_OWNER !== $role ) {
			$owner = get_user_by( 'id', $group->owner_id );
			$html .= '<section class="ppaccess-account-section ppaccess-group" data-ppaccess-group>';
			$html .= '<h2 class="ppaccess-account-section-title">' . esc_html__( 'Group account', 'paywallproject' ) . '</h2>';
			$html .= '<div class="ppaccess-account-rows"><div class="ppaccess-account-row"><div>';
			$html .= '<span class="ppaccess-account-row-label">' . esc_html( $group->name ) . '</span>';
			$html .= '<span class="ppaccess-account-row-value">' . esc_html__( 'Your access comes with this group.', 'paywallproject' ) . '</span>';
			$html .= '</div></div>';
			if ( $owner ) {
				$html .= '<div class="ppaccess-account-row"><div><span class="ppaccess-account-row-label">' . esc_html__( 'Group owner', 'paywallproject' ) . '</span><span class="ppaccess-account-row-value">' . esc_html( $owner->user_email ) . '</span></div></div>';
			}
			return $html . '</div></section>';
		}

		$used  = count( $members );
		$seats = max( 1, (int) $group->seats );
		$html .= '<section class="ppaccess-account-section ppaccess-group" data-ppaccess-group>';
		$html .= '<h2 class="ppaccess-account-section-title">' . esc_html__( 'Group account', 'paywallproject' ) . '</h2>';
		$html .= '<div class="ppaccess-account-rows"><div class="ppaccess-account-row ppaccess-group-seats"><div>';
		$html .= '<span class="ppaccess-account-row-label">' . esc_html( '' !== $group->name ? $group->name : __( 'Your group', 'paywallproject' ) ) . '</span>';
		/* translators: 1: used seats, 2: total seats */
		$html .= '<span class="ppaccess-account-row-value">' . esc_html( sprintf( __( 'Using %1$d of %2$d seats.', 'paywallproject' ), $used, (int) $group->seats ) ) . '</span>';
		$html .= '<span class="ppaccess-group-meter" aria-hidden="true"><span style="width:' . esc_attr( (string) min( 100, (int) round( 100 * $used / $seats ) ) ) . '%"></span></span>';
		$html .= '</div></div></div></section>';

		$html .= '<section class="ppaccess-account-section ppaccess-group-members" data-ppaccess-group-members>';
		$html .= '<h2 class="ppaccess-account-section-title">' . esc_html__( 'Members', 'paywallproject' ) . '</h2>';
		$html .= '<div class="ppaccess-account-rows">';
		foreach ( $members as $member ) {
			$m_role   = (string) get_user_meta( $member->ID, GroupAccount::USER_META_ROLE, true );
			$m_status = (string) get_user_meta( $member->ID, GroupAccount::USER_META_STATUS, true );
			$m_name   = trim( $member->first_name . ' ' . $member->last_name );
			$badge    = '';
			if ( GroupAccount::ROLE_OWNER === $m_role ) {
				$badge = '<span class="ppaccess-badge ppaccess-badge--off">' . esc_html__( 'Owner', 'paywallproject' ) . '</span>';
			} elseif ( GroupAccount::MEMBER_STATUS_PENDING === $m_status ) {
				$badge = '<span class="ppaccess-badge ppaccess-badge--warn">' . esc_html__( 'Invited', 'paywallproject' ) . '</span>';
			}
			$links = '';
			if ( GroupAccount::MEMBER_STATUS_PENDING === $m_status ) {
				$links .= '<a class="ppaccess-link-button" href="' . esc_url( wp_nonce_url( add_query_arg( 'ppaccess_group_resend', $member->ID ), 'ppaccess_group_resend', 'ppaccess_resend_nonce' ) ) . '">' . esc_html__( 'Resend invite', 'paywallproject' ) . '</a>';
			}
			if ( GroupAccount::ROLE_MEMBER === $m_role ) {
				$links .= '<a class="ppaccess-link-button ppaccess-link-button--quiet" href="' . esc_url( wp_nonce_url( add_query_arg( 'ppaccess_group_remove', $member->ID ), 'ppaccess_group_remove', 'ppaccess_remove_nonce' ) ) . '">' . esc_html__( 'Remove', 'paywallproject' ) . '</a>';
			}
			$html .= '<div class="ppaccess-account-row" data-ppaccess-group-member="' . esc_attr( (string) $member->ID ) . '"><div>';
			$html .= '<span class="ppaccess-account-row-label ppaccess-subbox-head">' . esc_html( '' !== $m_name ? $m_name : $member->user_email ) . $badge . '</span>';
			$html .= '<span class="ppaccess-account-row-value">' . esc_html( $member->user_email ) . '</span>';
			$html .= '</div>' . ( '' !== $links ? '<div class="ppaccess-account-row-links">' . $links . '</div>' : '' ) . '</div>';
		}
		$html .= '</div>';

		if ( $group->has_open_seats() ) {
			$html .= '<button type="button" class="ppaccess-add-row ppaccess-group-add" data-ppaccess-open-modal="group-add-member"><span aria-hidden="true">+</span> ' . esc_html__( 'Add a member', 'paywallproject' ) . '</button>';
			$html .= $this->group_add_member_dialog();
		} else {
			$html .= '<p class="ppaccess-group-full">' . esc_html__( 'All seats are filled.', 'paywallproject' ) . '</p>';
		}
		return $html . '</section>';
	}

	/**
	 * The Add a member dialog. It posts the same form the group dashboard
	 * does, so the existing handler adds the member and sends the invite.
	 *
	 * @return string HTML.
	 */
	private function group_add_member_dialog(): string {
		$title  = __( 'Add a member', 'paywallproject' );
		$fields = array(
			'ppaccess_first_name' => array( __( 'First name', 'paywallproject' ), 'text', 'given-name' ),
			'ppaccess_last_name'  => array( __( 'Last name', 'paywallproject' ), 'text', 'family-name' ),
			'ppaccess_email'      => array( __( 'Email address', 'paywallproject' ), 'email', 'email' ),
		);
		$html   = '<div class="ppaccess-modal" data-ppaccess-modal="group-add-member" hidden>';
		$html  .= '<div class="ppaccess-modal__backdrop" data-ppaccess-modal-close></div>';
		$html  .= '<div class="ppaccess-modal__dialog ppaccess-modal__dialog--wide ppaccess-profile-dialog" role="dialog" aria-modal="true" aria-label="' . esc_attr( $title ) . '">';
		$html  .= '<h3 class="ppaccess-modal__title">' . esc_html( $title ) . '</h3>';
		$html  .= '<form class="ppaccess-group-add-member" method="post" action="">' . wp_nonce_field( 'ppaccess_group_add_member', 'ppaccess_group_nonce', true, false );
		foreach ( $fields as $name => $field ) {
			$id    = 'ppaccess-group-' . str_replace( 'ppaccess_', '', $name );
			$html .= '<div class="ppaccess-form-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $field[0] ) . '</label><input id="' . esc_attr( $id ) . '" type="' . esc_attr( $field[1] ) . '" name="' . esc_attr( $name ) . '" class="ppaccess-input" autocomplete="' . esc_attr( $field[2] ) . '" required></div>';
		}
		$html .= '<p class="ppaccess-group-add-note">' . esc_html__( 'We’ll email them an invitation to join.', 'paywallproject' ) . '</p>';
		$html .= '<div class="ppaccess-modal__actions">';
		$html .= '<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-modal-close>' . esc_html__( 'Not now', 'paywallproject' ) . '</button>';
		$html .= '<button type="submit" class="ppaccess-button">' . esc_html__( 'Add member', 'paywallproject' ) . '</button>';
		$html .= '</div></form></div></div>';
		return $html;
	}
}
