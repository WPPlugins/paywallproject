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
use PaywallProjectAccess\Subscriptions\LevelRepository;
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
			</div>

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
