<?php
/**
 * Tools page (import/export/event log).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Admin\ListTables\SubscriberLevelPresets;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Export\ExportFileWriter;
use PaywallProjectAccess\Export\ExportTemplates;
use PaywallProjectAccess\Integrations\Crm\CrmServices;
use PaywallProjectAccess\Integrations\Mailchimp\MailchimpBackfill;
use PaywallProjectAccess\Integrations\NewsletterGlue\Backfill as NewsletterGlueBackfill;
use PaywallProjectAccess\Admin\FormHandlers\NewsletterGlueBackfillStepHandler;
use PaywallProjectAccess\Admin\FormHandlers\StripePaymentHistoryStepHandler;
use PaywallProjectAccess\Gateways\Stripe\StripePaymentHistoryImport;
use PaywallProjectAccess\Admin\FormHandlers\StripeStatusBatchHandler;
use PaywallProjectAccess\Gateways\Stripe\StripeGateway;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Subscriptions\StripeStatusReconciler;
use PaywallProjectAccess\Support\Settings;

/**
 * Tools admin page.
 *
 * @package PaywallProjectAccess
 */
final class ToolsPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-tools';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Tools';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Import subscribers from another platform, export them, and inspect system events.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view routing.
		$editing = isset( $_GET['export_template'] ) ? sanitize_key( wp_unslash( (string) $_GET['export_template'] ) ) : '';
		if ( '' !== $editing ) {
			$this->render_export_template_editor( $editing );
			return;
		}
		if ( ImportWizardPanel::requested() ) {
			ImportWizardPanel::render( $this->container->get( LevelRepository::class )->all() );
			return;
		}
		$event_view = $this->event_view();
		/** @var Settings $settings */
		$settings           = $this->container->get( Settings::class );
		$newsletter_glue_on = 1 === (int) $settings->get( 'newsletter_glue_enabled', 0 );
		$mailchimp_on       = 1 === (int) $settings->get( 'mailchimp_enabled', 0 );
		?>
		<div class="ppaccess-tools-page">
			<div class="ppaccess-tools-grid">
				<section class="ppaccess-card ppaccess-tool-card ppaccess-tool-card--export" id="ppaccess-export-subscribers">
					<div class="ppaccess-tool-card__heading">
						<span class="ppaccess-tool-card__icon dashicons dashicons-download" aria-hidden="true"></span>
						<h3><?php esc_html_e( 'Export subscribers', 'paywallproject' ); ?></h3>
					</div>
					<div class="ppaccess-export-panes">
					<div class="ppaccess-export-pane">
					<h4><?php esc_html_e( 'One-off export', 'paywallproject' ); ?></h4>
					<form class="ppaccess-tool-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'ppaccess_export_subscribers' ); ?>
						<input type="hidden" name="action" value="ppaccess_export_subscribers">
						<?php $export_presets = SubscriberLevelPresets::sanitize_list( get_option( SubscriberLevelPresets::OPTION, array() ) ); ?>
						<?php if ( ! empty( $export_presets ) ) : ?>
							<label for="ppaccess-export-preset"><?php esc_html_e( 'Filter by saved level preset', 'paywallproject' ); ?></label>
							<select name="ppaccess_preset" id="ppaccess-export-preset">
								<option value=""><?php esc_html_e( 'All subscribers', 'paywallproject' ); ?></option>
								<?php foreach ( $export_presets as $export_preset ) : ?>
									<option value="<?php echo esc_attr( $export_preset['name'] ); ?>"><?php echo esc_html( $export_preset['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
						<?php endif; ?>
						<?php
						/** @var LevelRepository $export_level_repo */
						$export_level_repo = $this->container->get( LevelRepository::class );
						$export_levels     = $export_level_repo->all();
						?>
						<?php if ( ! empty( $export_levels ) ) : ?>
							<label for="ppaccess-export-levels"><?php esc_html_e( 'Levels', 'paywallproject' ); ?></label>
							<select name="ppaccess_levels[]" id="ppaccess-export-levels" multiple size="<?php echo esc_attr( (string) min( 5, count( $export_levels ) ) ); ?>">
								<?php foreach ( $export_levels as $export_level ) : ?>
									<option value="<?php echo (int) $export_level->id; ?>" title="<?php echo esc_attr( $export_level->name ); ?>"><?php echo esc_html( $export_level->name ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Hold Ctrl/Cmd to select several. Leave unselected for all levels.', 'paywallproject' ); ?><?php echo ! empty( $export_presets ) ? ' ' . esc_html__( 'A level selection here overrides the saved preset.', 'paywallproject' ) : ''; ?></p>
						<?php endif; ?>
						<label for="ppaccess-export-status"><?php esc_html_e( 'Status', 'paywallproject' ); ?></label>
						<select name="ppaccess_status" id="ppaccess-export-status">
							<option value=""><?php esc_html_e( 'All statuses', 'paywallproject' ); ?></option>
							<?php foreach ( ExportTemplates::status_labels() as $export_status => $export_status_label ) : ?>
								<option value="<?php echo esc_attr( $export_status ); ?>"><?php echo esc_html( $export_status_label ); ?></option>
							<?php endforeach; ?>
						</select>
						<label for="ppaccess-export-expires-from"><?php esc_html_e( 'Expires between', 'paywallproject' ); ?></label>
						<div class="ppaccess-export-dates">
							<input type="date" name="ppaccess_expires_from" id="ppaccess-export-expires-from">
							<span aria-hidden="true">–</span>
							<input type="date" name="ppaccess_expires_to" id="ppaccess-export-expires-to">
						</div>
						<p class="description"><?php esc_html_e( 'Leave blank to ignore dates. When a range is set, "never expires" accounts are excluded.', 'paywallproject' ); ?></p>
						<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Download CSV', 'paywallproject' ); ?></button>
					</form>
					</div>
					<?php $this->render_export_templates(); ?>
					</div>
				</section>

				<?php $this->render_reconcile_payments_card(); ?>

				<?php $this->render_stripe_payment_history_card(); ?>

				<?php if ( $newsletter_glue_on ) : ?>
					<?php $this->render_newsletter_glue_card(); ?>
				<?php endif; ?>

				<?php if ( $mailchimp_on ) : ?>
					<?php $this->render_mailchimp_card(); ?>
				<?php endif; ?>

				<?php foreach ( CrmServices::ids() as $crm ) : ?>
					<?php if ( 1 === (int) $settings->get( $crm . '_enabled', 0 ) ) : ?>
						<?php $this->render_crm_card( $crm ); ?>
					<?php endif; ?>
				<?php endforeach; ?>

				<section class="ppaccess-card ppaccess-tool-card ppaccess-tool-card--import">
					<div class="ppaccess-tool-card__heading">
						<span class="ppaccess-tool-card__icon dashicons dashicons-upload" aria-hidden="true"></span>
						<h3><?php esc_html_e( 'Import subscribers', 'paywallproject' ); ?></h3>
					</div>
					<p class="description"><?php esc_html_e( 'Bring readers over from another system or a file. You\'ll review everything first — nothing changes until you confirm on the last step.', 'paywallproject' ); ?></p>
					<?php
					$found_sources = array_filter(
						$this->container->get( \PaywallProjectAccess\Migration\Sources\ImportSources::class )->catalog( get_current_user_id() ),
						static fn( array $source ): bool => 'site' === $source['kind']
					);
					?>
					<?php if ( array() !== $found_sources ) : ?>
						<p class="ppaccess-tool-card__found">
							<?php
							printf(
								/* translators: %s: plugins found, with member counts. */
								esc_html__( 'Found on this site: %s.', 'paywallproject' ),
								esc_html(
									implode(
										', ',
										array_map(
											/* translators: 1: plugin, 2: members. */
											static fn( array $source ): string => sprintf( __( '%1$s (%2$d members)', 'paywallproject' ), $source['label'], (int) $source['members'] ),
											$found_sources
										)
									)
								)
							);
							?>
						</p>
					<?php endif; ?>
					<div class="ppaccess-tool-actions">
						<a class="ppaccess-button ppaccess-button--secondary" href="<?php echo esc_url( ImportWizardPanel::url() ); ?>"><?php esc_html_e( 'Start an import', 'paywallproject' ); ?></a>
					</div>
				</section>

				<?php $this->render_stripe_status_card(); ?>
			</div>

			<?php $this->render_stripe_status_results(); ?>

			<section class="ppaccess-card ppaccess-event-log-card">
				<div class="ppaccess-event-log-header">
					<div>
						<h3><?php esc_html_e( 'Event log (last 100 matching events)', 'paywallproject' ); ?></h3>
						<p class="description"><?php esc_html_e( 'Warnings and errors are shown by default. Enable debug logging in Advanced settings to record verbose events.', 'paywallproject' ); ?></p>
					</div>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'ppaccess_clear_event_log' ); ?>
						<input type="hidden" name="action" value="ppaccess_clear_event_log">
						<button class="ppaccess-button ppaccess-button--danger" type="submit"><?php esc_html_e( 'Clear event log', 'paywallproject' ); ?></button>
					</form>
				</div>
				<form class="ppaccess-event-log-toolbar" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( $this->slug ); ?>">
					<label for="ppaccess_event_view"><?php esc_html_e( 'Show', 'paywallproject' ); ?></label>
					<select id="ppaccess_event_view" name="event_view">
						<option value="important" <?php selected( $event_view, 'important' ); ?>><?php esc_html_e( 'Warnings and errors', 'paywallproject' ); ?></option>
						<option value="all" <?php selected( $event_view, 'all' ); ?>><?php esc_html_e( 'All events', 'paywallproject' ); ?></option>
						<option value="debug" <?php selected( $event_view, 'debug' ); ?>><?php esc_html_e( 'Debug events', 'paywallproject' ); ?></option>
					</select>
					<button class="ppaccess-button ppaccess-button--secondary" type="submit"><?php esc_html_e( 'Apply', 'paywallproject' ); ?></button>
				</form>
				<?php
				$rows = $this->event_rows( $event_view );
				if ( empty( $rows ) ) {
					echo '<p class="ppaccess-event-log-empty">' . esc_html( $this->empty_event_message( $event_view ) ) . '</p>';
				} else {
					echo '<div class="ppaccess-event-log-table-wrap"><table class="wp-list-table widefat striped ppaccess-event-log-table"><thead><tr><th>Date</th><th>Level</th><th>Type</th><th>Source</th><th>Payload</th></tr></thead><tbody>';
					foreach ( $rows as $row ) {
						printf(
							'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td><code>%5$s</code></td></tr>',
							esc_html( (string) $row['created_at'] ),
							wp_kses_post( $this->render_level_badge( (string) $row['level'] ) ),
							esc_html( (string) $row['type'] ),
							wp_kses_post( $this->render_event_source( $row ) ),
							esc_html( $this->format_payload( (string) $row['payload'] ) )
						);
					}
					echo '</tbody></table></div>';
				}
				?>
			</section>
		</div>
		<?php
	}

	/**
	 * Whether Settings → Advanced → "Stripe reconciliation" is on.
	 *
	 * Both Stripe reconcile tools on this page sit behind it: the payments
	 * report with its expiry repair, and the canceled-subscriptions scan with
	 * Mark canceled and undo. Their handlers check it too.
	 *
	 * @return bool
	 */
	private function reconcile_enabled(): bool {
		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );
		return (bool) $settings->get( 'stripe_reconcile_enabled' );
	}

	/**
	 * The "Reconcile Stripe payments" tool card: report and expiry repair.
	 *
	 * @return void
	 */
	private function render_reconcile_payments_card(): void {
		if ( ! $this->stripe_status_available() ) {
			return;
		}
		?>
		<section class="ppaccess-card ppaccess-tool-card">
			<div class="ppaccess-tool-card__heading">
				<span class="ppaccess-tool-card__icon dashicons dashicons-randomize" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Reconcile Stripe payments', 'paywallproject' ); ?></h3>
			</div>
			<p class="description">
				<?php esc_html_e( 'Compares each live Stripe subscription\'s current period end against that subscriber\'s expiry date on this site, and lists any where the site is behind — a renewal that was paid in Stripe but never applied here. Only mismatches are included, so an empty report means everything is in step.', 'paywallproject' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Download the report first: it changes nothing, and it is the same list the repair acts on. Repair then moves each of those expiry dates forward to the period Stripe is billing. It only ever moves an expiry forward, only for a live Stripe subscription against a subscriber who is still active here, and it does not touch anyone\'s status. Everything it declines to touch is listed with the reason.', 'paywallproject' ); ?>
			</p>
			<form class="ppaccess-tool-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'ppaccess_reconcile_stripe' ); ?>
				<input type="hidden" name="action" value="ppaccess_reconcile_stripe">
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Download report (CSV)', 'paywallproject' ); ?></button>
				<button class="ppaccess-button ppaccess-button--secondary" type="submit" name="repair" value="1"
					onclick="return confirm( <?php echo esc_attr( wp_json_encode( __( 'This updates subscriber expiry dates from Stripe. Download the report first if you have not already. Continue?', 'paywallproject' ) ) ); ?> );">
					<?php esc_html_e( 'Repair expiry dates', 'paywallproject' ); ?>
				</button>
			</form>
		</section>
		<?php
	}

	/**
	 * The "Fetch past payments from Stripe" card, with the progress of the
	 * current or last run. Shows whenever Stripe is connected.
	 *
	 * @return void
	 */
	private function render_stripe_payment_history_card(): void {
		/** @var StripeGateway $stripe */
		$stripe = $this->container->get( StripeGateway::class );
		if ( ! $stripe->is_configured() ) {
			return;
		}
		/** @var StripePaymentHistoryImport $import */
		$import  = $this->container->get( StripePaymentHistoryImport::class );
		$state   = $import->state();
		$running = 'running' === ( $state['status'] ?? '' );
		?>
		<section class="ppaccess-card ppaccess-tool-card" id="ppaccess-stripe-history-card">
			<div class="ppaccess-tool-card__heading">
				<span class="ppaccess-tool-card__icon dashicons dashicons-backup" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Fetch past payments from Stripe', 'paywallproject' ); ?></h3>
			</div>
			<p class="description">
				<?php esc_html_e( 'Subscribers you imported keep their Stripe subscriptions, but their earlier payments were never recorded here, so their "Last paid" date stays blank until they renew. This copies each subscriber\'s paid Stripe invoices into Transactions, so "Last paid", payment history and exports fill in. It sends no emails and charges nobody, and payments already recorded are skipped, so you can run it again.', 'paywallproject' ); ?>
			</p>
			<?php if ( array() !== $state ) : ?>
				<p class="description" data-ppaccess-stripe-history="<?php echo $running ? 'running' : 'idle'; ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( StripePaymentHistoryStepHandler::ACTION ) ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: run status, 2: subscribers checked, 3: total subscribers, 4: payments recorded, 5: subscribers Stripe could not be read for. */
							__( '%1$s: %2$d of %3$d subscribers checked — %4$d payments added, %5$d failed.', 'paywallproject' ),
							$running ? __( 'Running', 'paywallproject' ) : __( 'Last run', 'paywallproject' ),
							(int) ( $state['processed'] ?? 0 ),
							(int) ( $state['total'] ?? 0 ),
							(int) ( $state['recorded'] ?? 0 ),
							(int) ( $state['failed'] ?? 0 )
						)
					);
					?>
				</p>
				<?php if ( $running ) : ?>
					<p class="description"><?php esc_html_e( 'It goes fastest with this page open. You can leave: it carries on in the background.', 'paywallproject' ); ?></p>
					<?php $this->render_stripe_payment_history_script(); ?>
				<?php endif; ?>
			<?php endif; ?>
			<form class="ppaccess-tool-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'ppaccess_stripe_payment_history' ); ?>
				<input type="hidden" name="action" value="ppaccess_stripe_payment_history">
				<button class="ppaccess-button" type="submit" <?php disabled( $running ); ?>><?php esc_html_e( 'Fetch past payments', 'paywallproject' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * While past payments are being fetched, run the batches from this page
	 * one after another and show progress.
	 *
	 * @return void
	 */
	private function render_stripe_payment_history_script(): void {
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		( function () {
			var line = document.querySelector( '[data-ppaccess-stripe-history="running"]' );
			if ( ! line ) { return; }
			var i18n = __PPACCESS_I18N__;
			var misses = 0;
			var last = -1;
			function fill( d ) {
				var v = [ d.running ? i18n.running : i18n.lastRun, d.processed, d.total, d.recorded, d.failed ];
				return i18n.line.replace( /%(\d)\$[sd]/g, function ( m, n ) { return String( v[ n - 1 ] ); } );
			}
			function step() {
				var body = new URLSearchParams();
				body.set( 'action', 'ppaccess_stripe_payment_history_step' );
				body.set( '_ajax_nonce', line.dataset.nonce );
				fetch( line.dataset.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( res ) {
						if ( ! res || ! res.success ) { throw new Error( 'failed' ); }
						misses = 0;
						line.textContent = fill( res.data );
						if ( res.data.running ) {
							// No progress means a background batch holds the lock: wait for it.
							var moved = res.data.processed !== last;
							last = res.data.processed;
							window.setTimeout( step, moved ? 250 : 5000 );
						} else {
							window.location.reload();
						}
					} )
					.catch( function () { if ( ++misses < 5 ) { window.setTimeout( step, 3000 ); } } );
			}
			step();
		} )();
		PPACCESS_JS,
			array(),
			array(
				'__PPACCESS_I18N__' => array(
					/* translators: 1: run status, 2: subscribers checked, 3: total subscribers, 4: payments recorded, 5: subscribers Stripe could not be read for. */
					'line'    => __( '%1$s: %2$d of %3$d subscribers checked — %4$d payments added, %5$d failed.', 'paywallproject' ),
					'running' => __( 'Running', 'paywallproject' ),
					'lastRun' => __( 'Last run', 'paywallproject' ),
				),
			)
		);
	}

	/**
	 * Whether the Stripe reconcile cards show here: the switch is on and
	 * Stripe is connected. Both cards ask Stripe, so neither is any use
	 * without a connection (#349).
	 *
	 * @return bool
	 */
	private function stripe_status_available(): bool {
		if ( ! $this->reconcile_enabled() ) {
			return false;
		}
		/** @var StripeGateway $stripe */
		$stripe = $this->container->get( StripeGateway::class );
		return $stripe->is_configured();
	}

	/**
	 * The "Canceled in Stripe" tool card.
	 *
	 * @return void
	 */
	private function render_stripe_status_card(): void {
		if ( ! $this->stripe_status_available() ) {
			return;
		}
		/** @var StripeGateway $stripe */
		$stripe = $this->container->get( StripeGateway::class );
		?>
		<section class="ppaccess-card ppaccess-tool-card ppaccess-tool-card--stripe-status" id="ppaccess-stripe-status-card">
			<div class="ppaccess-tool-card__heading">
				<span class="ppaccess-tool-card__icon dashicons dashicons-dismiss" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Reconcile with Stripe: canceled subscriptions', 'paywallproject' ); ?></h3>
			</div>
			<p class="description">
				<?php esc_html_e( 'Finds subscribers who are active here but whose Stripe subscription has ended — usually accounts imported from Leaky Paywall whose cancellation never reached this site. The scan only reads from Stripe and changes nothing.', 'paywallproject' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Subscribers with no Stripe IDs (manual, comped, gift and group-member access) and one-time or lifetime levels are never touched. Anyone with another live subscription on their Stripe customer is reported, not changed.', 'paywallproject' ); ?>
			</p>
			<p class="description">
				<?php
				printf(
					/* translators: %s: Stripe mode, "test" or "live". */
					esc_html__( 'Stripe mode: %s.', 'paywallproject' ),
					'<strong>' . esc_html( $stripe->mode() ) . '</strong>'
				);
				?>
			</p>
			<div class="ppaccess-tool-actions">
				<button class="ppaccess-button" id="ppaccess-stripe-status-scan" type="button"><?php esc_html_e( 'Scan (dry run)', 'paywallproject' ); ?></button>
			</div>
			<div id="ppaccess-stripe-status-progress" style="display:none;margin-top:12px;">
				<div style="background:#e5e7eb;border-radius:4px;height:20px;overflow:hidden;">
					<div id="ppaccess-stripe-status-bar" style="background:#1d2327;height:100%;width:0%;transition:width 0.3s;"></div>
				</div>
				<p id="ppaccess-stripe-status-progress-text" style="margin:6px 0 0;font-size:13px;" aria-live="polite"></p>
			</div>
		</section>
		<?php
	}

	/**
	 * The scan results table, the apply controls and recent runs.
	 *
	 * Rendered empty; the scan script fills it in.
	 *
	 * @return void
	 */
	private function render_stripe_status_results(): void {
		if ( ! $this->stripe_status_available() ) {
			return;
		}
		/** @var StripeStatusReconciler $reconciler */
		$reconciler = $this->container->get( StripeStatusReconciler::class );
		$runs       = $reconciler->runs();
		?>
		<section class="ppaccess-card ppaccess-stripe-status-report" id="ppaccess-stripe-status-report" style="display:none;">
			<h3><?php esc_html_e( 'Reconcile with Stripe — results', 'paywallproject' ); ?></h3>
			<p id="ppaccess-stripe-status-summary" class="description"></p>
			<div class="ppaccess-tool-actions" style="flex-wrap:wrap;align-items:center;gap:8px;">
				<label for="ppaccess-stripe-status-filter"><?php esc_html_e( 'Show', 'paywallproject' ); ?></label>
				<select id="ppaccess-stripe-status-filter">
					<option value="mismatch"><?php esc_html_e( 'Mismatches', 'paywallproject' ); ?></option>
					<option value="mismatch_canceled"><?php esc_html_e( 'Canceled or deleted in Stripe', 'paywallproject' ); ?></option>
					<option value="mismatch_no_active"><?php esc_html_e( 'No live subscription in Stripe', 'paywallproject' ); ?></option>
					<option value="different_subscription"><?php esc_html_e( 'Different subscription live', 'paywallproject' ); ?></option>
					<option value="error"><?php esc_html_e( 'Errors', 'paywallproject' ); ?></option>
					<option value="skip"><?php esc_html_e( 'Skipped', 'paywallproject' ); ?></option>
					<option value="ok"><?php esc_html_e( 'In sync', 'paywallproject' ); ?></option>
					<option value="all"><?php esc_html_e( 'Everything', 'paywallproject' ); ?></option>
				</select>
				<input type="search" id="ppaccess-stripe-status-search" placeholder="<?php esc_attr_e( 'Filter by email', 'paywallproject' ); ?>">
				<button class="ppaccess-button ppaccess-button--secondary" id="ppaccess-stripe-status-csv" type="button"><?php esc_html_e( 'Export CSV', 'paywallproject' ); ?></button>
				<button class="ppaccess-button ppaccess-button--danger" id="ppaccess-stripe-status-apply" type="button" disabled><?php esc_html_e( 'Mark canceled', 'paywallproject' ); ?></button>
			</div>
			<div id="ppaccess-stripe-status-confirm" class="notice notice-warning inline" style="display:none;padding:12px;margin:12px 0;" role="alertdialog" aria-labelledby="ppaccess-stripe-status-confirm-text">
				<p id="ppaccess-stripe-status-confirm-text" style="font-weight:600;"></p>
				<ul style="list-style:disc;margin-left:20px;">
					<li><?php esc_html_e( 'Each subscriber is re-checked with Stripe first; anyone live in Stripe now is left alone.', 'paywallproject' ); ?></li>
					<li><?php esc_html_e( 'Nothing is changed in Stripe.', 'paywallproject' ); ?></li>
					<li><?php esc_html_e( 'No emails are sent to subscribers or admins.', 'paywallproject' ); ?></li>
					<li><?php esc_html_e( 'Every change is recorded, and you can undo the run.', 'paywallproject' ); ?></li>
				</ul>
				<div class="ppaccess-tool-actions">
					<button class="ppaccess-button ppaccess-button--danger" id="ppaccess-stripe-status-confirm-yes" type="button"></button>
					<button class="ppaccess-button ppaccess-button--secondary" id="ppaccess-stripe-status-confirm-no" type="button"><?php esc_html_e( 'Back', 'paywallproject' ); ?></button>
				</div>
			</div>
			<p class="description">
				<?php esc_html_e( 'Mark canceled makes the same change this site makes when Stripe reports a deleted subscription, re-checking each subscriber with Stripe first. Where Stripe has an end date, the expiry moves to it. Nothing is changed in Stripe, and no emails are sent to subscribers or admins. Each change is recorded and the run can be undone below.', 'paywallproject' ); ?>
			</p>
			<div style="overflow-x:auto;">
				<table class="widefat striped" id="ppaccess-stripe-status-table">
					<thead>
						<tr>
							<td class="check-column"><input type="checkbox" id="ppaccess-stripe-status-all" aria-label="<?php esc_attr_e( 'Select all mismatches shown', 'paywallproject' ); ?>"></td>
							<th><?php esc_html_e( 'Reader', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Email', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Level', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Local status', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Expires', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Stripe status', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Canceled at', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Ended at', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Stripe', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Result', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Proposed action', 'paywallproject' ); ?></th>
						</tr>
					</thead>
					<tbody></tbody>
				</table>
			</div>
		</section>

		<section class="ppaccess-card ppaccess-stripe-status-runs" id="ppaccess-stripe-status-runs" <?php echo empty( $runs ) ? 'style="display:none;"' : ''; ?>>
			<h3><?php esc_html_e( 'Reconcile with Stripe — recent runs', 'paywallproject' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Undo puts each subscriber back to the status and expiry they had before the run, unless something else has changed them since.', 'paywallproject' ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Run', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Canceled', 'paywallproject' ); ?></th>
						<th><?php esc_html_e( 'Undone', 'paywallproject' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody id="ppaccess-stripe-status-runs-body">
					<?php foreach ( $runs as $run ) : ?>
						<tr data-run="<?php echo esc_attr( (string) ( $run['id'] ?? '' ) ); ?>">
							<td><code><?php echo esc_html( (string) ( $run['id'] ?? '' ) ); ?></code></td>
							<td><?php echo (int) ( $run['count'] ?? 0 ); ?></td>
							<td class="ppaccess-run-undone"><?php echo (int) ( $run['undone'] ?? 0 ); ?></td>
							<td>
								<?php if ( (int) ( $run['undone'] ?? 0 ) < (int) ( $run['count'] ?? 0 ) ) : ?>
									<button type="button" class="ppaccess-button ppaccess-button--secondary ppaccess-stripe-status-undo" data-run="<?php echo esc_attr( (string) ( $run['id'] ?? '' ) ); ?>"><?php esc_html_e( 'Undo run', 'paywallproject' ); ?></button>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</section>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		( function() {
			var nonce   = __PPACCESS_NONCE__;
			var ajaxUrl = __PPACCESS_ADMIN_URL__;
			var userUrl = __PPACCESS_USER_URL__;
			var t       = __PPACCESS_I18N__;
			var rows    = [];
			var byId    = {};
			var $ = function( id ) { return document.getElementById( id ); };

			function post( action, fields, attempt ) {
				attempt = attempt || 1;
				var body = new URLSearchParams();
				body.append( 'action', action );
				body.append( '_ajax_nonce', nonce );
				Object.keys( fields ).forEach( function( k ) {
					[].concat( fields[ k ] ).forEach( function( v ) { body.append( Array.isArray( fields[ k ] ) ? k + '[]' : k, v ); } );
				} );
				return fetch( ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
					.then( function( r ) { return r.json(); } )
					.then( function( data ) {
						if ( ! data || ! data.success ) {
							throw new Error( ( data && data.data && data.data.message ) || t.error );
						}
						return data.data;
					} )
					.catch( function( e ) {
						if ( attempt < 3 && ! ( e && e.message && e.message !== 'Failed to fetch' && e.message.indexOf( 'JSON' ) === -1 ) ) {
							return new Promise( function( res ) { setTimeout( res, 1500 * attempt ); } )
								.then( function() { return post( action, fields, attempt + 1 ); } );
						}
						throw e;
					} );
			}

			function date( ts ) {
				ts = parseInt( ts, 10 );
				return ts > 0 ? new Date( ts * 1000 ).toISOString().slice( 0, 10 ) : '';
			}

			function progress( pct, text ) {
				$( 'ppaccess-stripe-status-progress' ).style.display = 'block';
				$( 'ppaccess-stripe-status-bar' ).style.width = Math.min( 100, pct ) + '%';
				$( 'ppaccess-stripe-status-progress-text' ).textContent = text;
			}

			function isMismatch( r ) {
				return 'mismatch_canceled' === r['class'] || 'mismatch_no_active' === r['class'];
			}

			function proposed( r ) {
				if ( r.outcome ) { return t.outcomes[ r.outcome ] || r.outcome; }
				if ( ! isMismatch( r ) ) { return '—'; }
				return null === r.proposed_expires || undefined === r.proposed_expires
					? t.markCanceled
					: t.markCanceledExpiry.replace( '%s', date( r.proposed_expires ) );
			}

			function visible() {
				var f = $( 'ppaccess-stripe-status-filter' ).value;
				var q = $( 'ppaccess-stripe-status-search' ).value.trim().toLowerCase();
				return rows.filter( function( r ) {
					if ( 'all' !== f && ( 'mismatch' === f ? ! isMismatch( r ) : r['class'] !== f ) ) { return false; }
					return '' === q || String( r.email ).toLowerCase().indexOf( q ) !== -1;
				} );
			}

			function cell( tr, text, html ) {
				var td = document.createElement( 'td' );
				if ( html ) { td.appendChild( html ); } else { td.textContent = text; }
				tr.appendChild( td );
			}

			function render() {
				var tbody = $( 'ppaccess-stripe-status-table' ).querySelector( 'tbody' );
				tbody.textContent = '';
				visible().forEach( function( r ) {
					var tr = document.createElement( 'tr' );
					tr.dataset.user = r.user_id;
					var th = document.createElement( 'th' );
					th.className = 'check-column';
					if ( isMismatch( r ) && ! r.outcome ) {
						var cb = document.createElement( 'input' );
						cb.type = 'checkbox';
						cb.className = 'ppaccess-stripe-status-pick';
						cb.value = r.user_id;
						cb.checked = !! r.picked;
						cb.addEventListener( 'change', function() { r.picked = cb.checked; sync(); } );
						th.appendChild( cb );
					}
					tr.appendChild( th );
					var a = document.createElement( 'a' );
					a.href = userUrl + r.user_id;
					a.textContent = '#' + r.user_id;
					cell( tr, '', a );
					cell( tr, r.email );
					cell( tr, r.level );
					cell( tr, r.local_status );
					cell( tr, date( r.local_expires ) || t.never );
					cell( tr, r.stripe_status );
					cell( tr, date( r.canceled_at ) );
					cell( tr, date( r.ended_at ) );
					if ( r.dashboard_url ) {
						var s = document.createElement( 'a' );
						s.href = r.dashboard_url;
						s.target = '_blank';
						s.rel = 'noopener';
						s.textContent = r.stripe_subscription || r.customer_id;
						cell( tr, '', s );
					} else {
						cell( tr, '' );
					}
					cell( tr, ( t.classes[ r['class'] ] || r['class'] ) + ( r.reason ? ' (' + r.reason + ')' : '' ) );
					cell( tr, proposed( r ) );
					tbody.appendChild( tr );
				} );
				sync();
			}

			function picked() {
				return rows.filter( function( r ) { return r.picked && isMismatch( r ) && ! r.outcome; } );
			}

			function sync() {
				var n = picked().length;
				var btn = $( 'ppaccess-stripe-status-apply' );
				btn.disabled = 0 === n;
				btn.textContent = n > 0 ? t.markCanceledN.replace( '%d', n ) : t.markCanceledBtn;
			}

			function summarize() {
				var counts = {};
				rows.forEach( function( r ) { counts[ r['class'] ] = ( counts[ r['class'] ] || 0 ) + 1; } );
				$( 'ppaccess-stripe-status-summary' ).textContent = t.summary
					.replace( '%1$d', rows.length )
					.replace( '%2$d', ( counts.mismatch_canceled || 0 ) + ( counts.mismatch_no_active || 0 ) )
					.replace( '%3$d', counts.different_subscription || 0 )
					.replace( '%4$d', counts.error || 0 )
					.replace( '%5$d', counts.skip || 0 )
					.replace( '%6$d', counts.ok || 0 );
			}

			function scan() {
				var btn = $( 'ppaccess-stripe-status-scan' );
				btn.disabled = true;
				rows = [];
				byId = {};
				var total = 0;
				progress( 0, t.starting );
				function next( after ) {
					post( 'ppaccess_stripe_status_scan', { after: after } ).then( function( d ) {
						if ( d.total ) { total = d.total; }
						d.rows.forEach( function( r ) { rows.push( r ); byId[ r.user_id ] = r; } );
						progress( total ? ( rows.length / total ) * 100 : 100, t.scanned.replace( '%1$d', rows.length ).replace( '%2$d', total ) );
						if ( d.done ) {
							progress( 100, t.scanDone );
							btn.disabled = false;
							$( 'ppaccess-stripe-status-report' ).style.display = 'block';
							summarize();
							render();
						} else {
							next( d.next_after );
						}
					} ).catch( function( e ) {
						progress( 0, e.message );
						btn.disabled = false;
					} );
				}
				next( 0 );
			}

			function apply() {
				var queue = picked().map( function( r ) { return r.user_id; } );
				if ( ! queue.length ) { return; }
				var btn = $( 'ppaccess-stripe-status-apply' );
				btn.disabled = true;
				$( 'ppaccess-stripe-status-confirm' ).style.display = 'none';
				var runId = '';
				var done = 0;
				var canceled = 0;
				function next() {
					if ( ! queue.length ) {
						progress( 100, t.applyDone.replace( '%1$d', canceled ).replace( '%2$d', done ) );
						addRun( runId, canceled );
						render();
						return;
					}
					var batch = queue.splice( 0, 20 );
					post( 'ppaccess_stripe_status_apply', { run_id: runId, user_ids: batch } ).then( function( d ) {
						runId = d.run_id;
						d.results.forEach( function( r ) {
							var row = byId[ r.user_id ];
							if ( row ) { Object.assign( row, r, { picked: false } ); }
							if ( 'canceled' === r.outcome ) { canceled++; }
							done++;
						} );
						if ( d.remaining && d.remaining.length ) { queue = d.remaining.concat( queue ); }
						progress( ( done / ( done + queue.length ) ) * 100, t.applying.replace( '%1$d', done ).replace( '%2$d', done + queue.length ) );
						next();
					} ).catch( function( e ) {
						progress( 0, e.message );
						addRun( runId, canceled );
						render();
					} );
				}
				next();
			}

			function addRun( runId, count ) {
				if ( ! runId || ! count ) { return; }
				var tbody = $( 'ppaccess-stripe-status-runs-body' );
				var tr = document.createElement( 'tr' );
				tr.dataset.run = runId;
				tr.innerHTML = '<td><code></code></td><td></td><td class="ppaccess-run-undone">0</td><td><button type="button" class="ppaccess-button ppaccess-button--secondary ppaccess-stripe-status-undo"></button></td>';
				tr.querySelector( 'code' ).textContent = runId;
				tr.children[1].textContent = count;
				var b = tr.querySelector( 'button' );
				b.dataset.run = runId;
				b.textContent = t.undo;
				tbody.insertBefore( tr, tbody.firstChild );
				$( 'ppaccess-stripe-status-runs' ).style.display = 'block';
			}

			function undo( btn ) {
				if ( ! window.confirm( t.confirmUndo ) ) { return; }
				var runId = btn.dataset.run;
				btn.disabled = true;
				var restored = 0;
				function next() {
					post( 'ppaccess_stripe_status_undo', { run_id: runId } ).then( function( d ) {
						d.results.forEach( function( r ) {
							if ( 'restored' === r.outcome ) { restored++; }
							var row = byId[ r.user_id ];
							if ( row ) { row.outcome = 'restored' === r.outcome ? 'restored' : r.outcome; }
						} );
						var cell = btn.closest( 'tr' ).querySelector( '.ppaccess-run-undone' );
						cell.textContent = parseInt( cell.textContent, 10 ) + d.results.length;
						if ( d.remaining > 0 && d.results.length ) { next(); return; }
						btn.textContent = t.undoDone.replace( '%d', restored );
						render();
					} ).catch( function( e ) {
						btn.disabled = false;
						btn.textContent = e.message;
					} );
				}
				next();
			}

			function csv() {
				var head = [ 'user_id', 'email', 'level', 'local_status', 'local_expires', 'stripe_status', 'stripe_subscription', 'customer_id', 'canceled_at', 'ended_at', 'class', 'reason', 'proposed_action', 'dashboard_url' ];
				var lines = [ head.join( ',' ) ];
				visible().forEach( function( r ) {
					var vals = [ r.user_id, r.email, r.level, r.local_status, date( r.local_expires ), r.stripe_status, r.stripe_subscription, r.customer_id, date( r.canceled_at ), date( r.ended_at ), r['class'], r.reason, proposed( r ), r.dashboard_url ];
					lines.push( vals.map( function( v ) {
						v = String( null === v || undefined === v ? '' : v );
						if ( /^[=+\-@\t\r]/.test( v ) ) { v = "'" + v; }
						return '"' + v.replace( /"/g, '""' ) + '"';
					} ).join( ',' ) );
				} );
				var a = document.createElement( 'a' );
				a.href = URL.createObjectURL( new Blob( [ lines.join( '\n' ) ], { type: 'text/csv' } ) );
				a.download = 'ppaccess-stripe-status-' + new Date().toISOString().slice( 0, 10 ) + '.csv';
				document.body.appendChild( a );
				a.click();
				a.remove();
			}

			$( 'ppaccess-stripe-status-scan' ).addEventListener( 'click', scan );
			$( 'ppaccess-stripe-status-apply' ).addEventListener( 'click', function() {
				var n = picked().length;
				if ( ! n ) { return; }
				$( 'ppaccess-stripe-status-confirm-text' ).textContent = t.confirm.replace( '%d', n );
				$( 'ppaccess-stripe-status-confirm-yes' ).textContent = t.markCanceledYes.replace( '%d', n );
				$( 'ppaccess-stripe-status-confirm' ).style.display = 'block';
				$( 'ppaccess-stripe-status-confirm-yes' ).focus();
			} );
			$( 'ppaccess-stripe-status-confirm-yes' ).addEventListener( 'click', apply );
			$( 'ppaccess-stripe-status-confirm-no' ).addEventListener( 'click', function() {
				$( 'ppaccess-stripe-status-confirm' ).style.display = 'none';
			} );
			$( 'ppaccess-stripe-status-csv' ).addEventListener( 'click', csv );
			$( 'ppaccess-stripe-status-filter' ).addEventListener( 'change', render );
			$( 'ppaccess-stripe-status-search' ).addEventListener( 'input', render );
			$( 'ppaccess-stripe-status-all' ).addEventListener( 'change', function( e ) {
				visible().forEach( function( r ) { if ( isMismatch( r ) && ! r.outcome ) { r.picked = e.target.checked; } } );
				render();
			} );
			document.addEventListener( 'click', function( e ) {
				var b = e.target.closest && e.target.closest( '.ppaccess-stripe-status-undo' );
				if ( b ) { undo( b ); }
			} );
		} )();
		PPACCESS_JS,
			array(),
			array(
				'__PPACCESS_NONCE__'     => wp_create_nonce( StripeStatusBatchHandler::NONCE ),
				'__PPACCESS_ADMIN_URL__' => admin_url( 'admin-ajax.php' ),
				'__PPACCESS_USER_URL__'  => admin_url( 'admin.php?page=ppaccess-subscriber-detail&user=' ),
				'__PPACCESS_I18N__'      => array(
					'starting'           => __( 'Starting…', 'paywallproject' ),
					'error'              => __( 'Error — check the event log.', 'paywallproject' ),
					/* translators: 1: subscribers scanned, 2: total. */
					'scanned'            => __( 'Checked %1$d of %2$d subscribers with Stripe…', 'paywallproject' ),
					'scanDone'           => __( 'Scan complete. Nothing has been changed.', 'paywallproject' ),
					/* translators: 1: total, 2: mismatches, 3: different subscription, 4: errors, 5: skipped, 6: in sync. */
					'summary'            => __( '%1$d subscribers checked: %2$d mismatches, %3$d with a different subscription live, %4$d errors, %5$d skipped, %6$d in sync.', 'paywallproject' ),
					'never'              => __( 'Never', 'paywallproject' ),
					'markCanceled'       => __( 'Mark canceled; keep expiry', 'paywallproject' ),
					/* translators: %s: date. */
					'markCanceledExpiry' => __( 'Mark canceled; expiry → %s', 'paywallproject' ),
					'markCanceledBtn'    => __( 'Mark canceled', 'paywallproject' ),
					/* translators: %d: number of subscribers. */
					'markCanceledN'      => __( 'Mark %d canceled', 'paywallproject' ),
					/* translators: %d: number of subscribers. */
					'confirm'            => __( 'Mark %d subscribers canceled on this site?', 'paywallproject' ),
					/* translators: %d: number of subscribers. */
					'markCanceledYes'    => __( 'Yes, mark %d canceled', 'paywallproject' ),
					/* translators: 1: done, 2: total. */
					'applying'           => __( 'Applied %1$d of %2$d…', 'paywallproject' ),
					/* translators: 1: canceled, 2: processed. */
					'applyDone'          => __( 'Done: %1$d of %2$d marked canceled. The rest changed in Stripe since the scan; see Proposed action.', 'paywallproject' ),
					'undo'               => __( 'Undo run', 'paywallproject' ),
					'confirmUndo'        => __( 'Put every subscriber in this run back to the status and expiry they had before it? No emails are sent.', 'paywallproject' ),
					/* translators: %d: number restored. */
					'undoDone'           => __( 'Undone (%d restored)', 'paywallproject' ),
					'classes'            => array(
						'mismatch_canceled'      => __( 'Canceled in Stripe', 'paywallproject' ),
						'mismatch_no_active'     => __( 'No live subscription', 'paywallproject' ),
						'different_subscription' => __( 'Different subscription live', 'paywallproject' ),
						'ok'                     => __( 'In sync', 'paywallproject' ),
						'skip'                   => __( 'Skipped', 'paywallproject' ),
						'error'                  => __( 'Error', 'paywallproject' ),
					),
					'outcomes'           => array(
						'canceled'                       => __( 'Marked canceled', 'paywallproject' ),
						'restored'                       => __( 'Restored by undo', 'paywallproject' ),
						'skipped_changed_since'          => __( 'Not restored: changed since', 'paywallproject' ),
						'skipped_ok'                     => __( 'Not changed: live in Stripe now', 'paywallproject' ),
						'skipped_different_subscription' => __( 'Not changed: another subscription is live', 'paywallproject' ),
						'skipped_skip'                   => __( 'Not changed: out of scope now', 'paywallproject' ),
						'skipped_error'                  => __( 'Not changed: Stripe error', 'paywallproject' ),
						'skipped_already_canceled'       => __( 'Already canceled', 'paywallproject' ),
					),
				),
			)
		);
	}

	/**
	 * Saved export templates: run, edit, or add one. Shown inside the Export
	 * subscribers card.
	 *
	 * @return void
	 */
	private function render_export_templates(): void {
		$templates = ExportTemplates::all();
		$xlsx      = ExportFileWriter::xlsx_available();
		?>
		<div class="ppaccess-export-pane ppaccess-export-templates" data-ppaccess-export-templates>
			<h4><?php esc_html_e( 'Saved templates', 'paywallproject' ); ?></h4>
			<p class="description"><?php esc_html_e( 'A template keeps the filters, columns and file type, so the same export is one click every time. Pin a template to show it as a button on the Subscribers page.', 'paywallproject' ); ?></p>
			<ul class="ppaccess-export-templates__list">
				<?php foreach ( $templates as $tpl ) : ?>
					<?php $is_xlsx = 'xlsx' === $tpl['format'] && $xlsx; ?>
					<li class="ppaccess-export-templates__item" data-template-id="<?php echo esc_attr( (string) $tpl['id'] ); ?>">
						<div class="ppaccess-export-templates__info">
							<strong><?php echo esc_html( (string) $tpl['name'] ); ?></strong>
							<?php if ( ! empty( $tpl['pinned'] ) ) : ?>
								<span class="ppaccess-status-badge ppaccess-export-templates__badge"><?php esc_html_e( 'On Subscribers page', 'paywallproject' ); ?></span>
							<?php endif; ?>
							<div class="description">
								<?php
								echo esc_html(
									( $is_xlsx ? __( 'Excel', 'paywallproject' ) : __( 'CSV', 'paywallproject' ) )
									. ' · '
									. implode( ', ', array_map( static fn( array $c ): string => (string) $c['label'], (array) $tpl['columns'] ) )
								);
								?>
							</div>
							<?php if ( ExportTemplates::is_emailed( $tpl ) ) : ?>
								<div class="description ppaccess-export-templates__schedule" data-ppaccess-email-schedule><?php echo esc_html( sprintf( /* translators: 1: weekday, 2: email addresses. */ __( 'Emailed every %1$s to %2$s', 'paywallproject' ), ExportTemplates::weekday_labels()[ (int) $tpl['email_weekday'] ], implode( ', ', (array) $tpl['email_recipients'] ) ) ); ?></div>
							<?php endif; ?>
						</div>
						<div class="ppaccess-export-templates__actions">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'ppaccess_run_export_template' ); ?>
								<input type="hidden" name="action" value="ppaccess_run_export_template">
								<input type="hidden" name="template" value="<?php echo esc_attr( (string) $tpl['id'] ); ?>">
								<button class="ppaccess-button" type="submit" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: template name. */ __( 'Download %s', 'paywallproject' ), (string) $tpl['name'] ) ); ?>"><?php esc_html_e( 'Download', 'paywallproject' ); ?></button>
							</form>
							<?php if ( array() !== (array) $tpl['email_recipients'] ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<?php wp_nonce_field( 'ppaccess_send_export_template' ); ?>
									<input type="hidden" name="action" value="ppaccess_send_export_template">
									<input type="hidden" name="template" value="<?php echo esc_attr( (string) $tpl['id'] ); ?>">
									<button class="ppaccess-button ppaccess-button--secondary" type="submit" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: template name. */ __( 'Email %s now', 'paywallproject' ), (string) $tpl['name'] ) ); ?>"><?php esc_html_e( 'Email now', 'paywallproject' ); ?></button>
								</form>
							<?php endif; ?>
							<a class="ppaccess-button ppaccess-button--secondary" href="<?php echo esc_url( $this->export_template_url( (string) $tpl['id'] ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: template name. */ __( 'Edit %s', 'paywallproject' ), (string) $tpl['name'] ) ); ?>"><?php esc_html_e( 'Edit', 'paywallproject' ); ?></a>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>
			<a class="ppaccess-button ppaccess-button--secondary" href="<?php echo esc_url( $this->export_template_url( 'new' ) ); ?>"><?php esc_html_e( 'New template', 'paywallproject' ); ?></a>
		</div>
		<?php
	}

	/**
	 * URL of the template editor.
	 *
	 * @param string $id Template id, or 'new'.
	 * @return string
	 */
	private function export_template_url( string $id ): string {
		return add_query_arg(
			array(
				'page'            => $this->slug,
				'export_template' => $id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Export template editor.
	 *
	 * @param string $id Template id, or 'new'.
	 * @return void
	 */
	private function render_export_template_editor( string $id ): void {
		$found  = 'new' === $id ? null : ExportTemplates::find( $id );
		$is_new = null === $found;
		$tpl    = $found ?? ExportTemplates::normalize( array() );
		/** @var LevelRepository $repo */
		$repo    = $this->container->get( LevelRepository::class );
		$columns = ExportTemplates::columns();
		$sample  = 1767225600; // 2026-01-01.
		$back    = admin_url( 'admin.php?page=' . $this->slug ) . '#ppaccess-export-subscribers';
		?>
		<p><a href="<?php echo esc_url( $back ); ?>">&larr; <?php esc_html_e( 'Back to Tools', 'paywallproject' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card ppaccess-export-editor" data-ppaccess-template-editor>
			<input type="hidden" name="action" value="ppaccess_save_export_template">
			<input type="hidden" name="id" value="<?php echo esc_attr( $is_new ? '' : (string) $tpl['id'] ); ?>">
			<?php wp_nonce_field( 'ppaccess_save_export_template' ); ?>
			<h2><?php echo esc_html( $is_new ? __( 'New export template', 'paywallproject' ) : sprintf( /* translators: %s: template name. */ __( 'Edit export template: %s', 'paywallproject' ), (string) $tpl['name'] ) ); ?></h2>

			<div class="ppaccess-form-row">
				<label for="ppaccess_et_name"><?php esc_html_e( 'Template name', 'paywallproject' ); ?></label>
				<div>
					<input id="ppaccess_et_name" name="name" type="text" class="regular-text" required value="<?php echo esc_attr( $is_new ? '' : (string) $tpl['name'] ); ?>">
					<p class="description"><?php esc_html_e( 'Also the label of the quick button and the start of the file name.', 'paywallproject' ); ?></p>
				</div>
			</div>

			<h3><?php esc_html_e( 'Who is included', 'paywallproject' ); ?></h3>
			<div class="ppaccess-form-row" role="group" aria-labelledby="ppaccess_et_levels_label">
				<span id="ppaccess_et_levels_label" class="ppaccess-export-editor__label"><?php esc_html_e( 'Levels', 'paywallproject' ); ?></span>
				<div>
					<?php foreach ( $repo->all() as $level ) : ?>
						<?php if ( $level instanceof Level ) : ?>
							<label class="ppaccess-export-editor__check">
								<input type="checkbox" name="levels[]" value="<?php echo esc_attr( (string) $level->id ); ?>" <?php checked( in_array( $level->id, (array) $tpl['levels'], true ) ); ?>>
								<?php echo esc_html( $level->name ); ?>
							</label>
						<?php endif; ?>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Leave every level unticked to include all levels.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row" role="group" aria-labelledby="ppaccess_et_statuses_label">
				<span id="ppaccess_et_statuses_label" class="ppaccess-export-editor__label"><?php esc_html_e( 'Statuses', 'paywallproject' ); ?></span>
				<div>
					<?php foreach ( ExportTemplates::status_labels() as $key => $label ) : ?>
						<label class="ppaccess-export-editor__check">
							<input type="checkbox" name="statuses[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $tpl['statuses'], true ) ); ?>>
							<?php echo esc_html( $label ); ?>
						</label>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'With none ticked, the export uses active, trialing and pending cancel.', 'paywallproject' ); ?></p>
				</div>
			</div>

			<h3><?php esc_html_e( 'Columns', 'paywallproject' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Use the arrows to change the column order, and rename any column heading.', 'paywallproject' ); ?></p>
			<table class="widefat ppaccess-export-editor__columns" data-ppaccess-columns>
				<thead><tr><th scope="col"><?php esc_html_e( 'Field', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Heading', 'paywallproject' ); ?></th><th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Order', 'paywallproject' ); ?></span></th></tr></thead>
				<tbody>
					<?php foreach ( (array) $tpl['columns'] as $col ) : ?>
						<tr>
							<td>
								<select name="column_key[]" data-key="<?php echo esc_attr( (string) $col['key'] ); ?>" aria-label="<?php esc_attr_e( 'Field', 'paywallproject' ); ?>">
									<?php foreach ( $columns as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $col['key'], $key ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td><input type="text" name="column_label[]" value="<?php echo esc_attr( (string) $col['label'] ); ?>" aria-label="<?php esc_attr_e( 'Heading', 'paywallproject' ); ?>"></td>
							<td class="ppaccess-export-editor__order">
								<button type="button" class="button button-small" data-move="-1" aria-label="<?php esc_attr_e( 'Move up', 'paywallproject' ); ?>">↑</button>
								<button type="button" class="button button-small" data-move="1" aria-label="<?php esc_attr_e( 'Move down', 'paywallproject' ); ?>">↓</button>
								<button type="button" class="button button-small button-link-delete" data-remove aria-label="<?php esc_attr_e( 'Remove column', 'paywallproject' ); ?>">×</button>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<button type="button" class="button" data-add-column><?php esc_html_e( 'Add column', 'paywallproject' ); ?></button>

			<h3><?php esc_html_e( 'File', 'paywallproject' ); ?></h3>
			<div class="ppaccess-form-row">
				<label for="ppaccess_et_format"><?php esc_html_e( 'File type', 'paywallproject' ); ?></label>
				<div>
					<select id="ppaccess_et_format" name="format">
						<option value="csv" <?php selected( $tpl['format'], 'csv' ); ?>><?php esc_html_e( 'CSV', 'paywallproject' ); ?></option>
						<?php if ( ExportFileWriter::xlsx_available() ) : ?>
							<option value="xlsx" <?php selected( $tpl['format'], 'xlsx' ); ?>><?php esc_html_e( 'Excel (.xlsx), with a count per level on a second sheet', 'paywallproject' ); ?></option>
						<?php endif; ?>
					</select>
					<?php if ( ExportFileWriter::xlsx_available() ) : ?>
						<p class="description"><?php esc_html_e( 'Excel and Numbers drop the leading zero from ZIP codes like 01450 when they open a CSV. The CSV file itself keeps it, so mailing software reads it correctly. If people will open the file in a spreadsheet, choose Excel.', 'paywallproject' ); ?></p>
					<?php endif; ?>
					<label class="ppaccess-export-editor__line"><input type="checkbox" name="bom" value="1" <?php checked( $tpl['bom'] ); ?>> <?php esc_html_e( 'Add a byte order mark to the CSV so Excel reads accents correctly', 'paywallproject' ); ?></label>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="ppaccess_et_sort"><?php esc_html_e( 'Sort rows by', 'paywallproject' ); ?></label>
				<div>
					<select id="ppaccess_et_sort" name="sort">
						<option value="zip" <?php selected( $tpl['sort'], 'zip' ); ?>><?php esc_html_e( 'ZIP, then last name', 'paywallproject' ); ?></option>
						<option value="name" <?php selected( $tpl['sort'], 'name' ); ?>><?php esc_html_e( 'Last name', 'paywallproject' ); ?></option>
						<option value="account" <?php selected( $tpl['sort'], 'account' ); ?>><?php esc_html_e( 'Account number', 'paywallproject' ); ?></option>
						<option value="last_payment" <?php selected( $tpl['sort'], 'last_payment' ); ?>><?php esc_html_e( 'Last payment, newest first', 'paywallproject' ); ?></option>
					</select>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="ppaccess_et_date"><?php esc_html_e( 'Date format', 'paywallproject' ); ?></label>
				<div>
					<select id="ppaccess_et_date" name="date_format">
						<?php foreach ( ExportTemplates::DATE_FORMS as $form ) : ?>
							<option value="<?php echo esc_attr( $form ); ?>" <?php selected( $tpl['date_format'], $form ); ?>><?php echo esc_html( wp_date( $form, $sample ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Dates use the site timezone. "Expires" is blank for subscriptions that never expire.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="ppaccess_et_address"><?php esc_html_e( 'Address', 'paywallproject' ); ?></label>
				<div>
					<select id="ppaccess_et_address" name="address_source">
						<option value="shipping_billing" <?php selected( $tpl['address_source'], 'shipping_billing' ); ?>><?php esc_html_e( 'Shipping address, or billing when there is none', 'paywallproject' ); ?></option>
						<option value="shipping" <?php selected( $tpl['address_source'], 'shipping' ); ?>><?php esc_html_e( 'Shipping address only', 'paywallproject' ); ?></option>
					</select>
					<label class="ppaccess-export-editor__line"><input type="checkbox" name="require_address" value="1" <?php checked( $tpl['require_address'] ); ?>> <?php esc_html_e( 'Only subscribers with a mailing address', 'paywallproject' ); ?></label>
					<p class="description"><?php esc_html_e( 'Leaves out digital-only and free accounts that have no street address and ZIP or city.', 'paywallproject' ); ?></p>
					<label class="ppaccess-export-editor__line"><input type="checkbox" name="name_fallback" value="1" <?php checked( $tpl['name_fallback'] ); ?>> <?php esc_html_e( 'When the account has no first or last name, use the shipping name, billing name or display name', 'paywallproject' ); ?></label>
					<label class="ppaccess-export-editor__line"><input type="checkbox" name="zip_plus4" value="1" <?php checked( $tpl['zip_plus4'] ); ?>> <?php esc_html_e( 'Keep ZIP codes as stored, with ZIP+4', 'paywallproject' ); ?></label>
				</div>
			</div>

			<h3><?php esc_html_e( 'Subscribers page', 'paywallproject' ); ?></h3>
			<div class="ppaccess-form-row">
				<span class="ppaccess-export-editor__label"><?php esc_html_e( 'Quick button', 'paywallproject' ); ?></span>
				<div>
					<label><input id="ppaccess_et_pinned" type="checkbox" name="pinned" value="1" <?php checked( $tpl['pinned'] ); ?>> <?php esc_html_e( 'Show a button for this template on the Subscribers page', 'paywallproject' ); ?></label>
					<p class="description"><?php esc_html_e( 'The button carries the template name and downloads this export in one click.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row" data-ppaccess-button-style <?php echo empty( $tpl['pinned'] ) ? 'hidden' : ''; ?>>
				<label for="ppaccess_et_button_style"><?php esc_html_e( 'Button style', 'paywallproject' ); ?></label>
				<div>
					<select id="ppaccess_et_button_style" name="button_style">
						<?php foreach ( ExportTemplates::button_style_labels() as $style => $style_label ) : ?>
							<option value="<?php echo esc_attr( $style ); ?>" <?php selected( $tpl['button_style'], $style ); ?>><?php echo esc_html( $style_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Red makes the button stand out. Your own CSS can still restyle it.', 'paywallproject' ); ?></p>
				</div>
			</div>

			<h3><?php esc_html_e( 'Weekly email', 'paywallproject' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Email this export every week to people who don\'t log in to WordPress, such as a delivery coordinator. They get the same file as the Download button, attached to the email.', 'paywallproject' ); ?></p>
			<div class="ppaccess-form-row">
				<label for="ppaccess_et_email_recipients"><?php esc_html_e( 'Send to', 'paywallproject' ); ?></label>
				<div>
					<input id="ppaccess_et_email_recipients" name="email_recipients" type="text" class="regular-text" autocomplete="off" value="<?php echo esc_attr( implode( ', ', (array) $tpl['email_recipients'] ) ); ?>">
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: most email addresses allowed. */
								__( 'Up to %d email addresses, separated by commas. The file can hold home addresses, so only add people who need it.', 'paywallproject' ),
								ExportTemplates::MAX_RECIPIENTS
							)
						);
						?>
					</p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="ppaccess_et_email_weekday"><?php esc_html_e( 'Send every', 'paywallproject' ); ?></label>
				<div>
					<select id="ppaccess_et_email_weekday" name="email_weekday">
						<option value="<?php echo esc_attr( (string) ExportTemplates::NO_EMAIL ); ?>" <?php selected( (int) $tpl['email_weekday'], ExportTemplates::NO_EMAIL ); ?>><?php esc_html_e( 'Don\'t send', 'paywallproject' ); ?></option>
						<?php foreach ( ExportTemplates::weekday_labels() as $day => $day_label ) : ?>
							<option value="<?php echo esc_attr( (string) $day ); ?>" <?php selected( (int) $tpl['email_weekday'], $day ); ?>><?php echo esc_html( $day_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'The email goes out early that morning, site time. Use Email now on the Tools page to send one right away.', 'paywallproject' ); ?></p>
				</div>
			</div>

			<div class="ppaccess-export-editor__submit">
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save template', 'paywallproject' ); ?></button>
				<a class="ppaccess-button ppaccess-button--secondary" href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'paywallproject' ); ?></a>
			</div>
		</form>
		<?php if ( ! $is_new ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-export-editor__delete">
				<input type="hidden" name="action" value="ppaccess_delete_export_template">
				<input type="hidden" name="id" value="<?php echo esc_attr( (string) $tpl['id'] ); ?>">
				<?php wp_nonce_field( 'ppaccess_delete_export_template' ); ?>
				<?php $delete_label = empty( $tpl['builtin'] ) ? __( 'Delete template', 'paywallproject' ) : __( 'Reset to defaults', 'paywallproject' ); ?>
				<button class="button button-link-delete" type="submit" onclick="return confirm(this.dataset.confirm)" data-confirm="<?php echo esc_attr( empty( $tpl['builtin'] ) ? __( 'Delete this template?', 'paywallproject' ) : __( 'Reset this template to its defaults?', 'paywallproject' ) ); ?>"><?php echo esc_html( $delete_label ); ?></button>
			</form>
		<?php endif; ?>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
			(function () {
				var pinned = document.getElementById('ppaccess_et_pinned');
				var style = document.querySelector('[data-ppaccess-button-style]');
				if (pinned && style) {
					pinned.addEventListener('change', function () { style.hidden = !pinned.checked; });
				}
			})();
			(function () {
				var table = document.querySelector('[data-ppaccess-columns] tbody');
				if (!table) { return; }
				table.addEventListener('click', function (e) {
					var btn = e.target.closest('button');
					if (!btn) { return; }
					var row = btn.closest('tr');
					if (btn.hasAttribute('data-remove')) {
						if (table.rows.length > 1) { row.remove(); }
						return;
					}
					var move = parseInt(btn.getAttribute('data-move'), 10);
					if (move < 0 && row.previousElementSibling) { table.insertBefore(row, row.previousElementSibling); }
					if (move > 0 && row.nextElementSibling) { table.insertBefore(row.nextElementSibling, row); }
					btn.focus();
				});
				// A heading still at its field's default follows the field (#347);
				// one the admin typed is kept.
				table.addEventListener('change', function (e) {
					var select = e.target;
					if (!select.matches('select[name="column_key[]"]')) { return; }
					var input = select.closest('tr').querySelector('input[name="column_label[]"]');
					var prev = select.querySelector('option[value="' + select.getAttribute('data-key') + '"]');
					if (input && ('' === input.value.trim() || (prev && input.value.trim() === prev.textContent.trim()))) {
						input.value = select.options[select.selectedIndex].textContent.trim();
					}
					select.setAttribute('data-key', select.value);
				});
				document.querySelector('[data-add-column]').addEventListener('click', function () {
					var last = table.rows[table.rows.length - 1];
					var copy = last.cloneNode(true);
					copy.querySelector('input').value = '';
					table.appendChild(copy);
					copy.querySelector('select').focus();
				});
			})();
			PPACCESS_JS
		);
	}

	/**
	 * Returns the current event log view mode from the request.
	 *
	 * @return string
	 */
	private function event_view(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$view = isset( $_GET['event_view'] ) ? sanitize_key( wp_unslash( (string) $_GET['event_view'] ) ) : 'important';
		// phpcs:enable

		return in_array( $view, array( 'important', 'all', 'debug' ), true ) ? $view : 'important';
	}

	/**
	 * Returns event log rows for the given view mode.
	 *
	 * @param string $view Event view mode ('important', 'all', 'debug').
	 * @return array<int,array<string,mixed>>
	 */
	private function event_rows( string $view ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event log table name is plugin-owned; values use prepare or static severity lists.

		$table = $wpdb->prefix . 'ppaccess_event_log';
		if ( 'all' === $view ) {
			return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC LIMIT 100', $table ), ARRAY_A );
		}

		if ( 'debug' === $view ) {
			return (array) $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE level = %s ORDER BY created_at DESC LIMIT 100', $table, 'debug' ),
				ARRAY_A
			);
		}

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE level IN (%s, %s, %s) ORDER BY created_at DESC LIMIT 100', $table, 'warning', 'error', 'critical' ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Returns the empty state message for an event log view.
	 *
	 * @param string $view Event view mode.
	 * @return string
	 */
	private function empty_event_message( string $view ): string {
		if ( 'important' === $view ) {
			return __( 'No warning or error events logged.', 'paywallproject' );
		}

		if ( 'debug' === $view ) {
			return __( 'No debug events logged.', 'paywallproject' );
		}

		return __( 'No events logged.', 'paywallproject' );
	}

	/**
	 * Renders the event source link for a log row.
	 *
	 * @param array<string,mixed> $row Event log row.
	 * @return string
	 */
	private function render_event_source( array $row ): string {
		$type    = (string) ( $row['type'] ?? '' );
		$payload = $this->decode_payload( (string) ( $row['payload'] ?? '' ) );

		if ( 'email.send' === $type ) {
			$template = sanitize_key( (string) ( $payload['template'] ?? '' ) );
			$output   = esc_html__( 'Email delivery log', 'paywallproject' );
			if ( '' !== $template ) {
				$url     = add_query_arg(
					array(
						'page'     => 'ppaccess-emails',
						'template' => $template,
					),
					admin_url( 'admin.php' )
				);
				$output .= '<br><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open template', 'paywallproject' ) . '</a>';
			}
			return $output;
		}

		if ( str_starts_with( $type, 'stripe.webhook' ) || str_contains( $type, 'payment' ) ) {
			$url = add_query_arg(
				array(
					'page' => 'ppaccess-settings',
					'tab'  => 'stripe',
				),
				admin_url( 'admin.php' )
			);
			return '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Stripe settings', 'paywallproject' ) . '</a>';
		}

		return '&mdash;';
	}

	/**
	 * Renders a log level badge.
	 *
	 * @param string $level Log level string.
	 * @return string
	 */
	private function render_level_badge( string $level ): string {
		$class = sanitize_html_class( strtolower( $level ) );
		return '<span class="ppaccess-event-level ppaccess-event-level--' . esc_attr( $class ) . '">' . esc_html( $level ) . '</span>';
	}

	/**
	 * Decodes a JSON payload string into an array.
	 *
	 * @param string $payload JSON payload.
	 * @return array<string,mixed>
	 */
	private function decode_payload( string $payload ): array {
		$decoded = json_decode( $payload, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Formats a JSON payload string for display.
	 *
	 * @param string $payload JSON payload.
	 * @return string
	 */
	private function format_payload( string $payload ): string {
		$decoded = $this->decode_payload( $payload );
		if ( ! empty( $decoded ) ) {
			$encoded = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES );
			if ( is_string( $encoded ) ) {
				$payload = $encoded;
			}
		}

		return wp_trim_words( $payload, 40 );
	}

	/**
	 * While a Newsletter Glue sync runs, run its batches from this page one
	 * after another (WP-Cron alone waits for site visits) and show progress.
	 *
	 * @return void
	 */
	private function render_newsletter_glue_sync_script(): void {
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		( function () {
			var line = document.querySelector( '[data-ppaccess-ng-sync="running"]' );
			if ( ! line ) { return; }
			var i18n = __PPACCESS_I18N__;
			var misses = 0;
			var last = -1;
			function fill( d ) {
				var v = [ d.running ? i18n.running : i18n.lastRun, d.processed, d.total, d.added, d.updated, d.skipped, d.failed ];
				return i18n.line.replace( /%(\d)\$[sd]/g, function ( m, n ) { return String( v[ n - 1 ] ); } );
			}
			function step() {
				var body = new URLSearchParams();
				body.set( 'action', 'ppaccess_newsletter_glue_backfill_step' );
				body.set( '_ajax_nonce', line.dataset.nonce );
				fetch( line.dataset.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( res ) {
						if ( ! res || ! res.success ) { throw new Error( 'failed' ); }
						misses = 0;
						line.textContent = fill( res.data );
						if ( res.data.running ) {
							// No progress means a background batch holds the lock: wait for it, don't keep asking.
							var moved = res.data.processed !== last;
							last = res.data.processed;
							window.setTimeout( step, moved ? 250 : 5000 );
						} else {
							window.location.reload();
						}
					} )
					// A hiccup: try again shortly. After a few, the background batches finish it.
					.catch( function () { if ( ++misses < 5 ) { window.setTimeout( step, 3000 ); } } );
			}
			step();
		} )();
		PPACCESS_JS,
			array(),
			array(
				'__PPACCESS_I18N__' => array(
					/* translators: 1: run status, 2: people processed, 3: total people, 4: added, 5: updated, 6: skipped, 7: failed. */
					'line'    => __( '%1$s: %2$d of %3$d processed — %4$d added, %5$d updated, %6$d skipped, %7$d failed.', 'paywallproject' ),
					'running' => __( 'Running', 'paywallproject' ),
					'lastRun' => __( 'Last run', 'paywallproject' ),
				),
			)
		);
	}

	/**
	 * Render the "Sync to Newsletter Glue" card, with the progress of the
	 * current or last run.
	 *
	 * @return void
	 */
	private function render_newsletter_glue_card(): void {
		/** @var NewsletterGlueBackfill $backfill */
		$backfill = $this->container->get( NewsletterGlueBackfill::class );
		$state    = $backfill->state();
		$running  = 'running' === ( $state['status'] ?? '' );
		?>
		<section class="ppaccess-card ppaccess-tool-card">
			<div class="ppaccess-tool-card__heading">
				<span class="ppaccess-tool-card__icon dashicons dashicons-email-alt" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Sync to Newsletter Glue', 'paywallproject' ); ?></h3>
			</div>
			<p class="description">
				<?php esc_html_e( 'Adds the subscribers you already have to your Newsletter Glue list and fills in their subscription details. New changes sync on their own; run this once after turning the sync on, or again if the list gets out of step. People who were removed from the list in Newsletter Glue are not added back, and nobody is unsubscribed or resubscribed.', 'paywallproject' ); ?>
			</p>
			<?php if ( array() !== $state ) : ?>
				<p class="description" data-ppaccess-ng-sync="<?php echo $running ? 'running' : 'idle'; ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( NewsletterGlueBackfillStepHandler::ACTION ) ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: run status, 2: people processed, 3: total people, 4: added, 5: updated, 6: skipped, 7: failed. */
							__( '%1$s: %2$d of %3$d processed — %4$d added, %5$d updated, %6$d skipped, %7$d failed.', 'paywallproject' ),
							$running ? __( 'Running', 'paywallproject' ) : __( 'Last run', 'paywallproject' ),
							(int) ( $state['processed'] ?? 0 ),
							(int) ( $state['total'] ?? 0 ),
							(int) ( $state['added'] ?? 0 ),
							(int) ( $state['updated'] ?? 0 ),
							(int) ( $state['skipped'] ?? 0 ),
							(int) ( $state['failed'] ?? 0 )
						)
					);
					?>
				</p>
				<?php if ( $running ) : ?>
					<p class="description"><?php esc_html_e( 'It goes fastest with this page open. You can leave: it carries on in the background.', 'paywallproject' ); ?></p>
					<?php $this->render_newsletter_glue_sync_script(); ?>
				<?php endif; ?>
			<?php endif; ?>
			<form class="ppaccess-tool-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'ppaccess_newsletter_glue_backfill' ); ?>
				<input type="hidden" name="action" value="ppaccess_newsletter_glue_backfill">
				<button class="ppaccess-button" type="submit" <?php disabled( $running ); ?>><?php esc_html_e( 'Sync all subscribers', 'paywallproject' ); ?></button>
			</form>
		</section>
		<?php
	}
	/**
	 * Render the "Sync to Mailchimp" card, with the progress of the current
	 * or last run.
	 *
	 * @return void
	 */
	private function render_mailchimp_card(): void {
		/** @var MailchimpBackfill $backfill */
		$backfill = $this->container->get( MailchimpBackfill::class );
		$state    = $backfill->state();
		$running  = 'running' === ( $state['status'] ?? '' );
		?>
		<section class="ppaccess-card ppaccess-tool-card">
			<div class="ppaccess-tool-card__heading">
				<span class="ppaccess-tool-card__icon dashicons dashicons-email-alt" aria-hidden="true"></span>
				<h3><?php esc_html_e( 'Sync to Mailchimp', 'paywallproject' ); ?></h3>
			</div>
			<p class="description">
				<?php esc_html_e( 'Adds the subscribers you already have to your Mailchimp audience and tags them with their level and status. New subscribers and changes sync on their own; run this once after turning Mailchimp on. Nobody is unsubscribed or resubscribed.', 'paywallproject' ); ?>
			</p>
			<?php if ( array() !== $state ) : ?>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: run status, 2: people processed, 3: total people, 4: added, 5: updated, 6: skipped, 7: failed. */
							__( '%1$s: %2$d of %3$d processed — %4$d added, %5$d updated, %6$d skipped, %7$d failed.', 'paywallproject' ),
							$running ? __( 'Running', 'paywallproject' ) : __( 'Last run', 'paywallproject' ),
							(int) ( $state['processed'] ?? 0 ),
							(int) ( $state['total'] ?? 0 ),
							(int) ( $state['added'] ?? 0 ),
							(int) ( $state['updated'] ?? 0 ),
							(int) ( $state['skipped'] ?? 0 ),
							(int) ( $state['failed'] ?? 0 )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<form class="ppaccess-tool-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'ppaccess_mailchimp_backfill' ); ?>
				<input type="hidden" name="action" value="ppaccess_mailchimp_backfill">
				<button class="ppaccess-button" type="submit" <?php disabled( $running ); ?>><?php esc_html_e( 'Sync all subscribers', 'paywallproject' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * Render the "Sync to Givebutter" / "Sync to Little Green Light" card,
	 * with the progress of the current or last run.
	 *
	 * @param string $crm CRM id.
	 * @return void
	 */
	private function render_crm_card( string $crm ): void {
		/** @var CrmServices $services */
		$services = $this->container->get( CrmServices::key( $crm ) );
		$name     = $services->sync->label();
		$state    = $services->backfill->state();
		$running  = 'running' === ( $state['status'] ?? '' );
		?>
		<section class="ppaccess-card ppaccess-tool-card" data-ppaccess-crm="<?php echo esc_attr( $crm ); ?>">
			<div class="ppaccess-tool-card__heading">
				<span class="ppaccess-tool-card__icon dashicons dashicons-groups" aria-hidden="true"></span>
				<h3>
					<?php
					/* translators: %s: service name. */
					echo esc_html( sprintf( __( 'Sync to %s', 'paywallproject' ), $name ) );
					?>
				</h3>
			</div>
			<p class="description">
				<?php
				/* translators: %s: service name. */
				echo esc_html( sprintf( __( 'Adds the subscribers you already have to %s, with their level and status, and records their past payments. New subscribers, changes and payments sync on their own; run this once after turning it on. Running it again doesn\'t add anyone or any payment twice.', 'paywallproject' ), $name ) );
				?>
			</p>
			<?php if ( array() !== $state ) : ?>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: run status, 2: people processed, 3: total people, 4: added, 5: updated, 6: skipped, 7: failed, 8: payments recorded. */
							__( '%1$s: %2$d of %3$d processed — %4$d added, %5$d updated, %6$d skipped, %7$d failed, %8$d payments recorded.', 'paywallproject' ),
							$running ? __( 'Running', 'paywallproject' ) : __( 'Last run', 'paywallproject' ),
							(int) ( $state['processed'] ?? 0 ),
							(int) ( $state['total'] ?? 0 ),
							(int) ( $state['added'] ?? 0 ),
							(int) ( $state['updated'] ?? 0 ),
							(int) ( $state['skipped'] ?? 0 ),
							(int) ( $state['failed'] ?? 0 ),
							(int) ( $state['payments'] ?? 0 )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<form class="ppaccess-tool-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'ppaccess_crm_backfill' ); ?>
				<input type="hidden" name="action" value="ppaccess_crm_backfill">
				<input type="hidden" name="crm" value="<?php echo esc_attr( $crm ); ?>">
				<button class="ppaccess-button" type="submit" <?php disabled( $running ); ?>><?php esc_html_e( 'Sync all subscribers', 'paywallproject' ); ?></button>
			</form>
		</section>
		<?php
	}
}
