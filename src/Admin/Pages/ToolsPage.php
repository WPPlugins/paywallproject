<?php
/**
 * Tools page (import/export/event log/migration).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Custom plugin tables and reporting queries intentionally use wpdb with sanitized values.

use PaywallProjectAccess\Admin\ListTables\SubscriberLevelPresets;
use PaywallProjectAccess\Integrations\NewsletterGlue\Backfill as NewsletterGlueBackfill;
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
	protected string $intro = 'Import, export, inspect system events, and migrate from Leaky Paywall.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		$event_view = $this->event_view();
		/** @var Settings $settings */
		$settings               = $this->container->get( Settings::class );
		$leaky_migrator_enabled = (bool) $settings->get( 'leaky_paywall_migrator_enabled' );
		$reconcile_enabled      = (bool) $settings->get( 'stripe_reconcile_enabled' );
		$newsletter_glue_on     = 1 === (int) $settings->get( 'newsletter_glue_enabled', 0 );
		?>
		<div class="ppaccess-tools-page">
			<div class="ppaccess-tools-grid">
				<section class="ppaccess-card ppaccess-tool-card">
					<div class="ppaccess-tool-card__heading">
						<span class="ppaccess-tool-card__icon dashicons dashicons-download" aria-hidden="true"></span>
						<h3><?php esc_html_e( 'Export subscribers', 'paywallproject' ); ?></h3>
					</div>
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
									<option value="<?php echo (int) $export_level->id; ?>"><?php echo esc_html( $export_level->name ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Hold Ctrl/Cmd to select several. Leave unselected for all levels; a selection here overrides the preset above.', 'paywallproject' ); ?></p>
						<?php endif; ?>
						<label for="ppaccess-export-status"><?php esc_html_e( 'Status', 'paywallproject' ); ?></label>
						<select name="ppaccess_status" id="ppaccess-export-status">
							<option value=""><?php esc_html_e( 'All statuses', 'paywallproject' ); ?></option>
							<?php foreach ( array( 'active', 'trialing', 'pending_cancel', 'past_due', 'canceled', 'expired', 'pending_confirmation' ) as $export_status ) : ?>
								<option value="<?php echo esc_attr( $export_status ); ?>"><?php echo esc_html( ucwords( str_replace( '_', ' ', $export_status ) ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<label for="ppaccess-export-expires-from"><?php esc_html_e( 'Expires between', 'paywallproject' ); ?></label>
						<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
							<input type="date" name="ppaccess_expires_from" id="ppaccess-export-expires-from">
							<span aria-hidden="true">–</span>
							<input type="date" name="ppaccess_expires_to" id="ppaccess-export-expires-to">
						</div>
						<p class="description"><?php esc_html_e( 'Leave blank to ignore dates. When a range is set, "never expires" accounts are excluded.', 'paywallproject' ); ?></p>
						<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Download CSV', 'paywallproject' ); ?></button>
					</form>
				</section>

				<?php if ( $reconcile_enabled ) : ?>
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
				<?php endif; ?>

				<?php if ( $newsletter_glue_on ) : ?>
					<?php $this->render_newsletter_glue_card(); ?>
				<?php endif; ?>

				<section class="ppaccess-card ppaccess-tool-card ppaccess-tool-card--import">
					<div class="ppaccess-tool-card__heading">
						<span class="ppaccess-tool-card__icon dashicons dashicons-upload" aria-hidden="true"></span>
						<h3><?php esc_html_e( 'Import subscribers', 'paywallproject' ); ?></h3>
					</div>
					<form class="ppaccess-tool-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'ppaccess_import_subscribers' ); ?>
						<input type="hidden" name="action" value="ppaccess_import_subscribers">
						<input class="ppaccess-file-input" type="file" name="csv_file" accept=".csv" required>
						<div class="ppaccess-tool-actions">
							<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Import CSV', 'paywallproject' ); ?></button>
							<a class="ppaccess-button ppaccess-button--secondary" href="<?php echo esc_url( PPACCESS_PLUGIN_URL . 'assets/admin/examples/subscribers-import-sample.csv?v=' . PPACCESS_VERSION ); ?>" download>
								<?php esc_html_e( 'Download sample CSV', 'paywallproject' ); ?>
							</a>
						</div>
						<p class="description">
							<?php
								echo wp_kses(
									__( 'Columns: email, first_name (optional), last_name (optional), level_id, status, expires, customer_id (optional), subscription_id (optional), gateway (optional), phone (optional), shipping_name (optional), shipping_line1 (optional), shipping_line2 (optional), shipping_city (optional), shipping_state (optional), shipping_postal_code (optional), shipping_country (optional). Expiration can be: UNIX timestamp, YYYY-MM-DD, or any date string supported by strtotime() (e.g., "+1 year", "Dec 31, 2099").', 'paywallproject' ),
									array( 'code' => array() )
								);
							?>
						</p>
					</form>
				</section>

				<?php if ( $leaky_migrator_enabled ) : ?>
				<section class="ppaccess-card ppaccess-tool-card ppaccess-tool-card--leaky-migration">
					<div class="ppaccess-tool-card__heading">
						<span class="ppaccess-tool-card__icon dashicons dashicons-migrate" aria-hidden="true"></span>
						<h3><?php esc_html_e( 'Migration: Leaky Paywall importer', 'paywallproject' ); ?></h3>
					</div>
					<form class="ppaccess-tool-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'ppaccess_migration_import' ); ?>
						<input type="hidden" name="action" value="ppaccess_migration_import">
						<?php
						/** @var LevelRepository $level_repo */
						$level_repo = $this->container->get( LevelRepository::class );
						$pp_levels  = $level_repo->all();
						if ( ! empty( $pp_levels ) ) :
							?>
							<details class="ppaccess-migration-level-map" style="margin-bottom:12px;">
								<summary style="cursor:pointer;font-weight:600;font-size:13px;padding:6px 0;user-select:none;">
									<?php
									printf(
										/* translators: %d = number of levels */
										esc_html__( 'Level mapping (%d levels)', 'paywallproject' ),
										count( $pp_levels )
									);
									?>
								</summary>
								<p class="description" style="margin-top:8px;">
									<?php esc_html_e( 'For each PaywallProject level, enter the corresponding Leaky Paywall level ID (the number stored in user meta). Unmapped levels are skipped.', 'paywallproject' ); ?>
								</p>
								<table class="widefat striped ppaccess-level-map-table">
									<thead>
										<tr>
											<th><?php esc_html_e( 'PaywallProject level', 'paywallproject' ); ?></th>
											<th><?php esc_html_e( 'Leaky Paywall level ID', 'paywallproject' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( $pp_levels as $pp_level ) : ?>
											<tr>
												<td><?php echo esc_html( $pp_level->name ); ?></td>
												<td>
													<input type="number" min="0" step="1" style="width:80px;"
														name="pp_level_map[<?php echo esc_attr( (string) $pp_level->id ); ?>]"
														placeholder="e.g. 0">
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</details>
						<?php endif; ?>
						<div class="ppaccess-tool-actions">
							<button class="ppaccess-button" id="ppaccess-migration-dry-run" type="button"><?php esc_html_e( 'Run import (dry run)', 'paywallproject' ); ?></button>
							<button class="ppaccess-button ppaccess-button--danger" id="ppaccess-migration-commit" type="button"><?php esc_html_e( 'Commit changes', 'paywallproject' ); ?></button>
						</div>
						<div id="ppaccess-migration-progress" style="display:none;margin-top:12px;">
							<div style="background:#e5e7eb;border-radius:4px;height:20px;overflow:hidden;">
								<div id="ppaccess-migration-bar" style="background:#1d2327;height:100%;width:0%;transition:width 0.3s;"></div>
							</div>
							<p id="ppaccess-migration-status" style="margin:6px 0 0;font-size:13px;"></p>
						</div>
						<?php
						\PaywallProjectAccess\Support\InlineAssets::script(
							<<<'PPACCESS_JS'
						( function() {
							var nonce   = __PPACCESS_NONCE__;
							var ajaxUrl = __PPACCESS_ADMIN_URL__;
							var BATCH   = 100;

							function getLevelMap() {
								var map = {};
								document.querySelectorAll( '[name^="pp_level_map["]' ).forEach( function( el ) {
									var ppId = el.name.match( /\[(\d+)\]/ );
									if ( ppId && el.value.trim() !== '' ) {
										map[ ppId[1] ] = el.value.trim();
									}
								} );
								return map;
							}

							function runBatches( commit ) {
								var bar    = document.getElementById( 'ppaccess-migration-bar' );
								var status = document.getElementById( 'ppaccess-migration-status' );
								var wrap   = document.getElementById( 'ppaccess-migration-progress' );
								var dryBtn    = document.getElementById( 'ppaccess-migration-dry-run' );
								var commitBtn = document.getElementById( 'ppaccess-migration-commit' );

								wrap.style.display   = 'block';
								dryBtn.disabled      = true;
								commitBtn.disabled   = true;
								bar.style.width      = '0%';
								status.textContent   = __PPACCESS_STARTING__;

								var levelMap = getLevelMap();

								var MAX_RETRIES = 3;

								function unitFor( phase ) {
									if ( 'transactions' === phase ) { return __PPACCESS_TXNS__; }
									if ( 'groups' === phase ) { return __PPACCESS_GROUPS__; }
									return __PPACCESS_USERS__;
								}

								// Migration runs in phases: users -> transactions -> groups. Each
								// phase is batched by offset; the server returns next_phase to advance.
								function sendBatch( phase, offset, totalSoFar, grandTotal, attempt ) {
									attempt = attempt || 1;
									var body = new URLSearchParams();
									body.append( 'action',  'ppaccess_migration_batch' );
									body.append( '_ajax_nonce', nonce );
									body.append( 'commit',  commit ? '1' : '0' );
									body.append( 'phase',   phase );
									body.append( 'offset',  offset );
									body.append( 'batch_size', BATCH );
									Object.keys( levelMap ).forEach( function( ppId ) {
										body.append( 'pp_level_map[' + ppId + ']', levelMap[ ppId ] );
									} );

									fetch( ajaxUrl, { method: 'POST', body: body } )
										.then( function( r ) { return r.json(); } )
										.then( function( data ) {
											if ( ! data.success ) {
												status.textContent = __PPACCESS_ERROR__;
												dryBtn.disabled    = false;
												commitBtn.disabled = false;
												return;
											}
											var d         = data.data;
											var done      = totalSoFar + d.processed;
											var total     = grandTotal || d.total;
											var pct       = total > 0 ? Math.round( ( done / total ) * 100 ) : 100;
											bar.style.width    = pct + '%';
											status.textContent = done + ' / ' + total + unitFor( phase );

											var nextPhase = d.next_phase || ( d.done ? 'done' : phase );
											if ( 'done' === nextPhase ) {
												status.textContent  = commit
													? __PPACCESS_DONE__
													: __PPACCESS_PREVIEWED__;
												dryBtn.disabled     = false;
												commitBtn.disabled  = false;
												if ( ! commit ) { location.reload(); }
											} else if ( nextPhase !== phase ) {
												bar.style.width = '0%';
												sendBatch( nextPhase, 0, 0, 0, 1 );
											} else {
												sendBatch( phase, d.next_offset, done, total, 1 );
											}
										} )
										.catch( function() {
											if ( attempt < MAX_RETRIES ) {
												status.textContent = __PPACCESS_RETRYING__;
												setTimeout( function() { sendBatch( phase, offset, totalSoFar, grandTotal, attempt + 1 ); }, 1500 * attempt );
												return;
											}
											status.textContent = __PPACCESS_NET_ERROR__;
											dryBtn.disabled    = false;
											commitBtn.disabled = false;
										} );
								}

								sendBatch( 'users', 0, 0, 0, 1 );
							}

							document.getElementById( 'ppaccess-migration-dry-run' ).addEventListener( 'click', function() { runBatches( false ); } );
							document.getElementById( 'ppaccess-migration-commit' ).addEventListener( 'click', function() {
								if ( confirm( __PPACCESS_CONFIRM__ ) ) {
									runBatches( true );
								}
							} );
						} )();
						PPACCESS_JS,
							array(),
							array(
								'__PPACCESS_NONCE__'     => wp_create_nonce( 'ppaccess_migration_import' ),
								'__PPACCESS_ADMIN_URL__' => admin_url( 'admin-ajax.php' ),
								'__PPACCESS_STARTING__'  => __( 'Starting…', 'paywallproject' ),
								'__PPACCESS_TXNS__'      => __( ' transactions', 'paywallproject' ),
								'__PPACCESS_GROUPS__'    => __( ' groups', 'paywallproject' ),
								'__PPACCESS_USERS__'     => __( ' users', 'paywallproject' ),
								'__PPACCESS_ERROR__'     => __( 'Error — check the event log.', 'paywallproject' ),
								'__PPACCESS_DONE__'      => __( 'Migration complete.', 'paywallproject' ),
								'__PPACCESS_PREVIEWED__' => __( 'Preview complete. Review the details below.', 'paywallproject' ),
								'__PPACCESS_RETRYING__'  => __( 'Network hiccup — retrying…', 'paywallproject' ),
								'__PPACCESS_NET_ERROR__' => __( 'Network error — try again.', 'paywallproject' ),
								'__PPACCESS_CONFIRM__'   => __( 'This will write subscriber data to the database. Continue?', 'paywallproject' ),
							)
						);
						?>
					</form>
				</section>
				<?php endif; ?>

				<?php $this->render_stripe_status_card(); ?>
			</div>

			<?php $this->render_stripe_status_results(); ?>

			<?php
			$dry_run_details = get_transient( 'ppaccess_migration_dry_run_' . get_current_user_id() );
			if ( $leaky_migrator_enabled && is_array( $dry_run_details ) && ! empty( $dry_run_details ) ) :
				?>
				<section class="ppaccess-card ppaccess-migration-dry-run-report">
					<h3><?php esc_html_e( 'Dry run — user details', 'paywallproject' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Review what would happen to each subscriber if you run the import with "Commit changes" checked.', 'paywallproject' ); ?></p>
					<div style="overflow-x:auto;">
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Email', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'LP level', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'PP level', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'LP status', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'New status', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'Expires', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'Gateway', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'Customer ID', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'Subscription', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'Shipping', 'paywallproject' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $dry_run_details as $row ) : ?>
									<tr>
										<td><?php echo esc_html( (string) ( $row['email'] ?? '' ) ); ?></td>
										<td><?php echo esc_html( (string) ( $row['lp_level'] ?? '' ) ); ?></td>
										<td><?php echo esc_html( (string) ( $row['pp_level'] ?? '' ) ); ?></td>
										<td><code><?php echo esc_html( (string) ( $row['lp_status'] ?? '' ) ); ?></code></td>
										<td><code><?php echo esc_html( (string) ( $row['status'] ?? '' ) ); ?></code></td>
										<td><?php echo esc_html( (string) ( $row['expires'] ?? '—' ) ); ?></td>
										<td><?php echo esc_html( (string) ( $row['gateway'] ?? '—' ) ); ?></td>
										<td><code><?php echo esc_html( (string) ( $row['customer_id'] ?? '—' ) ); ?></code></td>
										<td><code><?php echo esc_html( (string) ( $row['subscription'] ?? '—' ) ); ?></code></td>
										<td><?php echo esc_html( (string) ( $row['shipping'] ?? '—' ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</section>
			<?php endif; ?>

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
	 * Whether the Stripe status reconciler can run here.
	 *
	 * @return bool
	 */
	private function stripe_status_available(): bool {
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
				<?php wp_nonce_field( 'ppaccess_newsletter_glue_backfill' ); ?>
				<input type="hidden" name="action" value="ppaccess_newsletter_glue_backfill">
				<button class="ppaccess-button" type="submit" <?php disabled( $running ); ?>><?php esc_html_e( 'Sync all subscribers', 'paywallproject' ); ?></button>
			</form>
		</section>
		<?php
	}
}
