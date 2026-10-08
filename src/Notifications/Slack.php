<?php
/**
 * Slack outgoing webhook.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Notifications;

use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * Slack outgoing webhook.
 *
 * @package PaywallProjectAccess
 */
final class Slack {

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings.
	 * @param LevelRepository $levels   Level repository.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly LevelRepository $levels
	) {}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'ppaccess_subscriber_created', array( $this, 'on_subscriber_created' ), 10, 2 );
		add_action( 'ppaccess_subscriber_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		add_action( 'ppaccess_payment_failed', array( $this, 'on_payment_failed' ), 10, 2 );
	}

	/**
	 * Handle subscriber created event.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context Context.
	 */
	public function on_subscriber_created( int $user_id, array $context = array() ): void {
		if ( ! $this->event_enabled( 'subscriber_created' ) ) {
			return;
		}
		$user  = get_user_by( 'id', $user_id );
		$level = $this->level_context( $context );
		$this->post(
			sprintf(
				':tada: New subscriber: %s%s',
				$user ? $user->user_email : '#' . $user_id,
				'' !== $level ? ' (' . $level . ')' : ''
			)
		);
	}

	/**
	 * Handle status changed event.
	 *
	 * @param int    $user_id User ID.
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param string $source Source.
	 */
	public function on_status_changed( int $user_id, string $new_status, string $old_status, string $source ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by WP callback signature.
		if ( 'canceled' === $new_status && $this->event_enabled( 'subscription_canceled' ) ) {
			$user = get_user_by( 'id', $user_id );
			$this->post( sprintf( ':warning: Subscription canceled: %s', $user ? $user->user_email : '#' . $user_id ) );
		}
	}

	/**
	 * Handle payment failed event.
	 *
	 * @param int   $user_id User ID.
	 * @param array $context Context.
	 */
	public function on_payment_failed( int $user_id, array $context = array() ): void {
		if ( ! $this->event_enabled( 'payment_failed' ) ) {
			return;
		}
		$user  = get_user_by( 'id', $user_id );
		$level = $this->level_context( $context );
		$this->post(
			sprintf(
				':x: Payment failed: %s%s',
				$user ? $user->user_email : '#' . $user_id,
				'' !== $level ? ' (' . $level . ')' : ''
			)
		);
	}

	/**
	 * Post message to Slack.
	 *
	 * @param string $text Message text.
	 * @return bool
	 */
	public function post( string $text ): bool {
		if ( ! (int) $this->settings->get( 'slack_enabled', 0 ) ) {
			return false;
		}
		$url = (string) $this->settings->get( 'slack_webhook_url', '' );
		if ( '' === $url ) {
			return false;
		}
		$response = wp_remote_post(
			$url,
			array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'text' => $text ) ),
				'timeout' => 8,
			)
		);
		return ! is_wp_error( $response );
	}

	/**
	 * Check if event is enabled.
	 *
	 * @param string $key Event key.
	 * @return bool
	 */
	private function event_enabled( string $key ): bool {
		$events = (array) $this->settings->get( 'slack_events', array() );
		return in_array( $key, $events, true );
	}

	/**
	 * Get level context.
	 *
	 * @param array $context Context.
	 * @return string
	 */
	private function level_context( array $context ): string {
		if ( isset( $context['metadata'] ) && is_array( $context['metadata'] ) ) {
			$context = array_merge( $context['metadata'], $context );
		}
		if ( ! empty( $context['level_name'] ) ) {
			return 'level: ' . (string) $context['level_name'];
		}
		if ( ! empty( $context['level_id'] ) ) {
			// Events carry the level ID; resolve it to the level name so the Slack
			// message reads "level: Monthly" instead of "level #1".
			$level = $this->levels->find( (int) $context['level_id'] );
			if ( $level ) {
				return 'level: ' . $level->name;
			}
			return 'level #' . (int) $context['level_id'];
		}
		return '';
	}
}
