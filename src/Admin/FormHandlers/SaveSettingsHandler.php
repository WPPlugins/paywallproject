<?php
/**
 * SaveSettingsHandler — handles ppaccess_save_settings.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Insights\AnalyticsEventTypes;
use PaywallProjectAccess\Subscriptions\AbandonedCheckouts;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\SettingsService;

/**
 * Save settings handler.
 */
final class SaveSettingsHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_settings';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_save_settings' );

		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['tab'] ) ) : 'general';

		$post = wp_unslash( $_POST );

		/** @var SettingsService $service */
		$service = $this->container->get( SettingsService::class );
		$saved   = $service->update_tab( $tab, $post );
		$message = $saved['message'];
		$type    = 'success';
		if ( 'webhooks' === $tab && isset( $post['send_test_webhook'] ) && '' !== (string) $post['send_test_webhook'] ) {
			$message = $this->send_webhook_test(
				$service,
				(int) $post['send_test_webhook'],
				(array) ( $post['webhooks'] ?? array() ),
				$saved['values']['webhooks'] ?? array()
			);
		}
		if ( 'abandoned-checkout' === $tab && ! empty( $post['send_test_reminder'] ) ) {
			list( $message, $type ) = $this->send_reminder_test( $message );
		}
		if ( 'authorizenet' === $tab && ! empty( $post['anet_operation'] ) && \PaywallProjectAccess\Gateways\GatewayResolver::is_authorizenet_enabled( $this->container->get( \PaywallProjectAccess\Support\Settings::class ) ) ) {
			list( $message, $type ) = $this->run_authorizenet_operation(
				sanitize_key( (string) $post['anet_operation'] ),
				$message
			);
		}

		$redirect_to = isset( $post['redirect_to'] ) ? sanitize_key( (string) $post['redirect_to'] ) : '';
		if ( '' === $redirect_to ) {
			$redirect_to = 'paywall' === $tab ? 'ppaccess-paywall' : 'ppaccess-settings';
		}
		if ( ! str_starts_with( $redirect_to, 'ppaccess' ) ) {
			$redirect_to = 'ppaccess-settings';
		}
		$args = 'ppaccess-settings' === $redirect_to ? array( 'tab' => $tab ) : array();
		$this->redirect_with_notice( $redirect_to, $message, $type, $args );
	}

	/**
	 * Email the signed-in admin a sample of each reminder, as just saved.
	 *
	 * The recipient is always the current user: the button exists to preview
	 * the reminders, and nothing on the form can point it at a reader.
	 *
	 * @param string $saved Notice from saving the tab.
	 * @return array{0:string,1:string} Notice message and type.
	 */
	private function send_reminder_test( string $saved ): array {
		$to = (string) wp_get_current_user()->user_email;
		if ( ! is_email( $to ) ) {
			return array( $saved . ' ' . __( 'Your account has no email address to send a test reminder to.', 'paywallproject' ), 'error' );
		}
		/** @var AbandonedCheckouts $recovery */
		$recovery = $this->container->get( AbandonedCheckouts::class );
		$sent     = $recovery->send_test( $to );
		if ( $sent <= 0 ) {
			return array( $saved . ' ' . __( 'The test reminder could not be sent. Check the email log.', 'paywallproject' ), 'error' );
		}
		return array(
			$saved . ' ' . sprintf(
				/* translators: 1: number of reminders, 2: email address. */
				_n( 'Sent %1$d test reminder to %2$s.', 'Sent %1$d test reminders to %2$s.', $sent, 'paywallproject' ),
				$sent,
				$to
			),
			'success',
		);
	}

	/**
	 * Run an Authorize.net connection test or webhook registration right after saving settings.
	 *
	 * @param string $operation Operation name ('test' or 'webhook').
	 * @param string $saved     Notice from saving the tab.
	 * @return array{0:string,1:string} Notice message and type.
	 */
	private function run_authorizenet_operation( string $operation, string $saved ): array {
		/** @var \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway $gateway */
		$gateway = $this->container->get( \PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway::class );
		if ( 'test' === $operation ) {
			$result = $gateway->test_connection();
			return array( $saved . ' ' . $result['message'], $result['ok'] ? 'success' : 'error' );
		}
		if ( 'webhook' === $operation ) {
			$result = $gateway->ensure_webhook( rest_url( 'ppaccess/v1/webhooks/authorizenet' ) );
			return array( $saved . ' ' . $result['message'], $result['ok'] ? 'success' : 'error' );
		}
		return array( $saved, 'success' );
	}

	/**
	 * Send a sample payload to one webhook, chosen by its row on the form.
	 *
	 * Matched by URL rather than by index: sanitize_webhooks() drops rows with
	 * no URL, so a saved row's position is not the position it was submitted
	 * from, and a test aimed at index 2 could land on someone else's endpoint.
	 *
	 * The event subscription is deliberately ignored — the admin asked for this
	 * payload to go to this endpoint, and refusing because it is not subscribed
	 * would make the button useless for checking a webhook before deciding what
	 * it should listen to.
	 *
	 * @param SettingsService                $service   Settings service.
	 * @param int                            $index     Submitted row index.
	 * @param array<int,array<string,mixed>> $submitted Rows as posted.
	 * @param array<int,array<string,mixed>> $saved     Rows as stored.
	 * @return string Notice message.
	 */
	private function send_webhook_test( SettingsService $service, int $index, array $submitted, array $saved ): string {
		$url = isset( $submitted[ $index ]['url'] ) ? esc_url_raw( (string) $submitted[ $index ]['url'] ) : '';
		if ( '' === $url ) {
			return __( 'Settings saved. Add a URL before sending a test.', 'paywallproject' );
		}

		$target = null;
		foreach ( $saved as $hook ) {
			if ( (string) ( $hook['url'] ?? '' ) === $url ) {
				$target = $hook;
				break;
			}
		}
		if ( null === $target ) {
			return __( 'Settings saved, but the webhook could not be found to test.', 'paywallproject' );
		}

		$event = isset( $submitted[ $index ]['test_event'] ) ? sanitize_text_field( (string) $submitted[ $index ]['test_event'] ) : '';
		if ( ! in_array( $event, AnalyticsEventTypes::webhook_test_events(), true ) ) {
			$event = AnalyticsEventTypes::SUBSCRIBER_CREATED;
		}

		$service->send_test_webhook( $target, $event );

		return sprintf(
			/* translators: 1: event name, 2: webhook URL. */
			__( 'Settings saved. Sent a %1$s test to %2$s.', 'paywallproject' ),
			$event,
			$url
		);
	}
}
