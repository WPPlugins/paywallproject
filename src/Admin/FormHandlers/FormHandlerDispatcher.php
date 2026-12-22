<?php
/**
 * Wires admin-post.php actions to FormHandler implementations.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Container;

/**
 * Form handler dispatcher.
 */
final class FormHandlerDispatcher {

	private const HANDLERS = array(
		SaveSettingsHandler::class,
		SaveLevelHandler::class,
		DeleteLevelHandler::class,
		SaveCouponHandler::class,
		DeleteCouponHandler::class,
		SaveSubscriberHandler::class,
		CreateSubscriberHandler::class,
		ImportSubscribersHandler::class,
		ExportSubscribersHandler::class,
		SaveExportTemplateHandler::class,
		DeleteExportTemplateHandler::class,
		RunExportTemplateHandler::class,
		SendExportTemplateEmailHandler::class,
		ExportArticleGiftsHandler::class,
		ExportWarmLeadsHandler::class,
		ExportReadingHistoryHandler::class,
		ExportReaderActivityHandler::class,
		ReconcileStripeHandler::class,
		SaveEmailTemplateHandler::class,
		SendTestEmailHandler::class,
		OnboardingStepHandler::class,
		SaveIpExceptionHandler::class,
		DeleteIpExceptionHandler::class,
		SaveIpProtectionHandler::class,
		ClearIpLogHandler::class,
		MigrationImportHandler::class,
		SaveWebhookHandler::class,
		ResendGiftEmailHandler::class,
		RevokeStaffShareHandler::class,
		ClearEventLogHandler::class,
		SaveCustomFieldHandler::class,
		ResetPaywallHandler::class,
		ResetRestrictionsHandler::class,
		CreateGroupManualHandler::class,
		BackfillGroupsHandler::class,
		AdminAddGroupMemberHandler::class,
		UpdateGroupSeatsHandler::class,
		AdminRemoveGroupMemberHandler::class,
		AdminResendGroupInviteHandler::class,
		CreateSubscriberSubscriptionHandler::class,
		AdjustArticleGiftsHandler::class,
		RssFeedAccessHandler::class,
		StripeConnectHandler::class,
		NewsletterGlueBackfillHandler::class,
		StripePaymentHistoryHandler::class,
		MailchimpBackfillHandler::class,
		CrmBackfillHandler::class,
		StripeDisconnectHandler::class,
		SubscriptionActionHandler::class,
		AddOnActionHandler::class,
		SaveExtraHandler::class,
		SavePromoBarHandler::class,
		MarkShippedHandler::class,
		MailingListHandler::class,
		ExportOrdersHandler::class,
		RefundTransactionHandler::class,
	);

	/**
	 * Constructor.
	 *
	 * @param Container $container The container instance.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Registers the form handlers.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( self::HANDLERS as $class ) {
			if ( ! class_exists( $class ) ) {
				continue;
			}
			if ( ! $this->container->has( $class ) ) {
				$this->container->factory( $class, static fn( Container $c ) => new $class( $c ) );
			}
			$handler = $this->container->get( $class );
			add_action( 'admin_post_' . $handler->action(), array( $handler, 'handle' ) );
		}

		// AJAX handlers (not admin-post.php based).
		if ( ! $this->container->has( StripeStatusBatchHandler::class ) ) {
			$this->container->factory( StripeStatusBatchHandler::class, static fn( Container $c ) => new StripeStatusBatchHandler( $c ) );
		}
		$this->container->get( StripeStatusBatchHandler::class )->register();

		if ( ! $this->container->has( SubscriberSearchHandler::class ) ) {
			$this->container->factory( SubscriberSearchHandler::class, static fn( Container $c ) => new SubscriberSearchHandler( $c ) );
		}
		$this->container->get( SubscriberSearchHandler::class )->register();

		if ( ! $this->container->has( ImportWizardHandler::class ) ) {
			$this->container->factory( ImportWizardHandler::class, static fn( Container $c ) => new ImportWizardHandler( $c ) );
		}
		$this->container->get( ImportWizardHandler::class )->register();

		if ( ! $this->container->has( LevelPresetsHandler::class ) ) {
			$this->container->factory( LevelPresetsHandler::class, static fn( Container $c ) => new LevelPresetsHandler( $c ) );
		}
		$this->container->get( LevelPresetsHandler::class )->register();

		if ( ! $this->container->has( EEditionBatchHandler::class ) ) {
			$this->container->factory( EEditionBatchHandler::class, static fn( Container $c ) => new EEditionBatchHandler( $c ) );
		}
		$this->container->get( EEditionBatchHandler::class )->register();

		if ( ! $this->container->has( NewsletterGlueBackfillStepHandler::class ) ) {
			$this->container->factory( NewsletterGlueBackfillStepHandler::class, static fn( Container $c ) => new NewsletterGlueBackfillStepHandler( $c ) );
		}
		$this->container->get( NewsletterGlueBackfillStepHandler::class )->register();

		if ( ! $this->container->has( StripePaymentHistoryStepHandler::class ) ) {
			$this->container->factory( StripePaymentHistoryStepHandler::class, static fn( Container $c ) => new StripePaymentHistoryStepHandler( $c ) );
		}
		$this->container->get( StripePaymentHistoryStepHandler::class )->register();

		if ( ! $this->container->has( McpSetupHandler::class ) ) {
			$this->container->factory( McpSetupHandler::class, static fn( Container $c ) => new McpSetupHandler( $c ) );
		}
		$this->container->get( McpSetupHandler::class )->register();
	}
}
