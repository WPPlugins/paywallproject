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
		'double_opt_in'               => 'Double opt-in confirmation',
		'otp_code'                    => 'Email verification code',
		'gift_subscription'           => 'Gift subscription delivery',
		'gift_recipient'              => 'Gift recipient redemption',
		'gift_purchaser'              => 'Gift purchaser receipt',
		'admin_gift_subscription'     => 'Admin: gift subscription',
		'article_gift'                => 'Gift article link',
		'payment_failed'              => 'Payment failed',
		'cancellation'                => 'Cancellation confirmation',
		'group_invitation'            => 'Group account invitation',
		'group_removal'               => 'Group account removal',
	);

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
	 * site admin_email. Returns sanitized, de-duplicated addresses.
	 *
	 * @return string[]
	 */
	public function admin_recipients(): array {
		$setting = (string) $this->settings->get( 'admin_notification_email', '' );
		$raw     = '' !== $setting ? $setting : (string) get_option( 'admin_email', '' );
		$emails  = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $raw ) ) ) );
		return array_values( array_unique( $emails ) );
	}

	/**
	 * Send email.
	 *
	 * @param string   $template Template key.
	 * @param string   $to Recipient email.
	 * @param array    $vars Template variables.
	 * @param int|null $user_id User ID.
	 * @param int|null $level_id Level ID, to resolve a per-level template override.
	 * @return bool
	 */
	public function send( string $template, string $to, array $vars = array(), ?int $user_id = null, ?int $level_id = null ): bool {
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

		$tpl = $this->template( $template, $level_id );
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

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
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
	 * This includes both per-level template overrides and references from the
	 * admin new-subscriber notification allowlist. Leaving a deleted ID in that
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
		$selected  = $templates['admin_new_subscriber']['levels'] ?? null;
		if ( ! is_array( $selected ) || ! in_array( $level_id, array_map( 'intval', $selected ), true ) ) {
			return;
		}

		$templates['admin_new_subscriber']['levels'] = array_values(
			array_filter( $selected, static fn( mixed $id ): bool => (int) $id !== $level_id )
		);
		update_option( self::OPTION_TEMPLATES, $templates, false );
	}

	/**
	 * Get default templates.
	 *
	 * @return array
	 */
	public function defaults(): array {
		return array(
			'new_subscriber'              => array(
				'subject' => 'Welcome to {site_name}',
				'body'    => "Hi {user_email},\n\nThanks for subscribing to {level_name}. Your subscription is active.",
				'enabled' => true,
			),
			'admin_new_subscriber'        => array(
				'subject' => 'New subscriber: {user_email}',
				'body'    => "A new subscriber just signed up.\n\nEmail: {user_email}\nLevel: {level_name}\nShipping address: {shipping_address}",
				'enabled' => true,
				// Level ids this notice is sent for. Empty means every level —
				// the only safe default, since a stored list can't know about
				// levels created later.
				'levels'  => array(),
			),
			'admin_payment_succeeded'     => array(
				'subject' => 'Payment received: {amount} from {user_email}',
				'body'    => "A payment was successfully processed.\n\nSubscriber: {user_email}\nName: {first_name} {last_name}\nLevel: {level_name}\nAmount: {amount}\nDate: {payment_date}\nReference: {transaction_ref}\nPhone: {phone}\nShipping: {shipping_address}\n\nView subscriber: {subscriber_url}",
				'enabled' => true,
			),
			'admin_subscription_canceled' => array(
				'subject' => 'Subscription canceled: {user_email}',
				'body'    => "A subscription was canceled.\n\nSubscriber: {user_email}\nName: {first_name} {last_name}\nLevel: {level_name}\nPhone: {phone}\nShipping: {shipping_address}\n\nView subscriber: {subscriber_url}",
				'enabled' => true,
			),
			'admin_subscription_expired'  => array(
				'subject'            => 'Subscription expired: {user_email}',
				'body'               => "A subscription has expired.\n\nSubscriber: {user_email}\nName: {first_name} {last_name}\nLevel: {level_name}\nExpired: {expires_date}\nPhone: {phone}\nShipping: {shipping_address}\n\nView subscriber: {subscriber_url}",
				'enabled'            => true,
				'schedule_direction' => 'after',
				'schedule_days'      => 0,
			),
			'renewal_reminder'            => array(
				'subject' => 'Your {level_name} subscription expires {expires_date}',
				'body'    => "Hi {first_name},\n\nThanks for being a member of {site_name}. Your {level_name} subscription is set to expire on {expires_date}.\n\nThis plan doesn't renew automatically, so you'll need to renew to keep your access:\n{manage_url}\n\nAlready renewed? You can safely ignore this email.\n\nThank you for your support,\n{site_name}",
				'enabled' => true,
			),
			'double_opt_in'               => array(
				'subject' => 'Confirm your email',
				'body'    => 'Confirm your email to activate your account: {confirm_link}',
				'enabled' => true,
			),
			'otp_code'                    => array(
				'subject' => 'Your verification code for {site_name}',
				'body'    => "Your verification code for {site_name} is:\n\n{otp_code}\n\nThis code expires in 10 minutes. If you did not request this, ignore this email.",
				'enabled' => true,
			),
			'gift_subscription'           => array(
				'subject' => 'You have a gift subscription',
				'body'    => '{sender_name} has gifted you a {level_name} subscription. Redeem here: {redeem_link}',
				'enabled' => true,
			),
			'gift_recipient'              => array(
				'subject' => '{sender_name} sent you a gift subscription',
				'body'    => "Hi {recipient_name},\n\n{sender_name} sent you a {level_name} subscription for {site_name}.\n\nRedeem it here: {redeem_link}\n\nRedemption code: {redeem_code}\n\n{gift_message}",
				'enabled' => true,
			),
			'gift_purchaser'              => array(
				'subject' => 'Your gift subscription receipt',
				'body'    => "Hi {sender_name},\n\nYour {level_name} gift for {recipient_name} has been processed.\n\nRecipient: {recipient_email}\nDelivery: {delivery_date}\nTotal: {amount}\n\nGift code: {redeem_code}\nRedemption link: {redeem_link}",
				'enabled' => true,
			),
			'admin_gift_subscription'     => array(
				'subject' => 'New gift subscription purchase',
				'body'    => "A gift subscription was purchased.\n\nBuyer: {sender_name} <{sender_email}>\nRecipient: {recipient_name} <{recipient_email}>\nLevel: {level_name}\nAmount: {amount}\nDelivery: {delivery_date}\nGift ID: {gift_id}\nGift code: {redeem_code}",
				'enabled' => true,
			),
			'article_gift'                => array(
				'subject' => '{sender_name} shared an article with you',
				'body'    => "{sender_name} used one of their {site_name} gift articles to share this with you:\n\n{article_title}\n\nRead it here: {gift_link}\n\nThis link is good for one read and expires {expires_date}.",
				'enabled' => true,
			),
			'payment_failed'              => array(
				'subject' => 'Payment failed',
				'body'    => 'We were not able to process your latest payment. Please update your card.',
				'enabled' => true,
			),
			'cancellation'                => array(
				'subject' => 'Your subscription was canceled',
				'body'    => 'Your subscription has been canceled. You can re-subscribe any time.',
				'enabled' => true,
			),
			'group_invitation'            => array(
				'subject' => "You've been invited to join {group_name} on {site_name}",
				'body'    => "Hi {first_name},\n\nYou've been invited to join the group \"{group_name}\" on {site_name}.\n\nAccept your invitation here: {invite_url}\n\nIf you did not expect this invitation, you can safely ignore this email.",
				'enabled' => true,
			),
			'group_removal'               => array(
				'subject' => "You've been removed from {group_name} on {site_name}",
				'body'    => "Hi {first_name},\n\nYou have been removed from the group \"{group_name}\" on {site_name}.\n\nIf you have questions, please contact the site administrator.",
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
	private function format_address( array $addr ): string {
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
