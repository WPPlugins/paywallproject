<?php
/**
 * Plugin bootstrap.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess;

use PaywallProjectAccess\Abilities\AbilitiesModule;
use PaywallProjectAccess\Admin\AdminMenu;
use PaywallProjectAccess\AiShield\AiShield;
use PaywallProjectAccess\ArticleGifts\ArticleGiftRedeemer;
use PaywallProjectAccess\ArticleGifts\ArticleGiftRepository;
use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\ArticleGifts\StaffShareService;
use PaywallProjectAccess\Admin\FormHandlers\FormHandlerDispatcher;
use PaywallProjectAccess\Admin\VisibilityMetabox;
use PaywallProjectAccess\Database\Migrator;
use PaywallProjectAccess\Database\Schema as DbSchema;
use PaywallProjectAccess\Emails\AdminNotifications;
use PaywallProjectAccess\Emails\CancellationEmail;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Emails\WelcomeEmail;
use PaywallProjectAccess\Emails\PaymentFailedEmail;
use PaywallProjectAccess\Frontend\GroupDashboardShortcode;
use PaywallProjectAccess\Frontend\GiftShortcodes;
use PaywallProjectAccess\Frontend\ArticlePrint;
use PaywallProjectAccess\Frontend\PasswordlessLogin;
use PaywallProjectAccess\Frontend\StaffShareUi;
use PaywallProjectAccess\Frontend\ProfilePhoto;
use PaywallProjectAccess\Frontend\Schema as FrontendSchema;
use PaywallProjectAccess\Frontend\ShortcodeRegistry;
use PaywallProjectAccess\Gateways\AuthorizeNet\AuthorizeNetGateway;
use PaywallProjectAccess\Gateways\GatewayResolver;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Insights\AnalyticsEvents;
use PaywallProjectAccess\Insights\DashboardStats;
use PaywallProjectAccess\Insights\ReadingHistoryPrivacy;
use PaywallProjectAccess\Insights\ReadingHistoryRepository;
use PaywallProjectAccess\Insights\SubscriberActivity;
use PaywallProjectAccess\EEdition\AccessPage as EEditionAccessPage;
use PaywallProjectAccess\EEdition\EEditionIntegration;
use PaywallProjectAccess\EEdition\FileAccessPolicy as EEditionPolicy;
use PaywallProjectAccess\EEdition\FileEndpoint;
use PaywallProjectAccess\EEdition\MediaControl as EEditionMediaControl;
use PaywallProjectAccess\EEdition\Migrator as EEditionMigrator;
use PaywallProjectAccess\EEdition\PrivateStorage as EEditionStorage;
use PaywallProjectAccess\EEdition\ProtectedFiles as EEditionFiles;
use PaywallProjectAccess\Groups\GroupRepository;
use PaywallProjectAccess\Groups\GroupBackfill;
use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Migration\DirectImport;
use PaywallProjectAccess\Migration\LeakyPaywallHistory;
use PaywallProjectAccess\Migration\LeakyPaywallSettings;
use PaywallProjectAccess\Migration\Sources\ImportSources;
use PaywallProjectAccess\Migration\Sources\LeakyPaywallSource;
use PaywallProjectAccess\Migration\Sources\SourceCredentials;
use PaywallProjectAccess\Migration\Sources\SourceDb;
use PaywallProjectAccess\Migration\Sources\SourceHttp;
use PaywallProjectAccess\Migration\SubscriberImportService;
use PaywallProjectAccess\Migration\SubscriberImporter;
use PaywallProjectAccess\Integrations\Minilytics\MinilyticsIntegration;
use PaywallProjectAccess\Integrations\Minilytics\PaymentSync as MinilyticsPayments;
use PaywallProjectAccess\Integrations\Minilytics\SignupGoal as MinilyticsSignupGoal;
use PaywallProjectAccess\Integrations\Minilytics\Tracker as MinilyticsTracker;
use PaywallProjectAccess\Integrations\Crm\CrmContact;
use PaywallProjectAccess\Integrations\Crm\CrmServices;
use PaywallProjectAccess\Integrations\Givebutter\GivebutterSync;
use PaywallProjectAccess\Integrations\LittleGreenLight\LittleGreenLightSync;
use PaywallProjectAccess\Integrations\Mailchimp\MailchimpBackfill;
use PaywallProjectAccess\Integrations\Mailchimp\MailchimpIntegration;
use PaywallProjectAccess\Integrations\Mailchimp\MailchimpQueue;
use PaywallProjectAccess\Integrations\Mailchimp\MailchimpSync;
use PaywallProjectAccess\Integrations\NewsletterGlue\Backfill as NewsletterGlueBackfill;
use PaywallProjectAccess\Integrations\NewsletterGlue\NewsletterGlueIntegration;
use PaywallProjectAccess\Integrations\NewsletterGlue\NewsletterPreferences;
use PaywallProjectAccess\Integrations\NewsletterGlue\NewsletterPreferencesCard;
use PaywallProjectAccess\Integrations\NewsletterGlue\NgEspClient;
use PaywallProjectAccess\Integrations\NewsletterGlue\SubscriberFields as NewsletterGlueFields;
use PaywallProjectAccess\Integrations\NewsletterGlue\SubscriberSync as NewsletterGlueSync;
use PaywallProjectAccess\Integrations\NewsletterGlue\SyncQueue as NewsletterGlueQueue;
use PaywallProjectAccess\Notifications\Slack;
use PaywallProjectAccess\Notifications\Zapier;
use PaywallProjectAccess\Registration\RegistrationFields;
use PaywallProjectAccess\Registration\Redirects;
use PaywallProjectAccess\Registration\Captcha;
use PaywallProjectAccess\Database\DatabasePruner;
use PaywallProjectAccess\Restrictions\CommentGate;
use PaywallProjectAccess\Restrictions\ContentAccessService;
use PaywallProjectAccess\Restrictions\IpBlocker;
use PaywallProjectAccess\Restrictions\IpExceptionRepository;
use PaywallProjectAccess\Restrictions\IpLogPruner;
use PaywallProjectAccess\Restrictions\PaywallCardDataBuilder;
use PaywallProjectAccess\Restrictions\MeterOptOutHandler;
use PaywallProjectAccess\Restrictions\RestrictionEngine;
use PaywallProjectAccess\Rest\RestRouter;
use PaywallProjectAccess\Rss\SubscriberFeed;
use PaywallProjectAccess\Subscriptions\CouponRepository;
use PaywallProjectAccess\Subscriptions\GiftCheckoutService;
use PaywallProjectAccess\Subscriptions\Gifts;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\ExpirationCron;
use PaywallProjectAccess\Subscriptions\RenewalNotice;
use PaywallProjectAccess\Subscriptions\RenewalReminder;
use PaywallProjectAccess\Subscriptions\CheckoutResume;
use PaywallProjectAccess\Subscriptions\AbandonedCheckouts;
use PaywallProjectAccess\Subscriptions\AbandonedCheckoutRepository;
use PaywallProjectAccess\Subscriptions\AddOns;
use PaywallProjectAccess\Subscriptions\AddOnLifecycle;
use PaywallProjectAccess\Extras\ExtraLifecycle;
use PaywallProjectAccess\Extras\ExtraOrders;
use PaywallProjectAccess\Extras\ExtraRepository;
use PaywallProjectAccess\Extras\ExtraService;
use PaywallProjectAccess\Frontend\ExtrasView;
use PaywallProjectAccess\Subscriptions\CheckoutLeadRepository;
use PaywallProjectAccess\Subscriptions\CheckoutLeads;
use PaywallProjectAccess\Subscriptions\PaymentHistory;
use PaywallProjectAccess\Emails\EmailUnsubscribes;
use PaywallProjectAccess\Subscriptions\ShippingSurchargeService;
use PaywallProjectAccess\Subscriptions\SubscriptionCheckoutService;
use PaywallProjectAccess\Subscriptions\QuoteStore;
use PaywallProjectAccess\Subscriptions\RefundService;
use PaywallProjectAccess\Subscriptions\SubscriptionService;
use PaywallProjectAccess\Subscriptions\SubscriberAdminService;
use PaywallProjectAccess\Subscriptions\ReconcileService;
use PaywallProjectAccess\Subscriptions\StripeStatusReconciler;
use PaywallProjectAccess\Subscriptions\SupportActionService;
use PaywallProjectAccess\Subscriptions\TransactionRepository;
use PaywallProjectAccess\Subscriptions\LevelService;
use PaywallProjectAccess\Subscriptions\CouponService;
use PaywallProjectAccess\Support\AuditLog;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\Cron;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\LegacyPrintCleanup;
use PaywallProjectAccess\Export\ExportTemplateBuilder;
use PaywallProjectAccess\Export\ExportTemplateMailer;
use PaywallProjectAccess\Support\Settings;
use PaywallProjectAccess\Support\SettingsService;

/**
 * Main plugin class. Bootstraps services and wires WordPress hooks.
 *
 * @package PaywallProjectAccess
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Option that asks the next request to finish an activation that could not
	 * safely run in the request that triggered it. See activate().
	 */
	public const ACTIVATION_PENDING_OPTION = 'ppaccess_activation_pending';

	/**
	 * Whether the plugin has already been booted.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Whether register_services() has already filled the container.
	 *
	 * @var bool
	 */
	private bool $services_registered = false;

	/**
	 * Private constructor — use instance() to obtain the singleton.
	 */
	private function __construct() {
		$this->container = new Container();
	}

	/**
	 * Returns the singleton instance, creating it if necessary.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Returns the service container.
	 *
	 * @return Container
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Boots the plugin: registers services, loads text domain, and wires hooks.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$this->register_services();
		$this->wire_hooks();

		// Late on init, so post types and rewrite rules from every module are
		// registered before an activation deferred by activate() flushes them.
		add_action( 'init', array( $this, 'run_pending_activation' ), 99 );
	}

	/**
	 * Registers all plugin services into the container.
	 *
	 * @return void
	 */
	private function register_services(): void {
		// Activation and boot both need the services. Registering twice would
		// throw (Container::factory() refuses duplicates), so the second call is
		// a no-op.
		if ( $this->services_registered ) {
			return;
		}
		$this->services_registered = true;

		$c = $this->container;

		$c->factory( Settings::class, static fn() => new Settings() );
		$c->factory( CurrencyFormatter::class, static fn( Container $cc ) => new CurrencyFormatter( $cc->get( Settings::class ) ) );
		$c->factory( Logger::class, static fn( Container $cc ) => new Logger( $cc->get( Settings::class ) ) );
		$c->factory( AnalyticsEvents::class, static fn( Container $cc ) => new AnalyticsEvents( $cc->get( Logger::class ) ) );
		$c->factory( Capabilities::class, static fn() => new Capabilities() );
		$c->factory( Cron::class, static fn() => new Cron() );
		$c->factory( DbSchema::class, static fn() => new DbSchema() );
		$c->factory( Migrator::class, static fn( Container $cc ) => new Migrator( $cc->get( DbSchema::class ), $cc->get( Capabilities::class ) ) );
		$c->factory( LevelRepository::class, static fn() => new LevelRepository() );
		$c->factory(
			\PaywallProjectAccess\Setup\SetupStatus::class,
			static fn( Container $cc ) => new \PaywallProjectAccess\Setup\SetupStatus(
				$cc->get( Settings::class ),
				$cc->get( LevelRepository::class )
			)
		);
		$c->factory( CouponRepository::class, static fn() => new CouponRepository() );
		$c->factory( TransactionRepository::class, static fn() => new TransactionRepository() );
		$c->factory( IpExceptionRepository::class, static fn() => new IpExceptionRepository() );
		$c->factory( LeakyPaywallHistory::class, static fn( Container $cc ) => new LeakyPaywallHistory( SourceDb::site(), $cc->get( TransactionRepository::class ), $cc->get( GroupService::class ), LeakyPaywallSource::stored_settings(), LeakyPaywallSource::site_suffix() ) );
		$c->factory( LeakyPaywallSettings::class, static fn( Container $cc ) => new LeakyPaywallSettings( $cc->get( Settings::class ), LeakyPaywallSource::stored_settings() ) );
		$c->factory( StripeGateway::class, static fn( Container $cc ) => new StripeGateway( $cc->get( Settings::class ) ) );
		$c->factory( AuthorizeNetGateway::class, static fn( Container $cc ) => new AuthorizeNetGateway( $cc->get( Settings::class ) ) );
		$anet_or_null = static fn( Container $cc ): ?AuthorizeNetGateway => GatewayResolver::is_authorizenet_enabled( $cc->get( Settings::class ) )
			? $cc->get( AuthorizeNetGateway::class )
			: null;
		$c->factory( GatewayResolver::class, static fn( Container $cc ) => new GatewayResolver( $cc->get( Settings::class ), $cc->get( StripeGateway::class ), $anet_or_null( $cc ) ) );
		$c->factory( AuditLog::class, static fn() => new AuditLog() );
		$c->factory( QuoteStore::class, static fn() => new QuoteStore() );
		$c->factory(
			RefundService::class,
			static fn( Container $cc ) => new RefundService(
				$cc->get( StripeGateway::class ),
				$cc->get( TransactionRepository::class ),
				$cc->get( QuoteStore::class ),
				$cc->get( AuditLog::class ),
				$anet_or_null( $cc )
			)
		);
		$c->factory(
			SubscriptionService::class,
			static fn( Container $cc ) => new SubscriptionService(
				$cc->get( LevelRepository::class ),
				$cc->get( StripeGateway::class ),
				$cc->get( TransactionRepository::class ),
				$cc->get( CouponRepository::class ),
				$cc->get( AuditLog::class ),
				$cc->get( QuoteStore::class ),
				$cc->get( Settings::class ),
				$anet_or_null( $cc )
			)
		);
		$c->factory(
			AddOns::class,
			static fn( Container $cc ) => new AddOns(
				$cc->get( StripeGateway::class ),
				$cc->get( LevelRepository::class ),
				$cc->get( TransactionRepository::class ),
				$cc->get( Logger::class )
			)
		);
		$c->factory( AddOnLifecycle::class, static fn( Container $cc ) => new AddOnLifecycle( $cc->get( AddOns::class ) ) );
		$c->factory( ExtraRepository::class, static fn() => new ExtraRepository() );
		$c->factory( ExtraOrders::class, static fn() => new ExtraOrders() );
		$c->factory(
			ExtraService::class,
			static fn( Container $cc ) => new ExtraService(
				$cc->get( ExtraRepository::class ),
				$cc->get( ExtraOrders::class ),
				$cc->get( StripeGateway::class ),
				$cc->get( TransactionRepository::class ),
				$cc->get( Settings::class ),
				$cc->get( Logger::class ),
				$cc->get( LevelRepository::class )
			)
		);
		$c->factory( ExtrasView::class, static fn( Container $cc ) => new ExtrasView( $cc->get( ExtraService::class ), $cc->get( ExtraRepository::class ), $cc->get( ExtraOrders::class ), $cc->get( Settings::class ), new \PaywallProjectAccess\Subscriptions\PaymentMethodLabels( $cc->get( StripeGateway::class ) ) ) );
		$c->factory( ExtraLifecycle::class, static fn( Container $cc ) => new ExtraLifecycle( $cc->get( ExtraService::class ), $cc->get( ExtraRepository::class ), $cc->get( EmailService::class ), $cc->get( Settings::class ) ) );
		$c->factory( SubscriberAdminService::class, static fn( Container $cc ) => new SubscriberAdminService( $cc->get( SubscriptionService::class ), $cc->get( StripeGateway::class ), $cc->get( AuditLog::class ), $cc->get( QuoteStore::class ) ) );
		$c->factory( SubscriberImportService::class, static fn( Container $cc ) => new SubscriberImportService( $cc->get( StripeGateway::class ), $cc->get( LevelRepository::class ), new SubscriberImporter(), $cc->get( QuoteStore::class ), $cc->get( AuditLog::class ) ) );
		$c->factory( SourceCredentials::class, static fn() => new SourceCredentials() );
		$c->factory(
			ImportSources::class,
			static fn( Container $cc ) => new ImportSources(
				SourceDb::site(),
				$cc->get( LevelRepository::class ),
				$cc->get( StripeGateway::class ),
				$cc->get( Settings::class ),
				$cc->get( SourceCredentials::class ),
				new SourceHttp()
			)
		);
		$c->factory( DirectImport::class, static fn( Container $cc ) => new DirectImport( $cc->get( ImportSources::class ), $cc->get( SubscriberImportService::class ) ) );
		$c->factory(
			ShippingSurchargeService::class,
			static fn( Container $cc ) => new ShippingSurchargeService(
				$cc->get( StripeGateway::class )
			)
		);
		$c->factory(
			SubscriptionCheckoutService::class,
			static fn( Container $cc ) => new SubscriptionCheckoutService(
				$cc->get( LevelRepository::class ),
				$cc->get( StripeGateway::class ),
				$cc->get( SubscriptionService::class ),
				$cc->get( TransactionRepository::class ),
				$cc->get( AnalyticsEvents::class ),
				$cc->get( Settings::class ),
				$cc->get( ShippingSurchargeService::class ),
				$cc->get( CheckoutResume::class ),
				$cc->get( AddOns::class ),
				$anet_or_null( $cc )
			)
		);
		$c->factory( AbandonedCheckoutRepository::class, static fn() => new AbandonedCheckoutRepository() );
		$c->factory( EmailUnsubscribes::class, static fn() => new EmailUnsubscribes() );
		$c->factory(
			AbandonedCheckouts::class,
			static fn( Container $cc ) => new AbandonedCheckouts(
				$cc->get( AbandonedCheckoutRepository::class ),
				$cc->get( EmailUnsubscribes::class ),
				$cc->get( EmailService::class ),
				$cc->get( CheckoutResume::class ),
				$cc->get( LevelRepository::class ),
				$cc->get( CouponRepository::class ),
				$cc->get( SubscriptionService::class ),
				$cc->get( TransactionRepository::class ),
				$cc->get( StripeGateway::class ),
				$cc->get( Settings::class ),
				$cc->get( Cron::class ),
				$cc->get( CurrencyFormatter::class ),
				$cc->get( Logger::class ),
				new PaymentHistory()
			)
		);
		$c->factory( CheckoutLeadRepository::class, static fn() => new CheckoutLeadRepository() );
		$c->factory(
			CheckoutLeads::class,
			static fn( Container $cc ) => new CheckoutLeads(
				$cc->get( CheckoutLeadRepository::class ),
				$cc->get( AbandonedCheckouts::class ),
				$cc->get( AbandonedCheckoutRepository::class ),
				$cc->get( EmailUnsubscribes::class ),
				$cc->get( LevelRepository::class ),
				$cc->get( EmailService::class ),
				$cc->get( Settings::class ),
				$cc->get( Cron::class ),
				new PaymentHistory()
			)
		);
		$c->factory( CheckoutResume::class, static fn( Container $cc ) => new CheckoutResume( $cc->get( EmailService::class ), $cc->get( TransactionRepository::class ) ) );
		$c->factory( EmailService::class, static fn( Container $cc ) => new EmailService( $cc->get( Settings::class ), $cc->get( Logger::class ) ) );
		$c->factory(
			Gifts::class,
			static fn( Container $cc ) => new Gifts(
				$cc->get( EmailService::class ),
				$cc->get( LevelRepository::class ),
				$cc->get( TransactionRepository::class ),
				$cc->get( CouponRepository::class ),
				$cc->get( Settings::class ),
				$cc->get( CurrencyFormatter::class )
			)
		);
		$c->factory(
			GiftCheckoutService::class,
			static fn( Container $cc ) => new GiftCheckoutService(
				$cc->get( Gifts::class ),
				$cc->get( LevelRepository::class ),
				$cc->get( SubscriptionService::class ),
				$cc->get( StripeGateway::class ),
				$cc->get( CurrencyFormatter::class ),
				$cc->get( AnalyticsEvents::class ),
				$cc->get( Settings::class ),
				$cc->get( \PaywallProjectAccess\Extras\ExtraService::class ),
				$anet_or_null( $cc )
			)
		);
		$c->factory( ReadingHistoryRepository::class, static fn() => new ReadingHistoryRepository() );
		$c->factory( ReadingHistoryPrivacy::class, static fn( Container $cc ) => new ReadingHistoryPrivacy( $cc->get( ReadingHistoryRepository::class ) ) );
		$c->factory( SubscriberActivity::class, static fn( Container $cc ) => new SubscriberActivity( $cc->get( ReadingHistoryRepository::class ) ) );
		$c->factory( ExportTemplateBuilder::class, static fn( Container $cc ) => new ExportTemplateBuilder( $cc->get( LevelRepository::class ) ) );
		$c->factory( ExportTemplateMailer::class, static fn( Container $cc ) => new ExportTemplateMailer( $cc->get( ExportTemplateBuilder::class ), $cc->get( Logger::class ) ) );
		$c->factory( LegacyPrintCleanup::class, static fn() => new LegacyPrintCleanup() );
		$c->factory( DashboardStats::class, static fn( Container $cc ) => new DashboardStats( $cc->get( TransactionRepository::class ), $cc->get( ArticleGiftRepository::class ) ) );
		$c->factory( Slack::class, static fn( Container $cc ) => new Slack( $cc->get( Settings::class ), $cc->get( LevelRepository::class ) ) );
		$c->factory( Zapier::class, static fn( Container $cc ) => new Zapier( $cc->get( Settings::class ), $cc->get( LevelRepository::class ) ) );
		$c->factory( NgEspClient::class, static fn() => new NgEspClient() );
		$c->factory( NewsletterGlueFields::class, static fn( Container $cc ) => new NewsletterGlueFields( $cc->get( LevelRepository::class ) ) );
		$c->factory( NewsletterGlueSync::class, static fn( Container $cc ) => new NewsletterGlueSync( $cc->get( NgEspClient::class ), $cc->get( NewsletterGlueFields::class ), $cc->get( Settings::class ) ) );
		$c->factory( NewsletterGlueQueue::class, static fn( Container $cc ) => new NewsletterGlueQueue( $cc->get( NewsletterGlueSync::class ), $cc->get( Logger::class ) ) );
		$c->factory( NewsletterGlueBackfill::class, static fn( Container $cc ) => new NewsletterGlueBackfill( $cc->get( NewsletterGlueSync::class ), $cc->get( NewsletterGlueQueue::class ) ) );
		$c->factory( NewsletterPreferences::class, static fn( Container $cc ) => new NewsletterPreferences( $cc->get( NgEspClient::class ), $cc->get( Settings::class ) ) );
		$c->factory( NewsletterPreferencesCard::class, static fn( Container $cc ) => new NewsletterPreferencesCard( $cc->get( NewsletterPreferences::class ) ) );
		$c->factory( EEditionStorage::class, static fn() => new EEditionStorage() );
		$c->factory( EEditionFiles::class, static fn( Container $cc ) => new EEditionFiles( $cc->get( EEditionStorage::class ) ) );
		$c->factory( EEditionPolicy::class, static fn( Container $cc ) => new EEditionPolicy( $cc->get( Settings::class ), $cc->get( LevelRepository::class ) ) );
		$c->factory( EEditionMigrator::class, static fn( Container $cc ) => new EEditionMigrator( $cc->get( EEditionFiles::class ), $cc->get( AuditLog::class ) ) );
		$c->factory( EEditionMediaControl::class, static fn( Container $cc ) => new EEditionMediaControl( $cc->get( Settings::class ), $cc->get( EEditionFiles::class ), $cc->get( EEditionMigrator::class ) ) );
		$c->factory(
			EEditionIntegration::class,
			static fn( Container $cc ) => new EEditionIntegration(
				$cc->get( Settings::class ),
				$cc->get( EEditionFiles::class ),
				$cc->get( EEditionPolicy::class ),
				new FileEndpoint( $cc->get( EEditionFiles::class ), $cc->get( EEditionPolicy::class ), new EEditionAccessPage( $cc->get( PaywallCardDataBuilder::class ), $cc->get( EEditionFiles::class ), $cc->get( Settings::class ) ) ),
				$cc->get( EEditionMigrator::class ),
				$cc->get( RestrictionEngine::class ),
				$cc->get( Logger::class )
			)
		);
		$c->factory( NewsletterGlueIntegration::class, static fn( Container $cc ) => new NewsletterGlueIntegration( $cc->get( NewsletterGlueQueue::class ), $cc->get( NewsletterGlueBackfill::class ), $cc->get( NewsletterPreferencesCard::class ), $cc->get( NewsletterPreferences::class ) ) );
		$c->factory( MailchimpSync::class, static fn( Container $cc ) => new MailchimpSync( $cc->get( Settings::class ), $cc->get( NewsletterGlueFields::class ), $cc->get( LevelRepository::class ) ) );
		$c->factory( MailchimpQueue::class, static fn( Container $cc ) => new MailchimpQueue( $cc->get( MailchimpSync::class ), $cc->get( Logger::class ) ) );
		$c->factory( MailchimpBackfill::class, static fn( Container $cc ) => new MailchimpBackfill( $cc->get( MailchimpSync::class ), $cc->get( MailchimpQueue::class ) ) );
		$c->factory( MailchimpIntegration::class, static fn( Container $cc ) => new MailchimpIntegration( $cc->get( MailchimpQueue::class ), $cc->get( MailchimpBackfill::class ) ) );
		$c->factory( CrmContact::class, static fn( Container $cc ) => new CrmContact( $cc->get( NewsletterGlueFields::class ), $cc->get( LevelRepository::class ) ) );
		$c->factory( GivebutterSync::class, static fn( Container $cc ) => new GivebutterSync( $cc->get( Settings::class ), $cc->get( CrmContact::class ), $cc->get( LevelRepository::class ), $cc->get( TransactionRepository::class ) ) );
		$c->factory( LittleGreenLightSync::class, static fn( Container $cc ) => new LittleGreenLightSync( $cc->get( Settings::class ), $cc->get( CrmContact::class ), $cc->get( LevelRepository::class ), $cc->get( TransactionRepository::class ) ) );
		$c->factory( CrmServices::key( GivebutterSync::ID ), static fn( Container $cc ) => new CrmServices( $cc->get( GivebutterSync::class ), $cc->get( Logger::class ), $cc->get( TransactionRepository::class ) ) );
		$c->factory( CrmServices::key( LittleGreenLightSync::ID ), static fn( Container $cc ) => new CrmServices( $cc->get( LittleGreenLightSync::class ), $cc->get( Logger::class ), $cc->get( TransactionRepository::class ) ) );
		$c->factory( MinilyticsTracker::class, static fn( Container $cc ) => new MinilyticsTracker( $cc->get( Settings::class ) ) );
		$c->factory( MinilyticsPayments::class, static fn( Container $cc ) => new MinilyticsPayments( $cc->get( TransactionRepository::class ), $cc->get( Settings::class ), $cc->get( Logger::class ) ) );
		$c->factory( MinilyticsSignupGoal::class, static fn( Container $cc ) => new MinilyticsSignupGoal( $cc->get( Settings::class ), $cc->get( Logger::class ) ) );
		$c->factory( MinilyticsIntegration::class, static fn( Container $cc ) => new MinilyticsIntegration( $cc->get( MinilyticsTracker::class ), $cc->get( MinilyticsPayments::class ), $cc->get( MinilyticsSignupGoal::class ) ) );
		$c->factory( PaywallCardDataBuilder::class, static fn( Container $cc ) => new PaywallCardDataBuilder( $cc->get( LevelRepository::class ), $cc->get( Settings::class ) ) );
		$c->factory( ArticleGiftRepository::class, static fn() => new ArticleGiftRepository() );
		$c->factory( ArticleGiftRedeemer::class, static fn( Container $cc ) => new ArticleGiftRedeemer( $cc->get( ArticleGiftRepository::class ) ) );
		$c->factory(
			ArticleGiftService::class,
			static fn( Container $cc ) => new ArticleGiftService(
				$cc->get( ArticleGiftRepository::class ),
				$cc->get( LevelRepository::class ),
				$cc->get( EmailService::class ),
				$cc->get( Logger::class )
			)
		);
		$c->factory( StaffShareService::class, static fn( Container $cc ) => new StaffShareService( $cc->get( ArticleGiftRepository::class ), $cc->get( Logger::class ) ) );
		$c->factory( StaffShareUi::class, static fn( Container $cc ) => new StaffShareUi( $cc->get( RestrictionEngine::class ), $cc->get( Settings::class ) ) );
		$c->factory( RestrictionEngine::class, static fn( Container $cc ) => new RestrictionEngine( $cc->get( LevelRepository::class ), $cc->get( Settings::class ), $cc->get( IpBlocker::class ), $cc->get( PaywallCardDataBuilder::class ) ) );
		$c->factory( MeterOptOutHandler::class, static fn( Container $cc ) => new MeterOptOutHandler( $cc->get( RestrictionEngine::class ) ) );
		$c->factory( GiftShortcodes::class, static fn( Container $cc ) => new GiftShortcodes( $cc->get( Gifts::class ), $cc->get( LevelRepository::class ), $cc->get( Settings::class ), $cc->get( StripeGateway::class ), $cc->get( CurrencyFormatter::class ), $cc->get( ExtrasView::class ) ) );
		$c->factory( FrontendSchema::class, static fn( Container $cc ) => new FrontendSchema( $cc->get( RestrictionEngine::class ) ) );
		$c->factory( ArticlePrint::class, static fn( Container $cc ) => new ArticlePrint( $cc->get( Settings::class ) ) );
		$c->factory( \PaywallProjectAccess\Frontend\PastDueNotice::class, static fn( Container $cc ) => new \PaywallProjectAccess\Frontend\PastDueNotice( $cc->get( Settings::class ), $cc->get( LevelRepository::class ), $cc->get( \PaywallProjectAccess\Extras\ExtraOrders::class ) ) );
		$c->factory( \PaywallProjectAccess\Frontend\OwnPlanCheckout::class, static fn( Container $cc ) => new \PaywallProjectAccess\Frontend\OwnPlanCheckout( $cc->get( Settings::class ), $cc->get( LevelRepository::class ) ) );
		$c->factory( \PaywallProjectAccess\Frontend\PromoBar::class, static fn( Container $cc ) => new \PaywallProjectAccess\Frontend\PromoBar( $cc->get( Settings::class ), $cc->get( \PaywallProjectAccess\Extras\ExtraService::class ), $cc->get( \PaywallProjectAccess\Frontend\PastDueNotice::class ) ) );
		$c->factory( PasswordlessLogin::class, static fn() => new PasswordlessLogin() );
		$c->factory( ProfilePhoto::class, static fn() => new ProfilePhoto() );
		$c->factory( IpBlocker::class, static fn( Container $cc ) => new IpBlocker( $cc->get( Settings::class ) ) );
		$c->factory( AiShield::class, static fn( Container $cc ) => new AiShield( $cc->get( Settings::class ) ) );
		$c->factory( CommentGate::class, static fn( Container $cc ) => new CommentGate( $cc->get( Settings::class ) ) );
		$c->factory( Captcha::class, static fn( Container $cc ) => new Captcha( $cc->get( Settings::class ) ) );
		$c->factory( Redirects::class, static fn( Container $cc ) => new Redirects( $cc->get( Settings::class ) ) );
		$c->factory( RegistrationFields::class, static fn() => new RegistrationFields() );
		$c->factory( ExpirationCron::class, static fn( Container $cc ) => new ExpirationCron( $cc->get( Cron::class ), $cc->get( LevelRepository::class ) ) );
		$c->factory( IpLogPruner::class, static fn( Container $cc ) => new IpLogPruner( $cc->get( Cron::class ), $cc->get( Settings::class ) ) );
		$c->factory( DatabasePruner::class, static fn( Container $cc ) => new DatabasePruner( $cc->get( Cron::class ) ) );
		$c->factory( RenewalNotice::class, static fn( Container $cc ) => new RenewalNotice( $cc->get( EmailService::class ), $cc->get( LevelRepository::class ), $cc->get( Settings::class ), $cc->get( StripeGateway::class ) ) );
		$c->factory( RenewalReminder::class, static fn( Container $cc ) => new RenewalReminder( $cc->get( EmailService::class ), $cc->get( Cron::class ), $cc->get( LevelRepository::class ), $cc->get( Settings::class ) ) );
		$c->factory( WelcomeEmail::class, static fn( Container $cc ) => new WelcomeEmail( $cc->get( EmailService::class ), $cc->get( LevelRepository::class ), $cc->get( Settings::class ) ) );
		$c->factory( \PaywallProjectAccess\Subscriptions\CardUpdater::class, static fn( Container $cc ) => new \PaywallProjectAccess\Subscriptions\CardUpdater( $cc->get( StripeGateway::class ) ) );
		$c->factory( PaymentFailedEmail::class, static fn( Container $cc ) => new PaymentFailedEmail( $cc->get( EmailService::class ), $cc->get( LevelRepository::class ), $cc->get( Settings::class ) ) );
		$c->factory( AdminNotifications::class, static fn( Container $cc ) => new AdminNotifications( $cc->get( EmailService::class ), $cc->get( LevelRepository::class ), $cc->get( CurrencyFormatter::class ) ) );
		$c->factory( CancellationEmail::class, static fn( Container $cc ) => new CancellationEmail( $cc->get( EmailService::class ), $cc->get( LevelRepository::class ), $cc->get( Settings::class ) ) );
		$c->factory( GroupRepository::class, static fn() => new GroupRepository() );
		$c->factory( GroupService::class, static fn( Container $cc ) => new GroupService( $cc->get( GroupRepository::class ), $cc->get( EmailService::class ), $cc->get( LevelRepository::class ), $cc->get( SubscriptionService::class ), $cc->get( AuditLog::class ), $cc->get( StripeGateway::class ) ) );
		$c->factory( GroupBackfill::class, static fn( Container $cc ) => new GroupBackfill( $cc->get( GroupService::class ), $cc->get( LevelRepository::class ) ) );
		$c->factory( GroupDashboardShortcode::class, static fn( Container $cc ) => new GroupDashboardShortcode( $cc->get( GroupService::class ), $cc->get( Settings::class ) ) );
		$c->factory( VisibilityMetabox::class, static fn() => new VisibilityMetabox() );
		$c->factory( ContentAccessService::class, static fn( Container $cc ) => new ContentAccessService( $cc->get( LevelRepository::class ) ) );
		$c->factory( SettingsService::class, static fn( Container $cc ) => new SettingsService( $cc->get( Settings::class ), $cc->get( Zapier::class ), $cc->get( NgEspClient::class ), $cc->get( CouponRepository::class ) ) );
		$c->factory( SubscriberFeed::class, static fn( Container $cc ) => new SubscriberFeed( $cc->get( Settings::class ), $cc->get( RestrictionEngine::class ) ) );
		$c->factory(
			ShortcodeRegistry::class,
			static fn( Container $cc ) => new ShortcodeRegistry(
				$cc->get( RestrictionEngine::class ),
				$cc->get( LevelRepository::class ),
				$cc->get( Settings::class ),
				$cc->get( StripeGateway::class ),
				$cc->get( SubscriberFeed::class ),
				$cc->get( CurrencyFormatter::class ),
				$cc->get( ArticleGiftService::class )
			)
		);
		$c->factory( RestRouter::class, static fn( Container $cc ) => new RestRouter( $cc ) );
		$c->factory( AdminMenu::class, static fn( Container $cc ) => new AdminMenu( $cc ) );
		$c->factory( FormHandlerDispatcher::class, static fn( Container $cc ) => new FormHandlerDispatcher( $cc ) );
		$c->factory( AbilitiesModule::class, static fn( Container $cc ) => new AbilitiesModule( $cc ) );
		$c->factory( ReconcileService::class, static fn( Container $cc ) => new ReconcileService( $cc->get( StripeGateway::class ), $cc->get( AuditLog::class ) ) );
		$c->factory( \PaywallProjectAccess\Gateways\Stripe\StripePaymentHistoryImport::class, static fn( Container $cc ) => new \PaywallProjectAccess\Gateways\Stripe\StripePaymentHistoryImport( $cc->get( StripeGateway::class ), $cc->get( TransactionRepository::class ) ) );
		$c->factory( StripeStatusReconciler::class, static fn( Container $cc ) => new StripeStatusReconciler( $cc->get( StripeGateway::class ), $cc->get( AuditLog::class ), $cc->get( LevelRepository::class ) ) );
		$c->factory(
			SupportActionService::class,
			static fn( Container $cc ) => new SupportActionService(
				$cc->get( StripeGateway::class ),
				$cc->get( AuditLog::class ),
				$cc->get( SubscriptionService::class ),
				$cc->get( Settings::class ),
				$cc->get( ArticleGiftService::class ),
				$cc->get( Gifts::class ),
				$cc->get( WelcomeEmail::class ),
				$cc->get( GroupService::class ),
				$cc->get( EmailService::class ),
				$cc->get( CouponRepository::class )
			)
		);
		$c->factory(
			LevelService::class,
			static fn( Container $cc ) => new LevelService(
				$cc->get( LevelRepository::class ),
				$cc->get( StripeGateway::class ),
				$cc->get( ShippingSurchargeService::class ),
				$cc->get( GroupBackfill::class ),
				$cc->get( EmailService::class ),
				$cc->get( Settings::class ),
				$cc->get( AuditLog::class )
			)
		);
		$c->factory( CouponService::class, static fn( Container $cc ) => new CouponService( $cc->get( CouponRepository::class ), $cc->get( StripeGateway::class ), $cc->get( AuditLog::class ) ) );
	}

	/**
	 * Wires all WordPress action and filter hooks for registered services.
	 *
	 * @return void
	 */
	private function wire_hooks(): void {
		// First, so every string the hooks below produce is already in the
		// brand's and the wording's words.
		( new \PaywallProjectAccess\Brand\Vocabulary( $this->container->get( Settings::class ) ) )->register();

		// WooCommerce is an optional, default-disabled integration. Keep its
		// classes completely unloaded (and its lifecycle hooks absent) unless an
		// administrator explicitly enables the setting.
		if ( 1 === (int) $this->container->get( Settings::class )->get( 'woocommerce_enabled', 0 ) ) {
			$woo_class = 'PaywallProjectAccess\\Integrations\\WooCommerce\\WooCommerceIntegration';
			$this->container->factory(
				$woo_class,
				function ( Container $container ) use ( $woo_class ): object {
					return new $woo_class(
						$container->get( LevelRepository::class ),
						$container->get( SubscriptionService::class ),
						$container->get( TransactionRepository::class ),
						$container->get( EmailService::class ),
						$container->get( Logger::class )
					);
				}
			);
			$this->container->get( $woo_class )->register();
		}

		$this->container->get( Capabilities::class )->register_filter();
		$this->container->get( AbilitiesModule::class )->register();

		// Bundled translations (languages/). Init is the first hook where the
		// site and user language are both known.
		add_action( 'init', array( \PaywallProjectAccess\Support\ScriptTranslations::class, 'load_textdomain' ), 0 );

		// Cron / Action Scheduler bootstrap.
		$this->container->get( Cron::class )->register();
		add_action(
			'init',
			static function (): void {
				self::ensure_heartbeat_scheduled();
			}
		);

		// Restriction engine + frontend filters.
		$this->container->get( RestrictionEngine::class )->register();
		$this->container->get( MeterOptOutHandler::class )->register();
		$this->container->get( SubscriberFeed::class )->register();
		$this->container->get( SubscriberActivity::class )->register();
		$this->container->get( ReadingHistoryPrivacy::class )->register();
		$this->container->get( ShortcodeRegistry::class )->register();
		$this->container->get( ArticlePrint::class )->register();
		$this->container->get( \PaywallProjectAccess\Frontend\PastDueNotice::class )->register();
		$this->container->get( \PaywallProjectAccess\Frontend\PromoBar::class )->register();
		$this->container->get( \PaywallProjectAccess\Frontend\OwnPlanCheckout::class )->register();
		$this->container->get( StaffShareUi::class )->register();
		$this->container->get( FrontendSchema::class )->register();
		$this->container->get( PasswordlessLogin::class )->register();
		$this->container->get( CheckoutResume::class )->register();
		$this->container->get( AbandonedCheckouts::class )->register();
		$this->container->get( CheckoutLeads::class )->register();
		$this->container->get( LegacyPrintCleanup::class )->register();
		$this->container->get( ExportTemplateMailer::class )->register();
		$this->container->get( IpBlocker::class )->register();
		$this->container->get( AiShield::class )->register();
		$this->container->get( EEditionIntegration::class )->register();
		$this->container->get( EEditionMediaControl::class )->register();
		$this->container->get( CommentGate::class )->register();
		$this->container->get( Captcha::class )->register();
		$this->container->get( Redirects::class )->register();
		$this->container->get( RegistrationFields::class )->register();

		// Notify subscriber when their recurring subscription is cancelled
		// because they switched to a non-recurring plan.
		add_action(
			'ppaccess_subscription_switched_to_non_recurring',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $old_sub_id required by callback signature but unused.
			function ( int $user_id, int $new_level_id, string $old_sub_id ): void {
				$user = get_user_by( 'id', $user_id );
				if ( ! $user ) {
					return;
				}
				$level = $this->container->get( \PaywallProjectAccess\Subscriptions\LevelRepository::class )->find( $new_level_id );
				$site  = get_bloginfo( 'name' );
				/* translators: 1: site name, 2: new plan name */
				$subject = sprintf( __( '[%1$s] Your subscription has been updated', 'paywallproject' ), $site );
				$body    = sprintf(
					/* translators: 1: first name, 2: site name, 3: plan name */
					__(
						"Hi %1\$s,\n\nYou've switched to a new plan on %2\$s.\n\nBecause you moved to a one-time access plan (%3\$s), your previous recurring subscription has been cancelled. You won't be charged again on your old plan.\n\nThank you for your support!\n\n%2\$s",
						'paywallproject'
					),
					'' !== $user->display_name ? $user->display_name : $user->user_email,
					$site,
					$level ? $level->name : __( 'new plan', 'paywallproject' )
				);
				wp_mail( $user->user_email, $subject, $body );
			},
			10,
			3
		);

		// Durable record of every subscriber status transition. Cancellation and
		// churn reporting reads these rows; without this hook the event was never
		// written and both numbers sat at zero regardless of what actually
		// happened. Priority 5 so the record exists before notification handlers
		// on the same action start firing outbound requests.
		add_action(
			'ppaccess_subscriber_status_changed',
			function ( int $user_id, string $new_status, string $old_status, string $source = 'system' ): void {
				$this->container->get( AnalyticsEvents::class )->status_changed( $user_id, $new_status, $old_status, $source );
			},
			5,
			4
		);

		// Notifications + cron tasks.
		$this->container->get( Slack::class )->register();
		$this->container->get( Zapier::class )->register();
		$this->container->get( \PaywallProjectAccess\Gateways\Stripe\StripePaymentHistoryImport::class )->register();
		// Off by default. Nothing in it runs, and Newsletter Glue is never
		// contacted, until an administrator switches it on.
		if ( 1 === (int) $this->container->get( Settings::class )->get( 'newsletter_glue_enabled', 0 ) ) {
			$this->container->get( NewsletterGlueIntegration::class )->register();
		}
		// Off by default. Mailchimp is never contacted until an
		// administrator switches it on.
		if ( 1 === (int) $this->container->get( Settings::class )->get( 'mailchimp_enabled', 0 ) ) {
			$this->container->get( MailchimpIntegration::class )->register();
		}
		// Off by default. Givebutter and Little Green Light are never
		// contacted until an administrator switches them on.
		foreach ( CrmServices::ids() as $crm ) {
			if ( 1 === (int) $this->container->get( Settings::class )->get( $crm . '_enabled', 0 ) ) {
				$this->container->get( CrmServices::key( $crm ) )->integration->register();
			}
		}
		// Off by default. No script is added and nothing is sent until an
		// administrator switches it on.
		if ( 1 === (int) $this->container->get( Settings::class )->get( 'minilytics_enabled', 0 ) ) {
			$this->container->get( MinilyticsIntegration::class )->register();
		}
		$this->container->get( ExpirationCron::class )->register();
		$this->container->get( RenewalReminder::class )->register();
		$this->container->get( RenewalNotice::class )->register();
		$this->container->get( AddOnLifecycle::class )->register();
		$this->container->get( ExtraLifecycle::class )->register();
		$this->container->get( IpLogPruner::class )->register();
		$this->container->get( DatabasePruner::class )->register();

		// Keep the platform fee shown in settings honest. The hub applies the fee
		// to the charge, so this figure is display only — which is why it rides
		// the existing hourly heartbeat rather than blocking a page render. It is
		// gated internally to one call a day and returns immediately on a site
		// that is not connected.
		//
		// Registered out here rather than with the admin wiring on purpose:
		// WP-Cron does not run in an admin context, so a listener added inside
		// is_admin() would never fire.
		add_action(
			'ppaccess_cron_heartbeat',
			function (): void {
				$gateway = new \PaywallProjectAccess\Gateways\Stripe\StripeGateway( $this->container->get( Settings::class ) );
				( new \PaywallProjectAccess\Gateways\Stripe\ConnectService( $gateway ) )->maybe_refresh_fee();
			}
		);
		$this->container->get( WelcomeEmail::class )->register();
		$this->container->get( PaymentFailedEmail::class )->register();
		\PaywallProjectAccess\Subscriptions\BankPaymentGrace::register();
		( new \PaywallProjectAccess\Gateways\Stripe\WebhookEvents( $this->container->get( Settings::class ) ) )->register();
		$this->container->get( AdminNotifications::class )->register();
		$this->container->get( CancellationEmail::class )->register();
		$this->container->get( GroupService::class )->register();
		$this->container->get( GroupDashboardShortcode::class )->register();
		$this->container->get( Gifts::class )->register();
		$this->container->get( GiftShortcodes::class )->register();
		$this->container->get( ProfilePhoto::class )->register();

		// REST: register the authentication error filter early so it is in place
		// before WP dispatches the request (rest_api_init fires too late for this).
		$this->container->get( RestRouter::class )->register_auth_filter();

		// REST routes.
		add_action(
			'rest_api_init',
			function (): void {
				$this->container->get( RestRouter::class )->register();
			}
		);

		$this->container->get( Migrator::class )->register();

		// Admin: menu, form dispatcher, assets, metaboxes.
		if ( is_admin() ) {
			$this->container->get( AdminMenu::class )->register();
			$this->container->get( FormHandlerDispatcher::class )->register();
			$this->container->get( VisibilityMetabox::class )->register();

			// Catches the publisher coming back from the Stripe connect service.
			( new \PaywallProjectAccess\Gateways\Stripe\ConnectReturn( $this->container->get( Settings::class ) ) )->register();

			// Says what setup is outstanding, on this plugin's screens only.
			( new \PaywallProjectAccess\Setup\SetupNotice(
				$this->container->get( \PaywallProjectAccess\Setup\SetupStatus::class )
			) )->register();
		}
	}

	/**
	 * Plugin activation hook: sets up capabilities, runs migrations, and seeds defaults.
	 *
	 * When this copy of the plugin has already booted in the current request,
	 * the work is left to the next request instead. That is what an update
	 * run inside a live request looks like: Plugin_Upgrader::upgrade()
	 * deactivates the plugin, replaces its files, and the caller then calls
	 * activate_plugin() in the same PHP process (some remote site-management
	 * tools do this; wp-admin's own updates and WP-CLI never deactivate).
	 * WordPress does not include the main file again, so the classes in memory
	 * are the ones loaded before the files changed, while any class loaded from
	 * here on comes from the new release. Running migrations on that mix, or registering the
	 * services a second time into the container that boot() already filled,
	 * throws, the activation fails and WordPress leaves the plugin inactive.
	 * The next request loads only the new files and finishes the job in
	 * run_pending_activation().
	 *
	 * @return void
	 */
	public static function activate(): void {
		$plugin = self::instance();
		if ( $plugin->booted ) {
			update_option( self::ACTIVATION_PENDING_OPTION, (string) time(), true );
			return;
		}

		$plugin->register_services();
		delete_option( self::ACTIVATION_PENDING_OPTION );
		self::run_activation_tasks( $plugin->container );
	}

	/**
	 * Finish an activation that activate() deferred. Runs on init of the first
	 * request after it, once: deleting the option is the claim, so when
	 * several requests arrive together only the one whose delete removed the
	 * row does the work.
	 *
	 * @return void
	 */
	public function run_pending_activation(): void {
		if ( false === get_option( self::ACTIVATION_PENDING_OPTION, false ) ) {
			return;
		}
		if ( ! delete_option( self::ACTIVATION_PENDING_OPTION ) ) {
			return;
		}
		self::run_activation_tasks( $this->container );
	}

	/**
	 * The activation work itself. Every step is safe to repeat.
	 *
	 * @param Container $container A container that register_services() filled.
	 * @return void
	 */
	private static function run_activation_tasks( Container $container ): void {
		( new Capabilities() )->add();
		$container->get( Migrator::class )->run();
		( new Settings() )->seed_defaults();

		self::ensure_heartbeat_scheduled();

		flush_rewrite_rules();
	}

	/**
	 * Ensure the plugin heartbeat exists after code updates, not only activation.
	 *
	 * @return void
	 */
	private static function ensure_heartbeat_scheduled(): void {
		if ( ! wp_next_scheduled( 'ppaccess_cron_heartbeat' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'ppaccess_cron_heartbeat' );
		}
	}

	/**
	 * Plugin deactivation hook: unschedules cron events and flushes rewrite rules.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'ppaccess_cron_heartbeat' );
		wp_unschedule_hook( ExportTemplateMailer::SEND_HOOK );
		LegacyPrintCleanup::run();
		flush_rewrite_rules();
	}
}
