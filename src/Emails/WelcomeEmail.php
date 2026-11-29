<?php
/**
 * Welcome email for new subscribers.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Emails;

use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * Welcome email for new subscribers.
 *
 * @package PaywallProjectAccess
 */
final class WelcomeEmail {

	/**
	 * Constructor.
	 *
	 * @param EmailService    $emails Email service.
	 * @param LevelRepository $levels Level repository.
	 * @param Settings        $settings Settings.
	 */
	public function __construct(
		private readonly EmailService $emails,
		private readonly LevelRepository $levels,
		private readonly Settings $settings
	) {}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		// Send welcome email when subscriber is created and activated.
		add_action( 'ppaccess_subscriber_created', array( $this, 'maybe_send_welcome' ), 10, 2 );
		// Also send when status changes to active.
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		// Notify admin when a subscriber switches plans (direct upgrade/downgrade path).
		add_action( 'ppaccess_subscriber_level_changed', array( $this, 'on_level_changed' ), 10, 2 );
	}

	/**
	 * Maybe send welcome email.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context Context.
	 */
	public function maybe_send_welcome( int $user_id, array $context = array() ): void {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $subscriber ) {
			return;
		}

		// Only send if subscriber is active (not pending, canceled, etc.).
		if ( ! $subscriber->is_active() ) {
			return;
		}

		// Don't send if already sent (track in user meta).
		$sent = get_user_meta( $user_id, '_ppaccess_welcome_email_sent', true );
		if ( $sent ) {
			return;
		}

		$level_id = $context['level_id'] ?? $subscriber->level_id();
		$level    = $this->levels->find( $level_id );

		$this->send_to_subscriber( $user, (int) $level_id, $level );

		update_user_meta( $user_id, '_ppaccess_welcome_email_sent', time() );

		$this->send_admin_notification( $user_id, $level ? $level->name : __( 'Subscription', 'paywallproject' ), (int) $level_id );
	}

	/**
	 * Send the welcome email again to an active subscriber.
	 * The admin is not notified a second time.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether the mail provider accepted the email.
	 */
	public function resend( int $user_id ): bool {
		$user       = get_user_by( 'id', $user_id );
		$subscriber = Subscriber::for_user( $user_id );
		if ( ! $user || ! $subscriber || ! $subscriber->is_active() ) {
			return false;
		}
		return $this->send_to_subscriber( $user, $subscriber->level_id(), $this->levels->find( $subscriber->level_id() ) );
	}

	/**
	 * Send the `new_subscriber` template to the subscriber.
	 *
	 * @param \WP_User   $user     Subscriber.
	 * @param int        $level_id Level ID.
	 * @param Level|null $level    That level, when it still exists.
	 * @return bool Whether the mail provider accepted the email.
	 */
	private function send_to_subscriber( \WP_User $user, int $level_id, ?Level $level ): bool {
		return $this->emails->send(
			'new_subscriber',
			$user->user_email,
			array(
				'user_email'  => $user->user_email,
				'user_name'   => $user->display_name,
				'first_name'  => $user->first_name,
				'last_name'   => $user->last_name,
				'level_name'  => $level ? $level->name : __( 'Subscription', 'paywallproject' ),
				'level_id'    => $level_id,
				'login_url'   => wp_login_url(),
				'account_url' => $this->get_account_url(),
			),
			(int) $user->ID,
			$level_id
		);
	}

	/**
	 * Handle status change.
	 *
	 * @param int    $user_id User ID.
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param string $source Source.
	 */
	public function on_status_changed( int $user_id, string $new_status, string $old_status, string $source ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by WP callback signature.
		// Only send welcome email when transitioning TO active status.
		if ( Subscriber::STATUS_ACTIVE !== $new_status ) {
			return;
		}

		// Don't send if was already active (or trialing which is also active).
		if ( in_array( $old_status, array( Subscriber::STATUS_ACTIVE, Subscriber::STATUS_TRIALING ), true ) ) {
			return;
		}

		// Check before maybe_send_welcome sets the meta.
		$already_welcomed = (bool) get_user_meta( $user_id, '_ppaccess_welcome_email_sent', true );

		$this->maybe_send_welcome( $user_id, array( 'source' => 'status_change' ) );

		// For returning subscribers switching plans via the cancel+create path,
		// maybe_send_welcome bails early, so we notify the admin directly.
		if ( $already_welcomed ) {
			$this->notify_admin_for_user( $user_id );
		}
	}

	/**
	 * Handle level change (direct plan switch without status change).
	 *
	 * @param int $user_id    User ID.
	 * @param int $new_level_id New level ID.
	 */
	public function on_level_changed( int $user_id, int $new_level_id ): void {
		$this->notify_admin_for_user( $user_id, $new_level_id );
	}

	/**
	 * Resolve user/level and send admin notification.
	 *
	 * @param int      $user_id  User ID.
	 * @param int|null $level_id Level ID (falls back to subscriber's current level).
	 */
	private function notify_admin_for_user( int $user_id, ?int $level_id = null ): void {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}

		if ( null === $level_id ) {
			$subscriber = Subscriber::for_user( $user_id );
			$level_id   = $subscriber ? $subscriber->level_id() : null;
		}

		$level      = $level_id ? $this->levels->find( $level_id ) : null;
		$level_name = $level ? $level->name : __( 'Subscription', 'paywallproject' );

		$this->send_admin_notification( $user_id, $level_name, (int) $level_id );
	}

	/**
	 * Whether admins asked to be notified about signups on this level.
	 *
	 * An empty stored list means every level, so publishers who never touch the
	 * setting keep the old behaviour and levels added later are included by
	 * default rather than silently going unreported.
	 *
	 * @param int $level_id Level the subscriber signed up on (0 when unknown).
	 * @return bool
	 */
	private function notifies_for_level( int $level_id ): bool {
		$levels = $this->emails->template( 'admin_new_subscriber' )['levels'] ?? array();
		$levels = array_filter( array_map( 'intval', (array) $levels ) );
		if ( empty( $levels ) ) {
			return true;
		}
		// A signup we can't attribute to a level still gets reported: silently
		// dropping it would hide the case an admin most needs to look at.
		if ( $level_id <= 0 ) {
			return true;
		}
		return in_array( $level_id, $levels, true );
	}

	/**
	 * Send admin notification.
	 *
	 * @param int    $user_id User ID.
	 * @param string $level_name Level name.
	 * @param int    $level_id Level ID the signup is for (0 when unknown).
	 */
	private function send_admin_notification( int $user_id, string $level_name, int $level_id = 0 ): void {
		if ( ! $this->notifies_for_level( $level_id ) ) {
			return;
		}

		$setting = (string) $this->settings->get( 'admin_notification_email', '' );
		$raw     = '' !== $setting ? $setting : (string) get_option( 'admin_email', '' );
		$emails  = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $raw ) ) ) );
		if ( empty( $emails ) ) {
			return;
		}
		// Customer data (name, email, phone, shipping, billing) is auto-filled by
		// EmailService::send() from the user id; only the level + link are passed.
		$subscriber_url = admin_url( 'admin.php?page=ppaccess-subscriber-detail&user=' . $user_id );
		$vars           = array(
			'level_name'     => $level_name,
			'subscriber_url' => $subscriber_url,
			'admin_url'      => $subscriber_url, // Legacy alias for the renamed {subscriber_url} tag.
		);
		foreach ( $emails as $to ) {
			$this->emails->send( 'admin_new_subscriber', $to, $vars, $user_id, $level_id > 0 ? $level_id : null );
		}
	}

	/**
	 * Get account URL.
	 *
	 * @return string
	 */
	private function get_account_url(): string {
		$account_page = (int) $this->settings->get( 'page_for_account', 0 );
		if ( $account_page > 0 ) {
			return (string) get_permalink( $account_page );
		}
		return home_url( '/' );
	}
}
