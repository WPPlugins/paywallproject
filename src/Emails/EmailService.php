<?php
/**
 * Email service.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Emails;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\Settings;

/**
 * Email service.
 *
 * @package PaywallProjectAccess
 */
final class EmailService {

	public const TEMPLATES = array(
		'new_subscriber'              => 'New subscriber welcome',
		'admin_new_subscriber'        => 'Admin: new subscriber',
		'admin_payment_succeeded'     => 'Admin: payment succeeded',
		'admin_subscription_canceled' => 'Admin: subscription canceled',
		'admin_subscription_expired'  => 'Admin: subscription expired',
		'renewal_reminder'            => 'Renewal reminder',
		'renewal_notice'              => 'Upcoming renewal notice',
		'double_opt_in'               => 'Double opt-in confirmation',
		'otp_code'                    => 'Email verification code',
		'checkout_resume'             => 'Finish checkout sign-in link',
		'abandoned_checkout'          => 'Abandoned checkout reminder',
		'abandoned_checkout_second'   => 'Abandoned checkout reminder (second)',
		'gift_subscription'           => 'Gift subscription delivery',
		'gift_recipient'              => 'Gift recipient redemption',
		'gift_purchaser'              => 'Gift purchaser receipt',
		'admin_gift_subscription'     => 'Admin: gift subscription',
		'admin_shipping_changed'      => 'Admin: shipping address changed',
		'article_gift'                => 'Gift article link',
		'payment_failed'              => 'Payment failed',
		'cancellation'                => 'Cancellation confirmation',
		'group_invitation'            => 'Group account invitation',
		'group_removal'               => 'Group account removal',
		'extra_order_admin'           => 'Admin: new product order',
		'extra_shipped'               => 'Order shipped',
		'extra_needs_approval'        => 'Add-on waiting for approval',
	);

	/**
	 * Who gets each template and when, shown to admins in the email editor.
	 *
	 * Every key in TEMPLATES needs an entry: a template added without one fails
	 * the unit tests. Keep each part to one plain sentence or two, and true to
	 * the code that sends the template.
	 *
	 * @return array<string,array{who:string,when:string}>
	 */
	public static function descriptions(): array {
		$admins = __( 'The admin notification address(es) from Settings, or the site admin email when none is set.', 'paywallproject' );
		$nobody = __( 'Nobody at the moment.', 'paywallproject' );

		return array(
			'new_subscriber'              => array(
				'who'  => __( 'The reader.', 'paywallproject' ),
				'when' => __( 'Once, the first time their account becomes active on any plan, free or paid. Admins can resend it from the subscriber’s page.', 'paywallproject' ),
			),
			'admin_new_subscriber'        => array(
				'who'  => $admins,
				'when' => __( 'When a reader’s account becomes active for the first time, or a subscriber switches plans. You can limit it to some plans below.', 'paywallproject' ),
			),
			'admin_payment_succeeded'     => array(
				'who'  => $admins,
				'when' => __( 'After every successful payment above zero, including renewals.', 'paywallproject' ),
			),
			'admin_subscription_canceled' => array(
				'who'  => $admins,
				'when' => __( 'When a subscription’s status changes to canceled. A cancellation scheduled for the end of the paid period sends it only when it takes effect.', 'paywallproject' ),
			),
			'admin_subscription_expired'  => array(
				'who'  => $admins,
				'when' => __( 'For one-time (non-renewing) plans only: the set number of days before or after a subscriber’s access ends. Once per subscriber.', 'paywallproject' ),
			),
			'renewal_reminder'            => array(
				'who'  => __( 'Readers on a one-time (non-renewing) plan, and readers marked to re-subscribe after an import, until they subscribe. Other readers on renewing plans never get it.', 'paywallproject' ),
				'when' => __( 'Before their access ends, once at each number of days you set below.', 'paywallproject' ),
			),
			'renewal_notice'              => array(
				'who'  => __( 'Readers on the renewing levels you tick below whose Stripe subscription is set to renew. Nobody until you tick a level.', 'paywallproject' ),
				'when' => __( 'Before Stripe charges their renewal (or the first payment after a trial), once at each number of days you set below. It gives the date and the amount Stripe will charge.', 'paywallproject' ),
			),
			'double_opt_in'               => array(
				'who'  => $nobody,
				'when' => __( 'No sign-up sends this email now. Free sign-ups confirm their address with the “Email verification code” email instead.', 'paywallproject' ),
			),
			'otp_code'                    => array(
				'who'  => __( 'Someone without an account who signs up for a free plan.', 'paywallproject' ),
				'when' => __( 'When they enter their email at sign-up. It holds a 6-digit code that proves the address is theirs.', 'paywallproject' ),
			),
			'checkout_resume'             => array(
				'who'  => __( 'A reader whose checkout created an account but never paid, for example because they left Stripe’s checkout page, their card was declined, or they didn’t finish a bank check. Never sent to admins or editors.', 'paywallproject' ),
				'when' => __( 'When they ask for a sign-in link at checkout. The link signs them in and returns them to the same plan’s checkout. Readers who have paid before get the plain “Your sign-in link” email instead.', 'paywallproject' ),
			),
			'abandoned_checkout'          => array(
				'who'  => __( 'A reader who entered their email at checkout and left without paying. Current subscribers and readers who unsubscribed don’t get it.', 'paywallproject' ),
				'when' => __( 'The set number of hours after they left, only while checkout reminders are on and a postal address is set.', 'paywallproject' ),
			),
			'abandoned_checkout_second'   => array(
				'who'  => __( 'The same readers as the first reminder, if they still haven’t paid.', 'paywallproject' ),
				'when' => __( 'Later than the first reminder, at the hours you set, and only when you choose to send two reminders.', 'paywallproject' ),
			),
			'gift_subscription'           => array(
				'who'  => $nobody,
				'when' => __( 'No gift sends this email now. Gift purchases use “Gift recipient redemption” and “Gift purchaser receipt” instead.', 'paywallproject' ),
			),
			'gift_recipient'              => array(
				'who'  => __( 'The person a gift subscription is for.', 'paywallproject' ),
				'when' => __( 'On the delivery date the buyer chose, or right after purchase when there is none. Admins can resend it.', 'paywallproject' ),
			),
			'gift_purchaser'              => array(
				'who'  => __( 'The person who bought a gift subscription.', 'paywallproject' ),
				'when' => __( 'Right after their payment goes through.', 'paywallproject' ),
			),
			'admin_gift_subscription'     => array(
				'who'  => $admins,
				'when' => __( 'Right after someone pays for a gift subscription.', 'paywallproject' ),
			),
			'admin_shipping_changed'      => array(
				'who'  => $admins,
				'when' => __( 'When a reader changes their shipping address in My Account. Readers can only do that when Settings → Stripe lets them.', 'paywallproject' ),
			),
			'article_gift'                => array(
				'who'  => __( 'The person a subscriber gifts an article to.', 'paywallproject' ),
				'when' => __( 'When the subscriber gifts an article and enters that person’s email. A gift link made without an email sends nothing.', 'paywallproject' ),
			),
			'payment_failed'              => array(
				'who'  => __( 'The reader whose renewal failed.', 'paywallproject' ),
				'when' => __( 'When a renewal of their plan, an add-on level or a recurring product cannot be charged. Once per renewal, at the first failed attempt.', 'paywallproject' ),
			),
			'cancellation'                => array(
				'who'  => __( 'A reader who cancels their plan.', 'paywallproject' ),
				'when' => __( 'When their plan is set to end at the close of the period they paid for, whether they canceled in My Account, you canceled at period end, or it was canceled in Stripe. It says the date their access ends. Off until you turn it on.', 'paywallproject' ),
			),
			'group_invitation'            => array(
				'who'  => __( 'A person added to a group account.', 'paywallproject' ),
				'when' => __( 'When the group owner or an admin adds them with an invite, or resends the invite.', 'paywallproject' ),
			),
			'group_removal'               => array(
				'who'  => __( 'A member removed from a group account.', 'paywallproject' ),
				'when' => __( 'When the group owner removes them.', 'paywallproject' ),
			),
			'extra_order_admin'           => array(
				'who'  => $admins,
				'when' => __( 'When a reader buys products, so you know what to mail. Listed on Shipping too.', 'paywallproject' ),
			),
			'extra_shipped'               => array(
				'who'  => __( 'A reader whose order was marked shipped.', 'paywallproject' ),
				'when' => __( 'When you mark their order shipped on the Shipping page with the email box ticked. For a gift the recipient hasn’t claimed yet, it goes to the person who bought it.', 'paywallproject' ),
			),
			'extra_needs_approval'        => array(
				'who'  => __( 'A reader whose bank held the first charge for a monthly or yearly add-on.', 'paywallproject' ),
				'when' => __( 'After a checkout on Stripe’s page, when the bank asks the reader to approve the add-on’s charge.', 'paywallproject' ),
			),
		);
	}

	/**
	 * Who gets one template and when.
	 *
	 * @param string $key Template key.
	 * @return array{who:string,when:string} Empty strings for an unknown key.
	 */
	public static function description( string $key ): array {
		return self::descriptions()[ $key ] ?? array(
			'who'  => '',
			'when' => '',
		);
	}

	/**
	 * A template's name in the site language, for the email editor.
	 * TEMPLATES keeps the English names as stable labels.
	 *
	 * @param string $key Template key from TEMPLATES.
	 */
	public static function template_label( string $key ): string {
		$labels = array(
			'new_subscriber'              => __( 'New subscriber welcome', 'paywallproject' ),
			'admin_new_subscriber'        => __( 'Admin: new subscriber', 'paywallproject' ),
			'admin_payment_succeeded'     => __( 'Admin: payment succeeded', 'paywallproject' ),
			'admin_subscription_canceled' => __( 'Admin: subscription canceled', 'paywallproject' ),
			'admin_subscription_expired'  => __( 'Admin: subscription expired', 'paywallproject' ),
			'renewal_reminder'            => __( 'Renewal reminder', 'paywallproject' ),
			'renewal_notice'              => __( 'Upcoming renewal notice', 'paywallproject' ),
			'double_opt_in'               => __( 'Double opt-in confirmation', 'paywallproject' ),
			'otp_code'                    => __( 'Email verification code', 'paywallproject' ),
			'checkout_resume'             => __( 'Finish checkout sign-in link', 'paywallproject' ),
			'abandoned_checkout'          => __( 'Abandoned checkout reminder', 'paywallproject' ),
			'abandoned_checkout_second'   => __( 'Abandoned checkout reminder (second)', 'paywallproject' ),
			'gift_subscription'           => __( 'Gift subscription delivery', 'paywallproject' ),
			'gift_recipient'              => __( 'Gift recipient redemption', 'paywallproject' ),
			'gift_purchaser'              => __( 'Gift purchaser receipt', 'paywallproject' ),
			'admin_gift_subscription'     => __( 'Admin: gift subscription', 'paywallproject' ),
			'admin_shipping_changed'      => __( 'Admin: shipping address changed', 'paywallproject' ),
			'article_gift'                => __( 'Gift article link', 'paywallproject' ),
			'payment_failed'              => __( 'Payment failed', 'paywallproject' ),
			'cancellation'                => __( 'Cancellation confirmation', 'paywallproject' ),
			'group_invitation'            => __( 'Group account invitation', 'paywallproject' ),
			'group_removal'               => __( 'Group account removal', 'paywallproject' ),
			'extra_order_admin'           => __( 'Admin: new product order', 'paywallproject' ),
			'extra_shipped'               => __( 'Order shipped', 'paywallproject' ),
			'extra_needs_approval'        => __( 'Add-on waiting for approval', 'paywallproject' ),
		);
		return $labels[ $key ] ?? (string) ( self::TEMPLATES[ $key ] ?? $key );
	}

	public const OPTION_TEMPLATES = 'ppaccess_email_templates';

	/**
	 * Option storing per-level template overrides, keyed by level id then template key.
	 */
	public const OPTION_LEVEL_OVERRIDES = 'ppaccess_email_level_overrides';

	/**
	 * Template keys that can be overridden per level. The resolver is generic; this
	 * list controls which templates expose a per-level override in the admin UI.
	 */
	public const LEVEL_OVERRIDABLE = array( 'new_subscriber' );

	/**
	 * Last error message.
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings instance.
	 * @param Logger   $logger Logger instance.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Logger $logger
	) {}

	/**
	 * Get last error.
	 *
	 * @return string
	 */
	public function last_error(): string {
		return $this->last_error;
	}

	/**
	 * Resolve the configured admin-notification recipients.
	 *
	 * Reads the plugin's "Admin notification email(s)" setting (comma
	 * separated, supports multiple addresses) and falls back to the WordPress
	 * site admin_email. When the email is about a reader on a level, the
	 * addresses set to hear about that level ("Notifications for certain
	 * levels") are added. Returns sanitized, de-duplicated addresses.
	 *
	 * @param int $level_id Level the email is about; 0 when none.
	 * @return string[]
	 */
	public function admin_recipients( int $level_id = 0 ): array {
		$setting = (string) $this->settings->get( 'admin_notification_email', '' );
		$raw     = '' !== $setting ? $setting : (string) get_option( 'admin_email', '' );
		$emails  = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $raw ) ) ) );
		if ( $level_id > 0 ) {
			foreach ( self::sanitize_level_recipients( $this->settings->get( 'admin_level_recipients', array() ) ) as $row ) {
				if ( in_array( $level_id, $row['levels'], true ) ) {
					$emails[] = $row['email'];
				}
			}
		}
		$seen = array();
		foreach ( $emails as $email ) {
			$seen[ strtolower( $email ) ] ??= $email;
		}
		return array_values( $seen );
	}

	/**
	 * Clean the "Notifications for certain levels" rows: an address and the
	 * levels it hears about. Rows missing either are dropped.
	 *
	 * @param mixed $value Rows as posted or stored.
	 * @return array<int,array{email:string,levels:int[]}>
	 */
	public static function sanitize_level_recipients( mixed $value ): array {
		$rows = array();
		foreach ( is_array( $value ) ? $value : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$email  = sanitize_email( trim( (string) ( $row['email'] ?? '' ) ) );
			$levels = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $row['levels'] ?? array() ) ) ) ) );
			if ( '' !== $email && array() !== $levels ) {
				$rows[] = array(
					'email'  => $email,
					'levels' => $levels,
				);
			}
		}
		return $rows;
	}

	/**
	 * Send email.
	 *
	 * @param string   $template Template key.
	 * @param string   $to Recipient email.
	 * @param array    $vars Template variables.
	 * @param int|null $user_id User ID.
	 * @param int|null $level_id Level ID, to resolve a per-level template override.
	 * @param string[] $headers  Extra mail headers, such as List-Unsubscribe.
	 * @param array    $draft    Unsaved subject and/or body to send in place of the
	 *                           stored ones (the Emails screen's test send).
	 * @return bool
	 */
	public function send( string $template, string $to, array $vars = array(), ?int $user_id = null, ?int $level_id = null, array $headers = array(), array $draft = array() ): bool {
		$this->last_error = '';

		// Auto-fill the common subscriber/customer merge vars so every
		// user-context email exposes the same tags (name, email, phone, shipping,
		// billing). Explicitly passed $vars always win over the auto-filled ones.
		if ( $user_id ) {
			$vars = array_merge( $this->subscriber_merge_vars( (int) $user_id ), $vars );
		}

		// Integrations can make a contextual decision (for example, a
		// WooCommerce level may opt out of the duplicate Paywall welcome email)
		// without replacing EmailService or changing existing callers. A skipped
		// send is logged through the same path as other disabled templates.
		$should_send = apply_filters( 'ppaccess_email_should_send', true, $template, $user_id, $level_id, $vars );
		if ( ! $should_send ) {
			$this->last_error = __( 'Email send skipped by integration.', 'paywallproject' );
			$this->log_send( $template, $to, '', 'skipped', $this->last_error, $user_id );
			return false;
		}

		$tpl = array_merge( $this->template( $template, $level_id ), array_intersect_key( $draft, array_flip( array( 'subject', 'body' ) ) ) );
		if ( ! ( $tpl['enabled'] ?? true ) ) {
			$this->last_error = __( 'Email template is disabled.', 'paywallproject' );
			$this->log_send( $template, $to, (string) ( $tpl['subject'] ?? '' ), 'skipped', $this->last_error, $user_id );
			return false;
		}
		$subject = $this->merge( (string) ( $tpl['subject'] ?? '' ), $vars );
		$body    = $this->merge( (string) ( $tpl['body'] ?? '' ), $vars );

		// wpautop() turns blank lines into <p>/<br>, which is right for the
		// simple default templates but wrecks a hand-authored full HTML email —
		// the newlines in its <head>/<style>/preheader become empty paragraphs
		// and open a large gap above the content. Skip it when the body is
		// already structured markup and let the author's own layout stand.
		if ( ! $this->is_structured_html( $body ) ) {
			$body = wpautop( $body );
		}
		$body    = apply_filters( 'ppaccess_email_body', $body, $template, $vars );
		$subject = apply_filters( 'ppaccess_email_subject', $subject, $template, $vars );

		$headers = array_merge( array( 'Content-Type: text/html; charset=UTF-8' ), $headers );
		$from    = (string) $this->settings->get( 'from_email', '' );
		$name    = (string) $this->settings->get( 'from_name', '' );
		if ( $from && is_email( $from ) ) {
			$headers[] = sprintf( 'From: %s <%s>', $name ? $name : get_bloginfo( 'name' ), $from );
		}

		$mail_error = '';
		$on_failure = static function ( $error ) use ( &$mail_error ): void {
			if ( is_object( $error ) && method_exists( $error, 'get_error_message' ) ) {
				$mail_error = (string) $error->get_error_message();
			}
		};
		if ( function_exists( 'add_action' ) ) {
			add_action( 'wp_mail_failed', $on_failure, 10, 1 );
		}
		$sent = wp_mail( $to, $subject, $body, $headers );
		if ( function_exists( 'remove_action' ) ) {
			remove_action( 'wp_mail_failed', $on_failure, 10 );
		}

		$status           = $sent ? 'sent' : 'failed';
		$error            = $sent ? null : ( '' !== $mail_error ? $mail_error : 'wp_mail_failed' );
		$this->last_error = $error ? $error : '';

		$this->log_send( $template, $to, $subject, $status, $error, $user_id );
		return (bool) $sent;
	}

	/**
	 * Record an email that was deliberately not sent, with the reason, in the
	 * email log.
	 *
	 * @param string   $template Template key.
	 * @param string   $to       Recipient.
	 * @param string   $reason   Why it was not sent.
	 * @param int|null $user_id  User ID.
	 * @return void
	 */
	public function log_skipped( string $template, string $to, string $reason, ?int $user_id = null ): void {
		$this->log_send( $template, $to, (string) ( $this->template( $template )['subject'] ?? '' ), 'skipped', $reason, $user_id );
	}

	/**
	 * Log email send.
	 *
	 * @param string      $template Template key.
	 * @param string      $to Recipient email.
	 * @param string      $subject Email subject.
	 * @param string      $status Send status.
	 * @param string|null $error Error message.
	 * @param int|null    $user_id User ID.
	 */
	private function log_send( string $template, string $to, string $subject, string $status, ?string $error = null, ?int $user_id = null ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'ppaccess_email_log',
			array(
				'user_id'    => $user_id,
				'template'   => $template,
				'subject'    => $subject,
				'to_email'   => $to,
				'status'     => $status,
				'error'      => $error,
				'created_at' => current_time( 'mysql', true ),
			)
		);

		$this->logger->debug(
			'email.send',
			array(
				'template' => $template,
				'to'       => $to,
				'status'   => $status,
				'error'    => $error,
			),
			$user_id
		);
	}

	/**
	 * Get template, optionally resolving a per-level override.
	 *
	 * @param string   $key Template key.
	 * @param int|null $level_id Level id to resolve an override for, or null for the global template.
	 * @return array
	 */
	public function template( string $key, ?int $level_id = null ): array {
		$defaults = $this->defaults();
		$default  = $defaults[ $key ] ?? array(
			'subject' => '',
			'body'    => '',
			'enabled' => true,
		);
		$all      = (array) get_option( self::OPTION_TEMPLATES, array() );
		$global   = array_merge( $default, $all[ $key ] ?? array() );

		if ( $level_id && $this->supports_level_override( $key ) ) {
			$override = $this->level_template( $level_id, $key );
			if ( null !== $override ) {
				return array_merge( $global, $override );
			}
		}

		return $global;
	}

	/**
	 * Marks that the cancellation email was switched off once on upgrade.
	 */
	public const CANCELLATION_OFF_ONCE = 'ppaccess_cancellation_email_off_once';

	/**
	 * Switch the cancellation email off once, on the upgrade that starts
	 * sending it. Before 4.7.0 nothing sent it, so a template saved with
	 * "Send this email" ticked would otherwise start emailing readers by
	 * itself. Runs once per site; a publisher who turns it on keeps it on.
	 *
	 * @return void
	 */
	public static function turn_off_cancellation_once(): void {
		if ( get_option( self::CANCELLATION_OFF_ONCE ) ) {
			return;
		}
		$all = (array) get_option( self::OPTION_TEMPLATES, array() );
		if ( isset( $all['cancellation'] ) && is_array( $all['cancellation'] ) ) {
			$all['cancellation']['enabled'] = false;
			update_option( self::OPTION_TEMPLATES, $all, false );
		}
		update_option( self::CANCELLATION_OFF_ONCE, 1, false );
	}

	/**
	 * Update template.
	 *
	 * @param string $key Template key.
	 * @param array  $template Template data.
	 */
	public function update_template( string $key, array $template ): void {
		$all         = (array) get_option( self::OPTION_TEMPLATES, array() );
		$all[ $key ] = array_merge( $all[ $key ] ?? array(), $template );
		update_option( self::OPTION_TEMPLATES, $all, false );
	}

	/**
	 * Sanitize an email template body.
	 *
	 * Email templates are legitimately full HTML documents — they need
	 * <!DOCTYPE>, <html>, <head>, <style> (media queries, @import), and inline
	 * VML for Outlook. wp_kses_post() strips all of that and dumps <style>
	 * contents out as visible text, so a pasted responsive email is mangled.
	 *
	 * Mirror WordPress core's own post-content policy: trust the raw HTML when
	 * the editor has the unfiltered_html capability (admins on single-site,
	 * super admins on multisite), and fall back to wp_kses_post otherwise.
	 *
	 * @param string $body Raw submitted body.
	 * @return string Sanitized body.
	 */
	public function sanitize_body( string $body ): string {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return $body;
		}
		return wp_kses_post( $body );
	}

	/**
	 * Send a template to one address with sample merge values.
	 *
	 * @param string $key        Template key.
	 * @param string $to         Recipient.
	 * @param int    $level_id   Level whose version to send, 0 for the default.
	 * @param string $level_name Name for the level merge tag.
	 * @param array  $draft      The editor's unsaved subject and body, so the test
	 *                           matches the preview rather than the last save.
	 * @return bool Whether the mail was handed off.
	 */
	public function send_test( string $key, string $to, int $level_id, string $level_name, array $draft = array() ): bool {
		return $this->send(
			$key,
			$to,
			array(
				'user_email'       => $to,
				'level_name'       => $level_name,
				'expires_date'     => wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
				'days_remaining'   => '14',
				'sender_name'      => 'Test Sender',
				'redeem_link'      => home_url( '/' ),
				'invite_link'      => home_url( '/' ),
				'group_name'       => 'Test Group',
				'confirm_link'     => home_url( '/' ),
				'resume_link'      => home_url( '/' ),
				'link_expires'     => __( '1 hour', 'paywallproject' ),
				'first_name'       => 'Sam',
				'level_price'      => '$5.00 / month',
				'coupon_code'      => 'WELCOME10',
				'coupon_line'      => __( 'Use code WELCOME10 for 10% off. It’s already applied when you use the link above.', 'paywallproject' ),
				'unsubscribe_link' => home_url( '/' ),
				'business_address' => '123 Main Street, Springfield',
			),
			null,
			$level_id > 0 ? $level_id : null,
			array(),
			$draft
		);
	}

	/**
	 * Whether a template key supports per-level overrides.
	 *
	 * @param string $key Template key.
	 * @return bool
	 */
	public function supports_level_override( string $key ): bool {
		return in_array( $key, self::LEVEL_OVERRIDABLE, true );
	}

	/**
	 * Whether a level has a custom override stored for a template.
	 *
	 * @param int    $level_id Level id.
	 * @param string $key Template key.
	 * @return bool
	 */
	public function has_level_override( int $level_id, string $key ): bool {
		return null !== $this->level_template( $level_id, $key );
	}

	/**
	 * Get a level-specific template override, or null when none is stored.
	 *
	 * @param int    $level_id Level id.
	 * @param string $key Template key.
	 * @return array|null
	 */
	public function level_template( int $level_id, string $key ): ?array {
		$overrides = (array) get_option( self::OPTION_LEVEL_OVERRIDES, array() );
		$row       = $overrides[ $level_id ][ $key ] ?? null;
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Create or update a level-specific template override.
	 *
	 * @param int    $level_id Level id.
	 * @param string $key Template key.
	 * @param array  $template Template data (subject, body, enabled).
	 */
	public function update_level_template( int $level_id, string $key, array $template ): void {
		$overrides                      = (array) get_option( self::OPTION_LEVEL_OVERRIDES, array() );
		$existing                       = $overrides[ $level_id ][ $key ] ?? array();
		$overrides[ $level_id ][ $key ] = array_merge( $existing, $template );
		update_option( self::OPTION_LEVEL_OVERRIDES, $overrides, false );
	}

	/**
	 * Remove a level-specific override for a single template (revert to global).
	 *
	 * @param int    $level_id Level id.
	 * @param string $key Template key.
	 */
	public function delete_level_template( int $level_id, string $key ): void {
		$overrides = (array) get_option( self::OPTION_LEVEL_OVERRIDES, array() );
		if ( ! isset( $overrides[ $level_id ][ $key ] ) ) {
			return;
		}
		unset( $overrides[ $level_id ][ $key ] );
		if ( empty( $overrides[ $level_id ] ) ) {
			unset( $overrides[ $level_id ] );
		}
		update_option( self::OPTION_LEVEL_OVERRIDES, $overrides, false );
	}

	/**
	 * Remove all email configuration tied to a level when it is deleted.
	 *
	 * This includes per-level template overrides and the level lists of the
	 * admin new-subscriber notification and the renewal notice. Leaving a deleted ID in that
	 * list makes the UI show no checked levels while runtime filtering still
	 * treats the non-empty list as restrictive.
	 *
	 * @param int $level_id Level id.
	 */
	public function delete_level_overrides( int $level_id ): void {
		$overrides = (array) get_option( self::OPTION_LEVEL_OVERRIDES, array() );
		if ( isset( $overrides[ $level_id ] ) ) {
			unset( $overrides[ $level_id ] );
			update_option( self::OPTION_LEVEL_OVERRIDES, $overrides, false );
		}

		$templates = (array) get_option( self::OPTION_TEMPLATES, array() );
		$changed   = false;
		foreach ( array( 'admin_new_subscriber', 'renewal_notice' ) as $key ) {
			$selected = $templates[ $key ]['levels'] ?? null;
			if ( ! is_array( $selected ) || ! in_array( $level_id, array_map( 'intval', $selected ), true ) ) {
				continue;
			}
			$templates[ $key ]['levels'] = array_values(
				array_filter( $selected, static fn( mixed $id ): bool => (int) $id !== $level_id )
			);
			$changed                     = true;
		}
		if ( $changed ) {
			update_option( self::OPTION_TEMPLATES, $templates, false );
		}
	}

	/**
	 * Get default templates.
	 *
	 * @return array
	 */
	public function defaults(): array {
		// Defaults only: a template saved on the Emails screen replaces these.
		// Translators must keep each {placeholder} exactly as it is.
		return array(
			'new_subscriber'              => array(
				'subject' => __( 'Welcome to {site_name}', 'paywallproject' ),
				'body'    => __( "Hi {user_email},\n\nThanks for subscribing to {level_name}. Your subscription is active.", 'paywallproject' ),
				'enabled' => true,
			),
			'admin_new_subscriber'        => array(
				'subject' => __( 'New subscriber: {user_email}', 'paywallproject' ),
				'body'    => __( "A new subscriber just signed up.\n\nEmail: {user_email}\nLevel: {level_name}\nShipping address: {shipping_address}", 'paywallproject' ),
				'enabled' => true,
				// Level ids this notice is sent for. Empty means every level —
				// the only safe default, since a stored list can't know about
				// levels created later.
				'levels'  => array(),
			),
			'admin_payment_succeeded'     => array(
				'subject' => __( 'Payment received ({payment_type}): {amount} from {user_email}', 'paywallproject' ),
				'body'    => __( "A payment was successfully processed.\n\nType: {payment_type}\nSubscriber: {user_email}\nName: {first_name} {last_name}\nLevel: {level_name}\nAmount: {amount}\nDate: {payment_date}\nReference: {transaction_ref}\nPhone: {phone}\nShipping: {shipping_address}\n\nView subscriber: {subscriber_url}", 'paywallproject' ),
				'enabled' => true,
			),
			'admin_subscription_canceled' => array(
				'subject' => __( 'Subscription canceled: {user_email}', 'paywallproject' ),
				'body'    => __( "A subscription was canceled.\n\nSubscriber: {user_email}\nName: {first_name} {last_name}\nLevel: {level_name}\nPhone: {phone}\nShipping: {shipping_address}\n\nView subscriber: {subscriber_url}", 'paywallproject' ),
				'enabled' => true,
			),
			'admin_subscription_expired'  => array(
				'subject'            => __( 'Subscription expired: {user_email}', 'paywallproject' ),
				'body'               => __( "A subscription has expired.\n\nSubscriber: {user_email}\nName: {first_name} {last_name}\nLevel: {level_name}\nExpired: {expires_date}\nPhone: {phone}\nShipping: {shipping_address}\n\nView subscriber: {subscriber_url}", 'paywallproject' ),
				'enabled'            => true,
				'schedule_direction' => 'after',
				'schedule_days'      => 0,
			),
			'renewal_reminder'            => array(
				'subject' => __( 'Your {level_name} subscription expires {expires_date}', 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nThanks for being a member of {site_name}. Your {level_name} subscription is set to expire on {expires_date}.\n\nThis plan doesn't renew automatically, so you'll need to renew to keep your access:\n{manage_url}\n\nAlready renewed? You can safely ignore this email.\n\nThank you for your support,\n{site_name}", 'paywallproject' ),
				'enabled' => true,
			),
			// Sends only for the levels ticked on the Emails screen: none at first.
			'renewal_notice'              => array(
				'subject' => __( 'Your {level_name} subscription renews on {renewal_date}', 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nThanks for being a member of {site_name}. Your {level_name} subscription renews on {renewal_date}, and we'll charge {renewal_amount} to your card on file.\n\nYou don't need to do anything to keep reading. To update your card or cancel before then, go to your account:\n{manage_url}\n\nThank you for your support,\n{site_name}", 'paywallproject' ),
				'enabled' => true,
			),
			'double_opt_in'               => array(
				'subject' => __( 'Confirm your email', 'paywallproject' ),
				'body'    => __( 'Confirm your email to activate your account: {confirm_link}', 'paywallproject' ),
				'enabled' => true,
			),
			'otp_code'                    => array(
				'subject' => __( 'Your verification code for {site_name}', 'paywallproject' ),
				'body'    => __( "Your verification code for {site_name} is:\n\n{otp_code}\n\nThis code expires in 10 minutes. If you did not request this, ignore this email.", 'paywallproject' ),
				'enabled' => true,
			),
			'checkout_resume'             => array(
				'subject' => __( 'Sign in to finish subscribing to {site_name}', 'paywallproject' ),
				'body'    => __( "Hi,\n\nUse this link to sign in and finish subscribing to {level_name}:\n\n<a href=\"{resume_link}\">Sign in and finish subscribing</a>\n\nThe link works once and expires in {link_expires}. If you didn't ask for it, you can ignore this email.", 'paywallproject' ),
				'enabled' => true,
			),
			'abandoned_checkout'          => array(
				'subject' => __( 'Still thinking about {level_name}?', 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nYou started subscribing to {site_name} but didn't finish. Your {level_name} plan ({level_price}) is one click away:\n\n<a href=\"{resume_link}\">Finish subscribing</a>\n\n{coupon_line}\n\nThe link takes you back to checkout. It works for 7 days.\n\nThanks for reading,\n{site_name}\n\n<small>You're getting this because you started a checkout at {site_name}. <a href=\"{unsubscribe_link}\">Unsubscribe from these reminders</a>.<br>{business_address}</small>", 'paywallproject' ),
				'enabled' => true,
			),
			'abandoned_checkout_second'   => array(
				'subject' => __( 'Your {level_name} subscription is waiting', 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nLocal reporting depends on readers like you. Your {level_name} subscription ({level_price}) is still waiting for you:\n\n<a href=\"{resume_link}\">Finish subscribing</a>\n\n{coupon_line}\n\nThis is the last reminder we'll send about it.\n\nThanks for reading,\n{site_name}\n\n<small>You're getting this because you started a checkout at {site_name}. <a href=\"{unsubscribe_link}\">Unsubscribe from these reminders</a>.<br>{business_address}</small>", 'paywallproject' ),
				'enabled' => true,
			),
			'gift_subscription'           => array(
				'subject' => __( 'You have a gift subscription', 'paywallproject' ),
				'body'    => __( '{sender_name} has gifted you a {level_name} subscription. Redeem here: {redeem_link}', 'paywallproject' ),
				'enabled' => true,
			),
			'gift_recipient'              => array(
				'subject' => __( '{sender_name} sent you a gift subscription', 'paywallproject' ),
				'body'    => __( "Hi {recipient_name},\n\n{sender_name} sent you a {level_name} subscription for {site_name}.\n\nRedeem it here: {redeem_link}\n\nRedemption code: {redeem_code}\n\n{gift_message}", 'paywallproject' ),
				'enabled' => true,
			),
			'gift_purchaser'              => array(
				'subject' => __( 'Your gift subscription receipt', 'paywallproject' ),
				'body'    => __( "Hi {sender_name},\n\nYour {level_name} gift for {recipient_name} has been processed.\n\nRecipient: {recipient_email}\nDelivery: {delivery_date}\nTotal: {amount}\n\nGift code: {redeem_code}\nRedemption link: {redeem_link}", 'paywallproject' ),
				'enabled' => true,
			),
			'admin_gift_subscription'     => array(
				'subject' => __( 'New gift subscription purchase', 'paywallproject' ),
				'body'    => __( "A gift subscription was purchased.\n\nBuyer: {sender_name} <{sender_email}>\nRecipient: {recipient_name} <{recipient_email}>\nLevel: {level_name}\nAmount: {amount}\nDelivery: {delivery_date}\nGift ID: {gift_id}\nGift code: {redeem_code}", 'paywallproject' ),
				'enabled' => true,
			),
			'admin_shipping_changed'      => array(
				'subject' => __( 'Shipping address changed: {user_email}', 'paywallproject' ),
				'body'    => __( "{first_name} {last_name} ({user_email}) changed their shipping address in My Account.\n\nOld address:\n{old_address}\n\nNew address:\n{shipping_address}\n\n{surcharge_note}\n\nView subscriber: {subscriber_url}", 'paywallproject' ),
				'enabled' => true,
			),
			'article_gift'                => array(
				'subject' => __( '{sender_name} shared an article with you', 'paywallproject' ),
				'body'    => __( "{sender_name} used one of their {site_name} gift articles to share this with you:\n\n{article_title}\n\nRead it here: {gift_link}\n\nThis link is good for one read and expires {expires_date}.", 'paywallproject' ),
				'enabled' => true,
			),
			'payment_failed'              => array(
				'subject' => __( 'We couldn’t take your payment for {item_name}', 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nWe couldn’t take your payment of {amount} for {item_name}. We’ll try again on {retry_date}.\n\nTo keep it going, update your payment method in your account:\n{update_card_url}", 'paywallproject' ),
				'enabled' => true,
			),
			// Off until a publisher turns it on: it never sent before 4.7.0.
			'cancellation'                => array(
				'subject' => __( 'Your subscription ends on {end_date}', 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nAs you asked, {level_name} won’t renew. You keep your access until {end_date}, and you won’t be charged again.\n\nChanged your mind? You can resume it from your account before then:\n{account_url}\n\nThank you,\n{site_name}", 'paywallproject' ),
				'enabled' => false,
			),
			'group_invitation'            => array(
				'subject' => __( "You've been invited to join {group_name} on {site_name}", 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nYou've been invited to join the group \"{group_name}\" on {site_name}.\n\nAccept your invitation here: {invite_url}\n\nIf you did not expect this invitation, you can safely ignore this email.", 'paywallproject' ),
				'enabled' => true,
			),
			'group_removal'               => array(
				'subject' => __( "You've been removed from {group_name} on {site_name}", 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nYou have been removed from the group \"{group_name}\" on {site_name}.\n\nIf you have questions, please contact the site administrator.", 'paywallproject' ),
				'enabled' => true,
			),
			'extra_order_admin'           => array(
				'subject' => __( 'New order from {reader_name}', 'paywallproject' ),
				'body'    => __( "{reader_name} ({reader_email}) bought:\n\n{items}\n\nShip to:\n{ship_to}\n\nSee everything waiting to ship: {shipping_url}", 'paywallproject' ),
				'enabled' => true,
			),
			'extra_shipped'               => array(
				'subject' => __( 'Your {item_name} is on its way', 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nGood news: your {item_name} from {site_name} has shipped.\n\nCarrier: {carrier}\nTracking number: {tracking_number}\nTrack it: {tracking_url}\n\nYou can see your orders any time in your account: {account_url}\n\nThank you,\n{site_name}", 'paywallproject' ),
				'enabled' => true,
			),
			'extra_needs_approval'        => array(
				'subject' => __( 'Approve the payment for {item_name}', 'paywallproject' ),
				'body'    => __( "Hi {first_name},\n\nYour bank asked you to approve the payment for {item_name} ({price}) before it can start.\n\nApprove it here: {approve_url}\n\nThe link works for 23 hours. It is also in your account: {account_url}\n\nThank you,\n{site_name}", 'paywallproject' ),
				'enabled' => true,
			),
		);
	}

	/**
	 * Build the common subscriber/customer merge vars for a user.
	 *
	 * Auto-injected by {@see send()} whenever a user id is supplied, so every
	 * email exposes the same customer tags regardless of which feature sent it.
	 *
	 * @param int $user_id Subscriber user ID.
	 * @return array<string,string>
	 */
	private function subscriber_merge_vars( int $user_id ): array {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return array();
		}
		return array(
			'user_email'       => (string) $user->user_email,
			'user_name'        => (string) $user->display_name,
			'first_name'       => (string) $user->first_name,
			'last_name'        => (string) $user->last_name,
			'phone'            => (string) get_user_meta( $user_id, '_ppaccess_phone', true ),
			'shipping_address' => $this->format_address( (array) get_user_meta( $user_id, '_ppaccess_shipping_address', true ) ),
			'billing_address'  => $this->format_address( (array) get_user_meta( $user_id, '_ppaccess_address', true ) ),
		);
	}

	/**
	 * Format a stored address meta array into a plain-text block.
	 *
	 * @param array<string,mixed> $addr Address parts.
	 * @return string
	 */
	public static function format_address( array $addr ): string {
		if ( empty( array_filter( $addr ) ) ) {
			return '';
		}
		$parts = array_filter(
			array(
				(string) ( $addr['name'] ?? '' ),
				(string) ( $addr['line1'] ?? '' ),
				(string) ( $addr['line2'] ?? '' ),
				trim(
					implode(
						', ',
						array_filter(
							array(
								(string) ( $addr['city'] ?? '' ),
								(string) ( $addr['state'] ?? '' ),
								(string) ( $addr['postal_code'] ?? '' ),
							)
						)
					)
				),
				(string) ( $addr['country'] ?? '' ),
			)
		);
		return implode( "\n", $parts );
	}

	/**
	 * Merge variables into template.
	 *
	 * @param string $template Template string.
	 * @param array  $vars Variables to merge.
	 * @return string
	 */
	private function merge( string $template, array $vars ): string {
		foreach ( $vars as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$template = str_replace( '{' . $k . '}', (string) $v, $template );
			}
		}
		$template = str_replace( '{site_name}', (string) get_bloginfo( 'name' ), $template );
		$template = str_replace( '{site_url}', (string) home_url(), $template );
		return $template;
	}

	/**
	 * Public accessor for {@see is_structured_html()} so the admin preview can
	 * apply the identical wpautop()-skip decision the send path uses, keeping
	 * the preview faithful to what will actually be delivered.
	 *
	 * @param string $body Email body.
	 * @return bool True when the body should bypass wpautop().
	 */
	public function body_is_structured_html( string $body ): bool {
		return $this->is_structured_html( $body );
	}

	/**
	 * Whether a body is already a hand-authored full HTML document rather than
	 * the simple paragraph text that wpautop() is meant to format.
	 *
	 * Only document-level markers (<!doctype>, <html>, <head>, <body>) count.
	 * A stray <div> or <table> snippet is deliberately NOT enough: legacy
	 * kses-sanitized templates often mix a small block-level snippet with
	 * blank-line paragraphs, and those still need wpautop() to wrap the
	 * paragraphs in <p> tags.
	 *
	 * @param string $body Email body.
	 * @return bool True when the body should bypass wpautop().
	 */
	private function is_structured_html( string $body ): bool {
		return 1 === preg_match( '/<(?:!doctype|html|head|body)[\s>]/i', $body );
	}
}
