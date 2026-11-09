<?php
/**
 * Tools → Import subscribers: the step-by-step import from another platform.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\FormHandlers\ImportWizardHandler;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Migration\SubscriberImportService;

/**
 * Renders the wizard and the settings its script reads.
 *
 * The export is read and converted in the browser. Only the converted rows
 * go to the server, in chunks, to the preview and import that the MCP tools
 * use too.
 *
 * @package PaywallProjectAccess
 */
final class ImportWizardPanel {

	public const VIEW = 'import';

	/**
	 * Rows per preview request. Small enough that the Stripe reads for one
	 * chunk finish well inside a host's request time limit.
	 */
	public const CHUNK = 25;

	/**
	 * Whether the Tools page should show the wizard.
	 */
	public static function requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view routing.
		return isset( $_GET['view'] ) && self::VIEW === sanitize_key( wp_unslash( (string) $_GET['view'] ) );
	}

	/**
	 * Link to the wizard, optionally with a direct source chosen.
	 *
	 * @param string $source Source ID, such as leakypaywall, or ''.
	 */
	public static function url( string $source = '' ): string {
		return admin_url( 'admin.php?page=ppaccess-tools&view=' . self::VIEW . ( '' !== $source ? '&source=' . rawurlencode( $source ) : '' ) );
	}

	/**
	 * The source the link asked for, or ''.
	 */
	public static function requested_source(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view routing.
		return isset( $_GET['source'] ) ? sanitize_key( wp_unslash( (string) $_GET['source'] ) ) : '';
	}

	/**
	 * Print the wizard.
	 *
	 * @param Level[] $levels Levels to map plans to.
	 * @return void
	 */
	public static function render( array $levels ): void {
		?>
		<div class="ppaccess-import" id="ppaccess-import" data-ready="0" data-step="source">
			<p class="ppaccess-import__back"><a href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-tools' ) ); ?>">&larr; <?php esc_html_e( 'Back to Tools', 'paywallproject' ); ?></a></p>

			<nav class="ppaccess-import__progress-steps" aria-label="<?php esc_attr_e( 'Import steps', 'paywallproject' ); ?>">
				<ol id="ppi-steps"></ol>
			</nav>

			<p class="ppaccess-import__safe" id="ppi-safe"><?php esc_html_e( 'Nothing changes on your site until the last step. You can go back or leave at any time.', 'paywallproject' ); ?></p>

			<div class="ppaccess-card ppaccess-import__card">
				<div class="ppaccess-import__top">
					<p class="ppaccess-import__count" id="ppi-stepcount"></p>
					<p class="ppaccess-import__tag" id="ppi-tag"><?php esc_html_e( 'Preview only — nothing is saved', 'paywallproject' ); ?></p>
				</div>

				<section class="ppaccess-import__step" id="ppi-step-source" aria-labelledby="ppi-h-source">
					<h2 id="ppi-h-source" tabindex="-1"><?php esc_html_e( 'Where are your readers now?', 'paywallproject' ); ?></h2>
					<?php if ( array() === $levels ) : ?>
						<p class="ppaccess-import__msg ppaccess-import__msg--err"><?php esc_html_e( 'Create your levels first (PaywallProject → Levels), so each old plan has a level to move to.', 'paywallproject' ); ?></p>
					<?php endif; ?>
					<p class="ppaccess-import__found" id="ppi-found" hidden></p>
					<label for="ppi-platform" class="ppaccess-import__label"><?php esc_html_e( 'Old platform', 'paywallproject' ); ?></label>
					<select id="ppi-platform" aria-describedby="ppi-platform-help"></select>
					<p class="description" id="ppi-platform-help"></p>
				</section>

				<section class="ppaccess-import__step" id="ppi-step-get" aria-labelledby="ppi-h-get" hidden>
					<h2 id="ppi-h-get" tabindex="-1"><?php esc_html_e( 'Add your export file', 'paywallproject' ); ?></h2>
					<div id="ppi-direct" class="ppaccess-import__direct" hidden>
						<p id="ppi-direct-about"></p>
						<div id="ppi-direct-warning" class="ppaccess-import__msg ppaccess-import__msg--warn" hidden></div>
						<div id="ppi-key-box" class="ppaccess-import__key" hidden>
							<p>
								<label for="ppi-key-url" id="ppi-key-url-label"></label>
								<input type="text" id="ppi-key-url" class="regular-text" autocomplete="off" spellcheck="false">
							</p>
							<p>
								<label for="ppi-key"><?php esc_html_e( 'API key', 'paywallproject' ); ?></label>
								<input type="password" id="ppi-key" class="regular-text" autocomplete="off" spellcheck="false" aria-describedby="ppi-key-note">
							</p>
							<p class="description" id="ppi-key-note"><?php esc_html_e( 'PaywallProject only reads with this key. The key stays on this site, encrypted, for one hour and for you only. It is never shown again or sent to an AI app.', 'paywallproject' ); ?></p>
							<div class="ppaccess-import__actions">
								<button type="button" class="ppaccess-button" id="ppi-connect"><?php esc_html_e( 'Connect and read', 'paywallproject' ); ?></button>
							</div>
						</div>
						<div class="ppaccess-import__actions">
							<button type="button" class="ppaccess-button ppaccess-button--secondary" id="ppi-read"></button>
							<button type="button" class="ppaccess-button ppaccess-button--secondary" id="ppi-forget" hidden><?php esc_html_e( 'Forget the key', 'paywallproject' ); ?></button>
						</div>
						<p class="ppaccess-import__file" id="ppi-read-status" role="status" aria-live="polite"></p>
					</div>
					<div id="ppi-file-box">
						<label class="ppaccess-import__drop" for="ppi-file">
							<strong><?php esc_html_e( 'Choose your export (CSV)', 'paywallproject' ); ?></strong>
							<span class="description"><?php esc_html_e( 'Comma, semicolon, or tab separated. Excel\'s "CSV UTF-8" is fine.', 'paywallproject' ); ?></span>
							<input type="file" id="ppi-file" accept=".csv,.tsv,.txt,text/csv">
						</label>
						<p class="ppaccess-import__file" id="ppi-file-status" role="status"></p>
						<details class="ppaccess-import__more" id="ppi-csv-help">
							<summary><?php esc_html_e( 'Which columns does a PaywallProject CSV use?', 'paywallproject' ); ?></summary>
							<p class="description"><?php esc_html_e( 'One row per reader. Columns: email, first_name, last_name, level_id, status, expires, customer_id, subscription_id, gateway, phone, and the shipping_ address columns. Only email is required; level_id and status are matched in the next steps.', 'paywallproject' ); ?></p>
							<p class="description"><?php esc_html_e( 'Write dates as YYYY-MM-DD, a date and time, or a UNIX timestamp.', 'paywallproject' ); ?></p>
							<p><a href="<?php echo esc_url( PPACCESS_PLUGIN_URL . 'assets/admin/examples/subscribers-import-sample.csv?v=' . PPACCESS_VERSION ); ?>" download><?php esc_html_e( 'Download sample CSV', 'paywallproject' ); ?></a></p>
						</details>
						<div id="ppi-stripe-slot"></div>
						<details class="ppaccess-import__more" id="ppi-more">
							<summary><?php esc_html_e( 'More options', 'paywallproject' ); ?></summary>
							<div id="ppi-stripe-slot-more"></div>
							<div class="ppaccess-import__columns" id="ppi-step-columns" hidden>
								<h3><?php esc_html_e( 'Check the columns', 'paywallproject' ); ?></h3>
								<p class="description"><?php esc_html_e( 'Your file\'s columns were matched to PaywallProject\'s. Change any that are wrong.', 'paywallproject' ); ?></p>
								<p id="ppi-col-summary" class="ppaccess-import__summary"></p>
								<div class="ppaccess-import__scroll"><table class="ppaccess-import__table" id="ppi-columns"><thead><tr><th scope="col"><?php esc_html_e( 'PaywallProject field', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Your column', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'First value', 'paywallproject' ); ?></th></tr></thead><tbody></tbody></table></div>
							</div>
						</details>
						<div id="ppi-stripe-box" class="ppaccess-import__stripe">
							<p><label for="ppi-stripe-file"><strong><?php esc_html_e( 'Stripe subscriptions export', 'paywallproject' ); ?></strong></label> <span class="description" id="ppi-stripe-need"></span></p>
							<p class="description" id="ppi-stripe-why"></p>
							<label class="ppaccess-import__drop" for="ppi-stripe-file">
								<strong><?php esc_html_e( 'Choose the Stripe export (CSV)', 'paywallproject' ); ?></strong>
								<span class="description"><?php esc_html_e( 'Stripe Dashboard → Billing → Subscriptions → Export, all columns', 'paywallproject' ); ?></span>
								<input type="file" id="ppi-stripe-file" accept=".csv,text/csv">
							</label>
							<p class="ppaccess-import__file" id="ppi-stripe-status" role="status"></p>
							<label class="ppaccess-import__check"><input type="checkbox" id="ppi-use-stripe" checked> <?php esc_html_e( 'Use Stripe\'s status, period end, and IDs for readers found in the Stripe file', 'paywallproject' ); ?></label>
						</div>
					</div>
				</section>

				<section class="ppaccess-import__step" id="ppi-step-plans" aria-labelledby="ppi-h-plans" hidden>
					<h2 id="ppi-h-plans" tabindex="-1"><?php esc_html_e( 'Match plans to levels', 'paywallproject' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Choose the PaywallProject level for each old plan. Choose "Leave out" to skip a plan\'s readers.', 'paywallproject' ); ?></p>
					<div class="ppaccess-import__scroll"><table class="ppaccess-import__table" id="ppi-plans"><thead><tr><th scope="col"><?php esc_html_e( 'Old plan', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Readers', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'PaywallProject level', 'paywallproject' ); ?></th></tr></thead><tbody></tbody></table></div>
				</section>

				<section class="ppaccess-import__step" id="ppi-step-statuses" aria-labelledby="ppi-h-statuses" hidden>
					<h2 id="ppi-h-statuses" tabindex="-1"><?php esc_html_e( 'Match statuses', 'paywallproject' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Readers who are active, trialing, or set to cancel can read paid stories until their end date. Canceled readers keep access until their end date too. Choose "Leave out" to skip a group.', 'paywallproject' ); ?></p>
					<div class="ppaccess-import__scroll"><table class="ppaccess-import__table" id="ppi-statuses"><thead><tr><th scope="col"><?php esc_html_e( 'Old status', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Readers', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'PaywallProject status', 'paywallproject' ); ?></th></tr></thead><tbody></tbody></table></div>
				</section>

				<section class="ppaccess-import__step" id="ppi-step-lp" aria-labelledby="ppi-h-lp" hidden>
					<h2 id="ppi-h-lp" tabindex="-1"><?php esc_html_e( 'Paywall settings (optional)', 'paywallproject' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Leave this off to keep your PaywallProject settings as they are. Your readers are imported either way.', 'paywallproject' ); ?></p>
					<label class="ppaccess-import__check"><input type="checkbox" id="ppi-lp-settings"> <?php esc_html_e( 'Also bring over Leaky Paywall\'s paywall settings and restrictions', 'paywallproject' ); ?></label>
					<p class="ppaccess-import__file" id="ppi-lp-note" role="status" aria-live="polite"></p>
					<div id="ppi-lp-settings-box" hidden>
						<div class="ppaccess-import__msg ppaccess-import__msg--warn"><?php esc_html_e( 'Nothing is replaced yet. If you keep this on, the last step replaces the PaywallProject settings below with Leaky Paywall\'s, including your content restrictions and free-article meter. Pages, Stripe keys, and sender details are only filled in where you have none. A copy of your current settings is saved first, so you can undo it.', 'paywallproject' ); ?></div>
						<div class="ppaccess-import__scroll"><table class="ppaccess-import__table" id="ppi-lp-diff"><thead><tr><th scope="col"><?php esc_html_e( 'Setting', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Now', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'After', 'paywallproject' ); ?></th></tr></thead><tbody></tbody></table></div>
					</div>
					<div id="ppi-lp-undo-box" class="ppaccess-import__undo" hidden>
						<p class="ppaccess-import__file is-ok" id="ppi-lp-status" role="status" aria-live="polite"></p>
						<button type="button" class="ppaccess-button ppaccess-button--secondary" id="ppi-lp-undo"><?php esc_html_e( 'Undo: put my previous settings back', 'paywallproject' ); ?></button>
					</div>
				</section>

				<section class="ppaccess-import__step" id="ppi-step-review" aria-labelledby="ppi-h-review" hidden>
					<h2 id="ppi-h-review" tabindex="-1"><?php esc_html_e( 'Review what will change', 'paywallproject' ); ?></h2>
					<div id="ppi-review-stats" class="ppaccess-import__stats"></div>
					<div id="ppi-review-msgs"></div>
					<div id="ppi-review-warnings"></div>
					<div id="ppi-review-notes"></div>
					<div id="ppi-rows-slot-review"></div>
					<div class="ppaccess-import__actions">
						<button type="button" class="ppaccess-button ppaccess-button--secondary" id="ppi-report"><?php esc_html_e( 'Download preview report (CSV)', 'paywallproject' ); ?></button>
					</div>
				</section>

				<section class="ppaccess-import__step" id="ppi-step-confirm" aria-labelledby="ppi-h-confirm" hidden>
					<h2 id="ppi-h-confirm" tabindex="-1"><?php esc_html_e( 'Confirm and import', 'paywallproject' ); ?></h2>
					<div class="ppaccess-import__confirm">
						<p class="ppaccess-import__confirm-lead"><?php esc_html_e( 'This is the step that changes your site. When you select the red button, PaywallProject will:', 'paywallproject' ); ?></p>
						<ul class="ppaccess-import__list" id="ppi-confirm-will"></ul>
						<p class="ppaccess-import__confirm-lead"><?php esc_html_e( 'It won\'t:', 'paywallproject' ); ?></p>
						<ul class="ppaccess-import__list ppaccess-import__list--calm" id="ppi-confirm-wont"></ul>
						<p class="description" id="ppi-confirm-undo"></p>
					</div>
					<label class="ppaccess-import__check ppaccess-import__agree"><input type="checkbox" id="ppi-confirm"> <span id="ppi-confirm-label"><?php esc_html_e( 'I\'ve reviewed the preview and want to import.', 'paywallproject' ); ?></span></label>
				</section>

				<section class="ppaccess-import__step" id="ppi-step-done" aria-labelledby="ppi-h-done" hidden>
					<h2 id="ppi-h-done" tabindex="-1"><?php esc_html_e( 'Import finished', 'paywallproject' ); ?></h2>
					<div id="ppi-result-stats" class="ppaccess-import__stats"></div>
					<div id="ppi-result-msgs"></div>
					<h3 id="ppi-next-title"><?php esc_html_e( 'What to do next', 'paywallproject' ); ?></h3>
					<ol class="ppaccess-import__list" id="ppi-next-steps"></ol>
					<div id="ppi-done-undo-box" class="ppaccess-import__undo" hidden>
						<p class="ppaccess-import__file is-ok" id="ppi-done-lp-status" role="status" aria-live="polite"></p>
						<button type="button" class="ppaccess-button ppaccess-button--secondary" id="ppi-done-undo"><?php esc_html_e( 'Undo: put my previous settings back', 'paywallproject' ); ?></button>
					</div>
					<div id="ppi-rows-slot-done"></div>
					<div class="ppaccess-import__actions">
						<button type="button" class="ppaccess-button ppaccess-button--secondary" id="ppi-done-report"><?php esc_html_e( 'Download report (CSV)', 'paywallproject' ); ?></button>
						<a class="ppaccess-button ppaccess-button--secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-subscribers' ) ); ?>"><?php esc_html_e( 'Go to Subscribers', 'paywallproject' ); ?></a>
					</div>
				</section>

				<details class="ppaccess-import__rows" id="ppi-rows-box" hidden>
					<summary id="ppi-rows-summary"><?php esc_html_e( 'Show every row', 'paywallproject' ); ?></summary>
					<div class="ppaccess-import__filter">
						<label for="ppi-filter"><?php esc_html_e( 'Show', 'paywallproject' ); ?></label>
						<select id="ppi-filter"></select>
					</div>
					<div class="ppaccess-import__scroll"><table class="ppaccess-import__table ppaccess-import__table--results" id="ppi-rows"><thead><tr><th scope="col"><?php esc_html_e( 'Row', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Email', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Result', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Level', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Stripe', 'paywallproject' ); ?></th><th scope="col"><?php esc_html_e( 'Notes', 'paywallproject' ); ?></th></tr></thead><tbody></tbody></table></div>
					<p class="description" id="ppi-rows-more"></p>
				</details>

				<div id="ppi-progress" class="ppaccess-import__progress" hidden>
					<progress id="ppi-progress-bar" max="100" value="0"></progress>
					<span id="ppi-progress-text" role="status" aria-live="polite"></span>
				</div>
				<div id="ppi-error" class="ppaccess-import__msg ppaccess-import__msg--err" role="alert" hidden></div>

				<div class="ppaccess-import__nav" id="ppi-nav">
					<button type="button" class="ppaccess-button ppaccess-button--secondary" id="ppi-back"><?php esc_html_e( 'Back', 'paywallproject' ); ?></button>
					<p class="ppaccess-import__hint" id="ppi-next-hint" aria-live="polite"></p>
					<button type="button" class="ppaccess-button" id="ppi-next"></button>
					<button type="button" class="ppaccess-button ppaccess-import__go" id="ppi-import" hidden disabled></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * What the wizard script reads.
	 *
	 * @param Level[]                   $levels  Levels to map plans to.
	 * @param list<array<string,mixed>> $sources What ImportSources::catalog() found.
	 * @return array<string,mixed>
	 */
	public static function script_config( array $levels, array $sources = array() ): array {
		return array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( ImportWizardHandler::NONCE ),
			'chunk'    => self::CHUNK,
			'tokenTtl' => SubscriberImportService::TOKEN_TTL,
			'levels'   => array_map(
				static fn( Level $level ): array => array(
					'id'   => $level->id,
					'slug' => $level->slug,
					'name' => $level->name,
				),
				$levels
			),
			'presets'  => self::presets(),
			'sources'  => array_map( self::source_config( ... ), $sources ),
			'select'   => self::requested_source(),
			'i18n'     => self::strings(),
		);
	}

	/**
	 * A source as the script shows it, with the help for its step 2.
	 *
	 * @param array<string,mixed> $source Catalog entry.
	 * @return array<string,mixed>
	 */
	private static function source_config( array $source ): array {
		$id    = (string) $source['id'];
		$label = (string) $source['label'];
		$about = match ( $id ) {
			/* translators: %s: what was found, such as "120 subscribers, 98 of them with access." */
			'leakypaywall' => sprintf( __( 'Reads Leaky Paywall\'s subscribers on this site: %s Nothing in Leaky Paywall changes, and this works while it is deactivated. Stripe subscriptions are linked; readers who pay through PayPal keep their end date and subscribe again here. A Leaky Paywall level you don\'t match to a level is left out.', 'paywallproject' ), (string) $source['summary'] ),
			/* translators: 1: plugin name, 2: what was found, such as "120 members, 98 of them active." */
			'memberpress', 'pmpro', 'rcp' => sprintf( __( 'Reads %1$s\'s own tables on this site: %2$s Nothing in %1$s changes, and this works while %1$s is deactivated. Stripe subscriptions are linked; readers who pay another way keep their end date and subscribe again here.', 'paywallproject' ), $label, (string) $source['summary'] ),
			/* translators: %s: what was found. */
			'woocommerce' => sprintf( __( 'Reads WooCommerce Subscriptions on this site: %s WooCommerce keeps billing these readers, and PaywallProject\'s WooCommerce integration keeps their access in step with each renewal. Nothing in WooCommerce changes.', 'paywallproject' ), (string) $source['summary'] ),
			/* translators: %s: which Stripe account and mode is read. */
			'stripe' => sprintf( __( '%s Canceled subscriptions are left out. Each price is a plan you match to a level; a price a level already uses is matched for you. Readers who also have an account on this site are matched by email.', 'paywallproject' ), (string) $source['summary'] ),
			'ghost' => __( 'In Ghost, go to Settings → Advanced → Integrations → Add custom integration, then copy its Admin API URL and Admin API key here. Paid, complimentary, and gift members are read; free members are left out. Paid members\' Stripe subscriptions are linked when PaywallProject uses the same Stripe account as Ghost.', 'paywallproject' ),
			'memberful' => __( 'In Memberful, go to Settings → Custom applications, add one, and copy its API key here. Memberful bills readers itself, so there is nothing in Stripe to take over: readers keep their end date, are marked to subscribe again here, and get the renewal reminder before it.', 'paywallproject' ),
			default => (string) $source['summary'],
		};
		return array(
			'id'        => $id,
			'label'     => $label,
			'kind'      => (string) $source['kind'],
			'members'   => $source['members'],
			'about'     => $about,
			'warning'   => (string) $source['warning'],
			'connected' => (bool) $source['connected'],
			'urlLabel'  => 'ghost' === $id ? __( 'Admin API URL', 'paywallproject' ) : __( 'Memberful account address', 'paywallproject' ),
			'urlHint'   => 'ghost' === $id ? 'https://yoursite.ghost.io' : 'yoursite.memberful.com',
			'extras'    => isset( $source['extras'] ) && is_array( $source['extras'] ) ? array_map( 'intval', $source['extras'] ) : null,
		);
	}

	/**
	 * Labels and help for each source platform. Their column rules live in
	 * the script, keyed by ID.
	 *
	 * @return list<array{id:string,label:string,help:string}>
	 */
	private static function presets(): array {
		return array(
			array(
				'id'    => 'paywallproject',
				'label' => __( 'PaywallProject CSV (the sample file\'s columns)', 'paywallproject' ),
				'help'  => __( 'A file with PaywallProject\'s import columns, such as the sample CSV on the Tools page.', 'paywallproject' ),
			),
			array(
				'id'    => 'stripe',
				'label' => __( 'Stripe only (Payment Links, Checkout, or the Dashboard)', 'paywallproject' ),
				'help'  => __( 'Export from Stripe Dashboard → Billing → Subscriptions → Export. Choose all columns and the UTC time zone.', 'paywallproject' ),
			),
			array(
				'id'    => 'memberpress',
				'label' => 'MemberPress',
				'help'  => __( 'Export from MemberPress → Subscriptions. On the Recurring tab, use the export link at the bottom of the table that exports every page.', 'paywallproject' ),
			),
			array(
				'id'    => 'pmpro',
				'label' => 'Paid Memberships Pro',
				'help'  => __( 'Export from Memberships → Members → Export to CSV. Its file has no Stripe customer IDs, so add your Stripe subscriptions export too.', 'paywallproject' ),
			),
			array(
				'id'    => 'rcp',
				'label' => 'Restrict Content Pro (Kadence Memberships)',
				'help'  => __( 'Export from Restrict → Tools → Export. Choose Memberships, then each status you want.', 'paywallproject' ),
			),
			array(
				'id'    => 'leaky',
				'label' => __( 'Leaky Paywall (on another site)', 'paywallproject' ),
				'help'  => __( 'Leaky Paywall on this site is read directly: choose "Leaky Paywall on this site" above. For another site, export from Leaky Paywall → Reporting Tool.', 'paywallproject' ),
			),
			array(
				'id'    => 'woosubs',
				'label' => 'WooCommerce Subscriptions',
				'help'  => __( 'Export with WooCommerce\'s "Subscriptions Importer and Exporter": Tools → Export Subscriptions. WooCommerce stays in charge of billing.', 'paywallproject' ),
			),
			array(
				'id'    => 'woomem',
				'label' => 'WooCommerce Memberships',
				'help'  => __( 'Export from WooCommerce → Memberships → Import / Export → Export to CSV.', 'paywallproject' ),
			),
			array(
				'id'    => 'memberful',
				'label' => 'Memberful',
				'help'  => __( 'Export from Members → Actions → Export CSV. Memberful has no Stripe subscriptions to take over, so readers keep their paid-up end date.', 'paywallproject' ),
			),
			array(
				'id'    => 'ghost',
				'label' => 'Ghost',
				'help'  => __( 'Export members.csv from Ghost Settings → Advanced → Import/Export. It has no end dates, so add your Stripe subscriptions export too.', 'paywallproject' ),
			),
			array(
				'id'    => 'substack',
				'label' => 'Substack',
				'help'  => __( 'Substack has no API for paid subscribers, so its export file is the way in: Subscribers → All subscribers → Export, all columns. Add your Stripe subscriptions export too, for plans, end dates, and subscription IDs. A Substack file is recognised when you add it.', 'paywallproject' ),
			),
			array(
				'id'    => 'other',
				'label' => __( 'Another platform (match columns yourself)', 'paywallproject' ),
				'help'  => __( 'Any CSV with one row per reader. Check the column matches under More options.', 'paywallproject' ),
			),
		);
	}

	/**
	 * Every string the script shows.
	 *
	 * @return array<string,mixed>
	 */
	private static function strings(): array {
		return array(
			'fields'            => array(
				'email'                => __( 'Email (required)', 'paywallproject' ),
				'first_name'           => __( 'First name', 'paywallproject' ),
				'last_name'            => __( 'Last name', 'paywallproject' ),
				'full_name'            => __( 'Full name (split into first and last)', 'paywallproject' ),
				'plan'                 => __( 'Plan (matched to a level later)', 'paywallproject' ),
				'status'               => __( 'Status (matched later)', 'paywallproject' ),
				'expires'              => __( 'End date or next renewal', 'paywallproject' ),
				'expires_alt'          => __( 'End date, if the first is empty', 'paywallproject' ),
				'customer_id'          => __( 'Stripe customer ID (cus_)', 'paywallproject' ),
				'subscription_id'      => __( 'Subscription ID', 'paywallproject' ),
				'gateway_raw'          => __( 'Old payment method', 'paywallproject' ),
				'phone'                => __( 'Phone', 'paywallproject' ),
				'shipping_name'        => __( 'Shipping name', 'paywallproject' ),
				'shipping_line1'       => __( 'Address line 1', 'paywallproject' ),
				'shipping_line2'       => __( 'Address line 2', 'paywallproject' ),
				'shipping_city'        => __( 'City', 'paywallproject' ),
				'shipping_state'       => __( 'State', 'paywallproject' ),
				'shipping_postal_code' => __( 'Postal code', 'paywallproject' ),
				'shipping_country'     => __( 'Country', 'paywallproject' ),
				'old_id'               => __( 'Old member ID (shown in the report)', 'paywallproject' ),
			),
			'statuses'          => array(
				'active'               => __( 'Active', 'paywallproject' ),
				'trialing'             => __( 'Trialing', 'paywallproject' ),
				'pending_cancel'       => __( 'Set to cancel (access until end date)', 'paywallproject' ),
				'past_due'             => __( 'Past due (no access)', 'paywallproject' ),
				'canceled'             => __( 'Canceled (access until end date)', 'paywallproject' ),
				'expired'              => __( 'Expired (no access)', 'paywallproject' ),
				'pending_confirmation' => __( 'Pending confirmation (no access)', 'paywallproject' ),
				'skip'                 => __( 'Leave out', 'paywallproject' ),
			),
			'actions'           => array(
				'create'  => __( 'Create', 'paywallproject' ),
				'update'  => __( 'Update', 'paywallproject' ),
				'skip'    => __( 'Skip', 'paywallproject' ),
				'created' => __( 'Created', 'paywallproject' ),
				'updated' => __( 'Updated', 'paywallproject' ),
				'skipped' => __( 'Skipped', 'paywallproject' ),
			),
			'notInFile'         => __( '— not in my file —', 'paywallproject' ),
			'leaveOut'          => __( 'Leave out', 'paywallproject' ),
			'noPlan'            => __( '(no plan)', 'paywallproject' ),
			'emptyStatus'       => __( '(empty)', 'paywallproject' ),
			/* translators: %s: Stripe subscription status. */
			'stripePrefix'      => __( 'Stripe: %s', 'paywallproject' ),
			'optional'          => __( '(optional)', 'paywallproject' ),
			'recommended'       => __( '(recommended)', 'paywallproject' ),
			'stripeWhyRec'      => __( 'Your platform\'s file is missing some Stripe details. Add the Stripe export from the same Stripe account to fill in each reader\'s customer ID, subscription ID, status, and period end, matched by subscription ID, customer ID, or email.', 'paywallproject' ),
			'stripeWhyOpt'      => __( 'If your readers pay through Stripe, the Stripe export fills in missing Stripe IDs and gives the newest status and period end.', 'paywallproject' ),
			/* translators: 1: file name, 2: rows, 3: columns. */
			'fileRead'          => __( '%1$s: %2$d rows, %3$d columns', 'paywallproject' ),
			'fileEmpty'         => __( 'That file looks empty.', 'paywallproject' ),
			/* translators: 1: file name, 2: subscriptions. */
			'stripeRead'        => __( '%1$s: %2$d Stripe subscriptions', 'paywallproject' ),
			/* translators: %s: file name. */
			'stripeNone'        => __( '%s: no Stripe subscription IDs (sub_…) in an "id" column. Is this the subscriptions export?', 'paywallproject' ),
			/* translators: %d: matched columns. */
			'colsFound'         => __( '%d columns matched.', 'paywallproject' ),
			/* translators: %s: missing fields. */
			'colsMissing'       => __( 'Missing: %s.', 'paywallproject' ),
			'noPlans'           => __( 'No plans to match. Check the Plan column match, and that not every status is set to "Leave out".', 'paywallproject' ),
			'statCreate'        => __( 'new accounts', 'paywallproject' ),
			'statUpdate'        => __( 'accounts updated', 'paywallproject' ),
			'statSkip'          => __( 'rows skipped', 'paywallproject' ),
			'statWarn'          => __( 'warnings', 'paywallproject' ),
			'statCreated'       => __( 'created', 'paywallproject' ),
			'statUpdated'       => __( 'updated', 'paywallproject' ),
			'statSkipped'       => __( 'skipped', 'paywallproject' ),
			/* translators: %d: rows. */
			'msgNoLevel'        => __( 'Left out because their plan is set to "Leave out" under Match plans to levels: %d.', 'paywallproject' ),
			/* translators: %d: rows. */
			'msgSkipped'        => __( 'Left out because of your choices under Match statuses: %d.', 'paywallproject' ),
			/* translators: %d: rows. */
			'msgDupes'          => __( 'Extra rows merged into an email already in the file: %d. The row with the best status and latest end date is kept.', 'paywallproject' ),
			/* translators: %d: rows. */
			'msgNoEmail'        => __( 'Left out because they have no valid email: %d.', 'paywallproject' ),
			/* translators: %d: dates. */
			'msgUsDate'         => __( 'Dates written like 03/04/2026, read as month/day/year: %d.', 'paywallproject' ),
			/* translators: %d: dates. */
			'msgBadDate'        => __( 'End dates that could not be read and were left empty: %d.', 'paywallproject' ),
			/* translators: %d: readers. */
			'msgMatched'        => __( 'Readers matched to your Stripe export: %d.', 'paywallproject' ),
			/* translators: %d: readers. */
			'msgNonStripe'      => __( 'Readers who paid with something other than Stripe, such as PayPal: %d. They are imported with their end date, no billing, and a mark to subscribe again here, so the renewal reminder reaches them before that date. Cancel their old recurring payments.', 'paywallproject' ),
			/* translators: %d: readers. */
			'msgResub'          => __( 'Readers whose old system keeps the billing: %d. They keep access until their end date and are marked to subscribe again here, so the renewal reminder reaches them before then. Stop their old renewals so nobody is charged twice.', 'paywallproject' ),
			'fileTitle'         => __( 'Add your export file', 'paywallproject' ),
			/* translators: %s: platform, such as MemberPress. */
			'readTitle'         => __( 'Read your readers from %s', 'paywallproject' ),
			'groupDirect'       => __( 'Read directly, no export file', 'paywallproject' ),
			'groupFile'         => __( 'Upload an export file', 'paywallproject' ),
			/* translators: 1: plugin, 2: members. */
			'directSite'        => __( '%1$s on this site (%2$d members)', 'paywallproject' ),
			'directStripe'      => __( 'Your connected Stripe account', 'paywallproject' ),
			/* translators: %s: Ghost or Memberful. */
			'directKey'         => __( '%s (with an API key)', 'paywallproject' ),
			/* translators: %s: list of plugins and member counts. */
			'foundIntro'        => __( 'Found on this site: %s. You can read them directly, with no export file.', 'paywallproject' ),
			/* translators: 1: plugin, 2: members. */
			'foundItem'         => __( '%1$s (%2$d members)', 'paywallproject' ),
			/* translators: %s: plugin. */
			'foundHelp'         => __( '%s\'s data is on this site, so no export file is needed.', 'paywallproject' ),
			'readMembers'       => __( 'Read members', 'paywallproject' ),
			'readStripe'        => __( 'Read subscriptions', 'paywallproject' ),
			'readAgain'         => __( 'Read again', 'paywallproject' ),
			'reading'           => __( 'Reading…', 'paywallproject' ),
			/* translators: 1: read so far, 2: all. */
			'readProgress'      => __( 'Read %1$d of %2$d…', 'paywallproject' ),
			/* translators: %d: read so far. */
			'readSoFar'         => __( 'Read %d so far…', 'paywallproject' ),
			/* translators: 1: readers, 2: platform. */
			'readDone'          => __( 'Read %1$d readers from %2$s.', 'paywallproject' ),
			/* translators: %s: platform. */
			'readNone'          => __( '%s has no readers to import.', 'paywallproject' ),
			'connecting'        => __( 'Checking the key…', 'paywallproject' ),
			'forgotten'         => __( 'The key is forgotten. Paste it again to read more.', 'paywallproject' ),
			/* translators: %s: platform, such as Substack. */
			'detectedUsed'      => __( 'It looks like a %s export, so those settings are used.', 'paywallproject' ),
			/* translators: %s: platform, such as Substack. */
			'detectedOther'     => __( 'It looks like a %s export. If it is, go back and choose that.', 'paywallproject' ),
			'msgNothing'        => __( 'Nothing to import yet. Match at least one plan to a level.', 'paywallproject' ),
			/* translators: %d: readers. */
			'previewHint'       => __( 'Readers to check: %d. Nothing is saved yet.', 'paywallproject' ),
			/* translators: 1: first row, 2: last row, 3: all rows. */
			'checking'          => __( 'Checking rows %1$d–%2$d of %3$d…', 'paywallproject' ),
			/* translators: 1: chunk, 2: chunks. */
			'importing'         => __( 'Importing part %1$d of %2$d…', 'paywallproject' ),
			'importNone'        => __( 'Every row is skipped, so there is nothing to import. The Notes column says why.', 'paywallproject' ),
			'doneNote'          => __( 'Nothing was charged or created in Stripe, and no email was sent. Download the report to keep a record, and fix any metadata the Notes column asks you to change in Stripe.', 'paywallproject' ),
			'partialNote'       => __( 'Some parts could not be imported. The rows in those parts are not saved. Preview the file again to import them; rows already imported come back as unchanged.', 'paywallproject' ),
			'filterAll'         => __( 'All rows', 'paywallproject' ),
			'filterWarn'        => __( 'Rows with warnings', 'paywallproject' ),
			/* translators: 1: shown rows, 2: all rows. */
			'rowsMore'          => __( 'Showing %1$d of %2$d rows. The report has every row.', 'paywallproject' ),
			/* translators: %s: error message. */
			'requestFailed'     => __( 'The request failed: %s', 'paywallproject' ),
			'networkError'      => __( 'The site did not answer. Check your connection and try again.', 'paywallproject' ),
			'retry'             => __( 'Try again', 'paywallproject' ),
			'none'              => __( '—', 'paywallproject' ),
			/* translators: %s: Stripe subscription status. */
			'stripeStatus'      => __( 'subscription %s', 'paywallproject' ),
			'stripeCustomer'    => __( 'customer only', 'paywallproject' ),
			'stripeUnchecked'   => __( 'not checked', 'paywallproject' ),
			'lpLoading'         => __( 'Comparing settings…', 'paywallproject' ),
			'lpSame'            => __( 'Leaky Paywall\'s settings already match yours, so nothing would change.', 'paywallproject' ),
			/* translators: %d: settings changed. */
			'lpApplied'         => __( 'Done: %d settings now match Leaky Paywall. Your previous settings are saved.', 'paywallproject' ),
			/* translators: %s: date and time. */
			'lpBackup'          => __( 'Leaky Paywall\'s settings were brought over on %s. Your previous settings are saved.', 'paywallproject' ),
			/* translators: %d: settings put back. */
			'lpUndone'          => __( 'Put back %d settings as they were before.', 'paywallproject' ),
			/* translators: %s: settings. */
			'lpKept'            => __( 'Left as you changed them since: %s.', 'paywallproject' ),
			/* translators: 1: group accounts, 2: payments. */
			'msgLpExtras'       => __( 'Leaky Paywall also has group accounts (%1$d) and payments (%2$d). After the readers are imported, each group whose owner was imported is recreated with its members (no email is sent), and the payments are added to Transactions. Both can run again without making copies.', 'paywallproject' ),
			'groupsWorking'     => __( 'Recreating group accounts…', 'paywallproject' ),
			/* translators: 1: payments so far, 2: all payments. */
			'paymentsWorking'   => __( 'Adding Leaky Paywall payments: %1$d of %2$d…', 'paywallproject' ),
			'statGroups'        => __( 'group accounts', 'paywallproject' ),
			'statMembers'       => __( 'group members attached', 'paywallproject' ),
			'statPayments'      => __( 'payments added', 'paywallproject' ),
			/* translators: %d: group accounts. */
			'msgGroupsSkipped'  => __( 'Group accounts not recreated: %d. Their owner wasn\'t imported, or the owner\'s Leaky Paywall level isn\'t matched to a level here.', 'paywallproject' ),
			/* translators: %s: error message. */
			'historyFailed'     => __( 'The readers were imported, but bringing over group accounts and payments stopped: %s Run the import again to finish; nothing is added twice.', 'paywallproject' ),
			'steps'             => array(
				'source'   => __( 'Choose source', 'paywallproject' ),
				'upload'   => __( 'Upload file', 'paywallproject' ),
				'read'     => __( 'Read data', 'paywallproject' ),
				'connect'  => __( 'Connect', 'paywallproject' ),
				'plans'    => __( 'Match plans', 'paywallproject' ),
				'statuses' => __( 'Match statuses', 'paywallproject' ),
				'lp'       => __( 'Settings', 'paywallproject' ),
				'review'   => __( 'Review', 'paywallproject' ),
				'confirm'  => __( 'Confirm', 'paywallproject' ),
			),
			/* translators: 1: this step, 2: all steps. */
			'stepOf'            => __( 'Step %1$d of %2$d', 'paywallproject' ),
			'stepDone'          => __( '(done)', 'paywallproject' ),
			/* translators: %s: the next step, such as "Match plans". */
			'nextTo'            => __( 'Next: %s', 'paywallproject' ),
			'needFile'          => __( 'Add your export file to continue.', 'paywallproject' ),
			'needRead'          => __( 'Read your readers to continue.', 'paywallproject' ),
			'needConnect'       => __( 'Connect with your API key to continue.', 'paywallproject' ),
			'needCheck'         => __( 'Tick the box above to turn on the button.', 'paywallproject' ),
			'needEmail'         => __( 'Match the Email column under More options to continue.', 'paywallproject' ),
			'reviewNote'        => __( 'Only the rows marked Create or Update will be written, exactly as shown here. This preview stays valid for 30 minutes.', 'paywallproject' ),
			'warnTitle'         => __( 'Check these first', 'paywallproject' ),
			'infoTitle'         => __( 'Good to know', 'paywallproject' ),
			/* translators: %s: why the row is skipped. */
			'skippedBecause'    => __( 'Skipped: %s', 'paywallproject' ),
			/* translators: %d: readers. */
			'msgUnchanged'      => __( 'Readers already up to date here, so nothing changes for them: %d.', 'paywallproject' ),
			/* translators: %d: more rows with the same warning. */
			'moreLike'          => __( '(%d more like this)', 'paywallproject' ),
			/* translators: %d: rows. */
			'rowsSummary'       => __( 'Show every row (%d)', 'paywallproject' ),
			'confirmCreate'     => array(
				/* translators: %d: new accounts. */
				_n( 'Create %d new reader account.', 'Create %d new reader accounts.', 1, 'paywallproject' ),
				/* translators: %d: new accounts. */
				_n( 'Create %d new reader account.', 'Create %d new reader accounts.', 2, 'paywallproject' ),
			),
			'confirmUpdate'     => array(
				/* translators: 1: accounts, 2: what changes, such as "level, status, end date". */
				_n( 'Update %1$d existing account: %2$s.', 'Update %1$d existing accounts: %2$s.', 1, 'paywallproject' ),
				/* translators: 1: accounts, 2: what changes, such as "level, status, end date". */
				_n( 'Update %1$d existing account: %2$s.', 'Update %1$d existing accounts: %2$s.', 2, 'paywallproject' ),
			),
			'confirmLink'       => array(
				/* translators: %d: Stripe subscriptions. */
				_n( 'Link %d Stripe subscription to its reader, so Stripe renewals keep their access going.', 'Link %d Stripe subscriptions to their readers, so Stripe renewals keep their access going.', 1, 'paywallproject' ),
				/* translators: %d: Stripe subscriptions. */
				_n( 'Link %d Stripe subscription to its reader, so Stripe renewals keep their access going.', 'Link %d Stripe subscriptions to their readers, so Stripe renewals keep their access going.', 2, 'paywallproject' ),
			),
			'importButton'      => array(
				/* translators: %d: readers. */
				_n( 'Import %d reader', 'Import %d readers', 1, 'paywallproject' ),
				/* translators: %d: readers. */
				_n( 'Import %d reader', 'Import %d readers', 2, 'paywallproject' ),
			),
			'changes'           => array(
				'level_id'        => __( 'level', 'paywallproject' ),
				'status'          => __( 'status', 'paywallproject' ),
				'expires'         => __( 'end date', 'paywallproject' ),
				'customer_id'     => __( 'Stripe customer ID', 'paywallproject' ),
				'subscription_id' => __( 'Stripe subscription ID', 'paywallproject' ),
				'gateway'         => __( 'payment method', 'paywallproject' ),
				'first_name'      => __( 'first name', 'paywallproject' ),
				'last_name'       => __( 'last name', 'paywallproject' ),
				'phone'           => __( 'phone', 'paywallproject' ),
				'shipping'        => __( 'shipping address', 'paywallproject' ),
				'resubscribe'     => __( 'subscribe-again mark', 'paywallproject' ),
			),
			'listJoin'          => _x( ', ', 'list separator', 'paywallproject' ),
			/* translators: %d: readers. */
			'confirmResub'      => __( 'Mark the readers whose old system keeps the billing (%d) to subscribe again here. Later, they get the usual renewal reminder email before their end date.', 'paywallproject' ),
			/* translators: 1: group accounts, 2: payments. */
			'confirmLpExtras'   => __( 'Recreate Leaky Paywall\'s group accounts (%1$d) and add its payments (%2$d) to Transactions.', 'paywallproject' ),
			/* translators: %d: settings that change. */
			'confirmLpSettings' => __( 'Replace your paywall settings with Leaky Paywall\'s (%d changes). A copy of your current settings is saved first, so you can undo it.', 'paywallproject' ),
			'wontCharge'        => __( 'Charge anyone, or create or change anything in Stripe.', 'paywallproject' ),
			'wontEmail'         => __( 'Send any email now.', 'paywallproject' ),
			/* translators: %s: the old platform, such as Paid Memberships Pro. */
			'wontOld'           => __( 'Change anything in %s.', 'paywallproject' ),
			'wontOldFile'       => __( 'Change anything on your old platform.', 'paywallproject' ),
			'wontSettings'      => __( 'Change your PaywallProject settings.', 'paywallproject' ),
			'confirmUndo'       => __( 'There\'s no one-click undo for imported readers. If you want a record first, download the preview report on the previous step.', 'paywallproject' ),
			'confirmCheck'      => __( 'I\'ve reviewed the preview and want to import.', 'paywallproject' ),
			'confirmCheckLp'    => __( 'I\'ve reviewed the changes and want to replace my settings.', 'paywallproject' ),
			'replaceButton'     => __( 'Replace my paywall settings', 'paywallproject' ),
			'settingsWorking'   => __( 'Replacing paywall settings…', 'paywallproject' ),
			/* translators: %s: error message. */
			'settingsFailed'    => __( 'Replacing the paywall settings stopped: %s Your settings were not changed.', 'paywallproject' ),
			'nextCheck'         => __( 'Open a few readers on the Subscribers page and check their level, status, and end date.', 'paywallproject' ),
			'nextTell'          => __( 'Tell your readers about the move: where to log in and manage their subscription. The import didn\'t email anyone.', 'paywallproject' ),
			/* translators: %d: readers. */
			'nextStop'          => __( 'Stop renewals in your old system for the readers marked to subscribe again (%d), so nobody pays twice.', 'paywallproject' ),
			/* translators: %d: readers. */
			'nextStripe'        => __( 'Fix the Stripe metadata the report lists (%d readers), so renewals reach the right account.', 'paywallproject' ),
			'nextKeep'          => __( 'Download the report and keep it as a record.', 'paywallproject' ),
			'reportHead'        => array( 'row', 'email', 'result', 'user_id', 'reason', 'message', 'warnings', 'stripe_action_needed', 'level_id', 'status', 'expires', 'customer_id', 'subscription_id', 'gateway' ),
		);
	}
}
