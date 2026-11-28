<?php
/**
 * Save email template handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\RenewalNotice;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Save email template handler.
 */
final class SaveEmailTemplateHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_email_template';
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
		check_admin_referer( 'ppaccess_save_email_template' );
		$post = wp_unslash( $_POST );

		$key = sanitize_key( (string) ( $post['template'] ?? '' ) );
		if ( ! array_key_exists( $key, EmailService::TEMPLATES ) ) {
			$this->redirect_with_notice( 'ppaccess-emails', __( 'Unknown template.', 'paywallproject' ), 'error' );
		}
		/** @var EmailService $emails */
		$emails   = $this->container->get( EmailService::class );
		$level_id = isset( $post['level_id'] ) ? (int) $post['level_id'] : 0;

		// The renewal-reminder template also carries the global "days before
		// expiry" schedule the reminder cron runs on. It's a site-wide setting —
		// not per level and not part of the template body — so persist it here
		// before the per-level early-returns, regardless of the level context.
		if ( 'renewal_reminder' === $key && isset( $post['renewal_reminder_days'] ) ) {
			/** @var Settings $settings */
			$settings   = $this->container->get( Settings::class );
			$split_days = preg_split( '/[\s,]+/', (string) $post['renewal_reminder_days'] );
			$days       = array_map( 'absint', false !== $split_days ? $split_days : array() );
			$days       = array_values( array_unique( array_filter( $days ) ) );
			rsort( $days );
			$settings->update( array( 'renewal_reminder_days' => $days ) );
		}

		// Per-level override path: store (or revert) an override for this level only.
		if ( $level_id > 0 && $emails->supports_level_override( $key ) ) {
			$redirect_args = array(
				'template' => $key,
				'level_id' => $level_id,
			);
			if ( ! empty( $post['revert'] ) ) {
				$emails->delete_level_template( $level_id, $key );
				$this->redirect_with_notice( 'ppaccess-emails', __( 'Reverted to the default template.', 'paywallproject' ), 'success', $redirect_args );
			}
			$emails->update_level_template(
				$level_id,
				$key,
				array(
					'enabled' => ! empty( $post['enabled'] ),
					'subject' => sanitize_text_field( (string) ( $post['subject'] ?? '' ) ),
					'body'    => $emails->sanitize_body( (string) ( $post['body'] ?? '' ) ),
				)
			);
			$this->redirect_with_notice( 'ppaccess-emails', __( 'Custom template saved.', 'paywallproject' ), 'success', $redirect_args );
		}

		$data = array(
			'enabled' => ! empty( $post['enabled'] ),
			'subject' => sanitize_text_field( (string) ( $post['subject'] ?? '' ) ),
			'body'    => $emails->sanitize_body( (string) ( $post['body'] ?? '' ) ),
		);

		// The new-subscriber admin notice can be limited to chosen levels, so a
		// publisher on a free tier isn't emailed for every free signup. Nothing
		// checked is stored as an empty list, which means "all levels".
		if ( 'admin_new_subscriber' === $key ) {
			$requested = array_filter( (array) ( $post['notify_levels'] ?? array() ), 'is_scalar' );
			$requested = array_values( array_unique( array_filter( array_map( 'absint', $requested ) ) ) );

			/** @var LevelRepository $levels */
			$levels  = $this->container->get( LevelRepository::class );
			$allowed = array_map( static fn( $level ): int => (int) $level->id, $levels->all() );

			$data['levels'] = array_values( array_intersect( $requested, $allowed ) );
		}

		// The renewal notice goes only to the levels ticked here (none ticked
		// sends nothing) and carries its own "days before renewal" list.
		if ( 'renewal_notice' === $key ) {
			$requested = array_filter( (array) ( $post['notice_levels'] ?? array() ), 'is_scalar' );
			$requested = array_values( array_unique( array_filter( array_map( 'absint', $requested ) ) ) );

			/** @var LevelRepository $levels */
			$levels  = $this->container->get( LevelRepository::class );
			$allowed = array_map( static fn( $level ): int => (int) $level->id, array_filter( $levels->all(), array( RenewalNotice::class, 'level_can_renew' ) ) );

			$split_days     = preg_split( '/[\s,]+/', (string) ( $post['notice_days'] ?? '' ) );
			$days           = array_values( array_unique( array_filter( array_map( 'absint', false !== $split_days ? $split_days : array() ) ) ) );
			$data['levels'] = array_values( array_intersect( $requested, $allowed ) );
			$data['days']   = RenewalNotice::clean_days( $days );
		}

		// The expired admin notice carries a send schedule (N days before/after expiry).
		if ( 'admin_subscription_expired' === $key ) {
			$data['schedule_direction'] = 'before' === ( $post['schedule_direction'] ?? 'after' ) ? 'before' : 'after';
			$data['schedule_days']      = max( 0, (int) ( $post['schedule_days'] ?? 0 ) );
		}

		$emails->update_template( $key, $data );
		$this->redirect_with_notice( 'ppaccess-emails', __( 'Template saved.', 'paywallproject' ), 'success', array( 'template' => $key ) );
	}
}
