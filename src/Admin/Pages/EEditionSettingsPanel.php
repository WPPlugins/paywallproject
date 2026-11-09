<?php
/**
 * Settings → E-edition: protect PDFs that dFlip and other pages show.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\FormHandlers\EEditionBatchHandler;
use PaywallProjectAccess\Container;
use PaywallProjectAccess\EEdition\AccessPage;
use PaywallProjectAccess\EEdition\DflipBooks;
use PaywallProjectAccess\EEdition\Migrator;
use PaywallProjectAccess\EEdition\PrivateStorage;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\InlineAssets;
use PaywallProjectAccess\Support\Settings;

/**
 * Renders the E-edition tab inside the settings form.
 */
final class EEditionSettingsPanel {

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( private readonly Container $container ) {}

	/**
	 * Render the tab.
	 *
	 * @param Settings $settings Site settings.
	 */
	public function render( Settings $settings ): void {
		$enabled    = 1 === (int) $settings->get( 'e_edition_protect', 0 );
		$chosen     = array_map( 'intval', (array) $settings->get( 'e_edition_levels', array() ) );
		$allow_free = 1 === (int) $settings->get( 'e_edition_allow_free', 0 );
		$scope      = (string) $settings->get( 'e_edition_scope', 'dflip' );
		$levels     = $this->container->get( LevelRepository::class )->all();
		/** @var PrivateStorage $storage */
		$storage  = $this->container->get( PrivateStorage::class );
		$location = $storage->location();
		/** @var Migrator $migrator */
		$migrator  = $this->container->get( Migrator::class );
		$protected = count( $migrator->candidates( Migrator::OP_UNPROTECT, $scope ) );
		$dflip     = DflipBooks::active();
		?>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'Keep e-edition PDFs for subscribers. Protected PDFs move to a folder no web address reaches, and readers get them through PaywallProject, which checks their subscription on every request. Flipbooks keep working for subscribers; everyone else sees the paywall.', 'paywallproject' ); ?></p>

		<div class="ppaccess-form-row">
			<label for="e_edition_protect"><?php esc_html_e( 'Protect e-edition PDFs', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="e_edition_protect" name="e_edition_protect" value="1" <?php checked( $enabled ); ?>> <?php esc_html_e( 'Protect new PDFs as they are uploaded or added to a flipbook', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'Turning this off doesn’t make protected PDFs public. Use Unprotect below for that.', 'paywallproject' ); ?></p>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label for="e_edition_scope"><?php esc_html_e( 'Which PDFs', 'paywallproject' ); ?></label>
			<div>
				<select id="e_edition_scope" name="e_edition_scope">
					<option value="dflip" <?php selected( $scope, 'dflip' ); ?>><?php esc_html_e( 'PDFs used by dFlip flipbooks', 'paywallproject' ); ?></option>
					<option value="all" <?php selected( $scope, 'all' ); ?>><?php esc_html_e( 'Every PDF in the media library', 'paywallproject' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Keep the first choice if you post PDFs that must stay public, such as legal notices.', 'paywallproject' ); ?></p>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Who can read them', 'paywallproject' ); ?></label>
			<div>
				<?php foreach ( $levels as $level ) : ?>
					<label style="display:block;margin-bottom:4px"><input type="checkbox" name="e_edition_levels[]" value="<?php echo (int) $level->id; ?>" <?php checked( in_array( (int) $level->id, $chosen, true ) ); ?>> <?php echo esc_html( $level->name ); ?><?php echo $level->is_free() ? ' <span class="description">(' . esc_html__( 'free', 'paywallproject' ) . ')</span>' : ''; ?></label>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'Leave every box empty to let all paid levels in, including levels you add later. The subscription must be active.', 'paywallproject' ); ?></p>
				<label style="display:block;margin-top:8px"><input type="checkbox" name="e_edition_allow_free" value="1" <?php checked( $allow_free ); ?>> <?php esc_html_e( 'Also let any logged-in reader in, paid or not', 'paywallproject' ); ?></label>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Private folder', 'paywallproject' ); ?></label>
			<div data-ppaccess-ee-storage="<?php echo esc_attr( $location['mode'] ); ?>">
				<?php $this->render_storage( $location ); ?>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'dFlip', 'paywallproject' ); ?></label>
			<div>
				<span class="ppaccess-badge ppaccess-badge--<?php echo $dflip ? 'success' : 'neutral'; ?>"><?php echo esc_html( $dflip ? __( 'Active', 'paywallproject' ) : __( 'Not active', 'paywallproject' ) ); ?></span>
				<p class="description"><?php esc_html_e( 'Works with dFlip Lite and the full version: books whose source is a PDF from the media library, and [dflip] shortcodes with an id or a source. PDF links and File blocks in posts are protected too.', 'paywallproject' ); ?></p>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Existing PDFs', 'paywallproject' ); ?></label>
			<div data-ppaccess-ee-tool data-nonce="<?php echo esc_attr( wp_create_nonce( EEditionBatchHandler::ACTION ) ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
				<p>
					<?php
					/* translators: %d: number of protected PDFs. */
					echo esc_html( sprintf( _n( '%d PDF is protected.', '%d PDFs are protected.', $protected, 'paywallproject' ), $protected ) );
					?>
				</p>
				<p>
					<button type="button" class="ppaccess-button ppaccess-button--secondary" data-ppaccess-ee-run="protect"><?php esc_html_e( 'Protect existing PDFs', 'paywallproject' ); ?></button>
					<button type="button" class="button-link" data-ppaccess-ee-run="unprotect" data-confirm="<?php esc_attr_e( 'Move every protected PDF back to the public uploads folder? Anyone with the old links can then download them.', 'paywallproject' ); ?>"><?php esc_html_e( 'Unprotect all', 'paywallproject' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'Protect moves the PDFs chosen under "Which PDFs" (as currently saved) into the private folder, in small batches. It is safe to run again. Their old addresses then send readers to the access check. Every move is written to the audit log.', 'paywallproject' ); ?></p>
				<progress data-ppaccess-ee-progress value="0" max="1" hidden style="width:100%;max-width:420px"></progress>
				<p data-ppaccess-ee-status role="status" aria-live="polite"></p>
				<ul data-ppaccess-ee-errors style="color:#b32d2e"></ul>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Search engines', 'paywallproject' ); ?></label>
			<div>
				<p class="description"><?php esc_html_e( 'Protected PDFs are sent with "noindex", and crawlers get no copy, so they drop out of search over time.', 'paywallproject' ); ?></p>
				<div class="notice notice-info inline"><p>
					<?php esc_html_e( 'Google may already list your PDFs. To remove them sooner, ask for removal in Google Search Console with the old PDF addresses (prefix removal works for a whole uploads month, such as /wp-content/uploads/2026/02/).', 'paywallproject' ); ?>
					<a href="https://search.google.com/search-console/removals" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Search Console removals', 'paywallproject' ); ?></a>
				</p></div>
			</div>
		</div>
		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Limits', 'paywallproject' ); ?></label>
			<div><p class="description"><?php esc_html_e( 'A subscriber who can read a PDF can also save it and pass it on. This stops open links and search engines, not determined sharing. Pages that show a flipbook should not be served from a full-page cache, or one visitor’s view could be shown to another.', 'paywallproject' ); ?></p></div>
		</div>
		<?php
		$this->render_access_page( $settings );
		$this->render_script();
	}

	/**
	 * The "Access page" section: what a refused reader sees. Every field is
	 * empty by default and shows the built-in wording as its placeholder.
	 *
	 * @param Settings $settings Site settings.
	 */
	private function render_access_page( Settings $settings ): void {
		$defaults = AccessPage::default_text();
		$value    = static fn( string $key ): string => (string) $settings->get( 'e_edition_access_' . $key, '' );
		$cover    = 1 === (int) $settings->get( 'e_edition_access_show_cover', 1 );
		$text     = function ( string $key, string $label ) use ( $defaults, $value ): void {
			$id = 'e_edition_access_' . $key;
			?>
			<label for="<?php echo esc_attr( $id ); ?>" style="display:block;margin:8px 0 4px;font-weight:600"><?php echo esc_html( $label ); ?></label>
			<input type="text" class="regular-text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $value( $key ) ); ?>" placeholder="<?php echo esc_attr( $defaults[ $key ] ); ?>">
			<?php
		};
		$message = function ( string $key, string $label ) use ( $defaults, $value ): void {
			$id = 'e_edition_access_' . $key;
			?>
			<label for="<?php echo esc_attr( $id ); ?>" style="display:block;margin:8px 0 4px;font-weight:600"><?php echo esc_html( $label ); ?></label>
			<textarea class="large-text" rows="2" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $id ); ?>" placeholder="<?php echo esc_attr( $defaults[ $key ] ); ?>"><?php echo esc_textarea( $value( $key ) ); ?></textarea>
			<?php
		};
		$url = function ( string $key, string $label, string $hint ) use ( $value ): void {
			$id = 'e_edition_access_' . $key;
			?>
			<label for="<?php echo esc_attr( $id ); ?>" style="display:block;margin:8px 0 4px;font-weight:600"><?php echo esc_html( $label ); ?></label>
			<input type="url" class="regular-text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $value( $key ) ); ?>" placeholder="https://">
			<p class="description"><?php echo esc_html( $hint ); ?></p>
			<?php
		};
		?>
		<h2 id="ppaccess-ee-access-page" style="margin-top:32px"><?php esc_html_e( 'Access page', 'paywallproject' ); ?></h2>
		<p class="description" style="margin-bottom:16px"><?php esc_html_e( 'What readers see when they open a protected PDF they can’t read. Leave a field empty to use the default wording shown in grey. Messages may use links, bold, italics and line breaks.', 'paywallproject' ); ?></p>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Logged-out visitors', 'paywallproject' ); ?></label>
			<div>
				<?php
				$text( '401_heading', __( 'Headline', 'paywallproject' ) );
				$message( '401_message', __( 'Message', 'paywallproject' ) );
				?>
				<p><a href="<?php echo esc_url( AccessPage::preview_url( 401 ) ); ?>" target="_blank" rel="noopener" data-ppaccess-ee-preview="401"><?php esc_html_e( 'Preview (saved settings)', 'paywallproject' ); ?></a></p>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Readers without access', 'paywallproject' ); ?></label>
			<div>
				<?php
				$text( '403_heading', __( 'Headline', 'paywallproject' ) );
				$message( '403_message', __( 'Message', 'paywallproject' ) );
				?>
				<p><a href="<?php echo esc_url( AccessPage::preview_url( 403 ) ); ?>" target="_blank" rel="noopener" data-ppaccess-ee-preview="403"><?php esc_html_e( 'Preview (saved settings)', 'paywallproject' ); ?></a></p>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Button labels', 'paywallproject' ); ?></label>
			<div>
				<?php
				$text( 'subscribe_label', __( 'Subscribe', 'paywallproject' ) );
				$text( 'login_label', __( 'Log in', 'paywallproject' ) );
				$text( 'upgrade_label', __( 'Upgrade', 'paywallproject' ) );
				$text( 'back_label', __( 'Back to the site', 'paywallproject' ) );
				?>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label><?php esc_html_e( 'Button links', 'paywallproject' ); ?></label>
			<div>
				<?php
				$url( 'subscribe_url', __( 'Subscribe link', 'paywallproject' ), __( 'Empty: the subscribe page set under Pages.', 'paywallproject' ) );
				$url( 'upgrade_url', __( 'Upgrade link', 'paywallproject' ), __( 'Empty: the paywall’s upgrade link, or the subscribe page.', 'paywallproject' ) );
				?>
			</div>
		</div>

		<div class="ppaccess-form-row">
			<label for="e_edition_access_show_cover"><?php esc_html_e( 'Issue cover', 'paywallproject' ); ?></label>
			<div>
				<label><input type="checkbox" id="e_edition_access_show_cover" name="e_edition_access_show_cover" value="1" <?php checked( $cover ); ?>> <?php esc_html_e( 'Show the issue cover', 'paywallproject' ); ?></label>
			</div>
		</div>
		<?php
	}

	/**
	 * Say where protected PDFs are kept, and warn when it can be reached.
	 *
	 * @param array{root:string, mode:string} $location Storage location.
	 */
	private function render_storage( array $location ): void {
		if ( PrivateStorage::MODE_FALLBACK === $location['mode'] ) {
			?>
			<span class="ppaccess-badge ppaccess-badge--neutral"><?php esc_html_e( 'Less safe: inside wp-content', 'paywallproject' ); ?></span>
			<p><code><?php echo esc_html( $location['root'] ); ?></code></p>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'The folder above your WordPress folder isn’t writable, so PDFs go to a randomly named folder inside wp-content. Its name is hard to guess, but anyone who learns it can download the PDFs, and .htaccess rules don’t apply on nginx. To fix it, ask your host to create a writable folder outside the web root and add this line to wp-config.php:', 'paywallproject' ); ?></p>
			<p><code>define( 'PPACCESS_PRIVATE_DIR', '/path/outside/web/root/ppaccess-private' );</code></p>
			<p><?php esc_html_e( 'Then unprotect all PDFs, save, and protect them again, so they move to the new folder.', 'paywallproject' ); ?></p></div>
			<?php
			return;
		}
		$label = PrivateStorage::MODE_CONSTANT === $location['mode'] ? __( 'Set in wp-config.php or by a filter', 'paywallproject' ) : __( 'Outside the web root', 'paywallproject' );
		?>
		<span class="ppaccess-badge ppaccess-badge--success"><?php echo esc_html( $label ); ?></span>
		<p><code><?php echo esc_html( $location['root'] ); ?></code></p>
		<p class="description"><?php esc_html_e( 'No web address leads here, so the PDFs can only be reached through PaywallProject.', 'paywallproject' ); ?></p>
		<?php
	}

	/**
	 * The batch runner for the Protect and Unprotect buttons.
	 */
	private function render_script(): void {
		InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
			var tool = document.querySelector('[data-ppaccess-ee-tool]');
			if (!tool) { return; }
			var bar = tool.querySelector('[data-ppaccess-ee-progress]');
			var status = tool.querySelector('[data-ppaccess-ee-status]');
			var errors = tool.querySelector('[data-ppaccess-ee-errors]');
			var buttons = tool.querySelectorAll('[data-ppaccess-ee-run]');
			var scope = document.getElementById('e_edition_scope');
			var savedScope = scope ? scope.querySelector('option[selected]') : null;
			var i18n = __PPACCESS_I18N__;
			function fill(template, values) {
				return template.replace(/%(\d)\$d/g, function (m, n) { return String(values[n - 1]); });
			}

			function run(op, after, changed, skipped) {
				var body = new URLSearchParams();
				body.set('action', 'ppaccess_e_edition_batch');
				body.set('_ajax_nonce', tool.dataset.nonce);
				body.set('op', op);
				body.set('scope', savedScope ? savedScope.value : 'dflip');
				body.set('after', String(after));
				return fetch(tool.dataset.ajax, { method: 'POST', credentials: 'same-origin', body: body })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						if (!res || !res.success) { throw new Error(res && res.data && res.data.message ? res.data.message : i18n.failed); }
						var d = res.data;
						changed += d.changed; skipped += d.skipped;
						(d.errors || []).forEach(function (msg) {
							var li = document.createElement('li'); li.textContent = msg; errors.appendChild(li);
						});
						bar.max = Math.max(1, d.total);
						bar.value = Math.min(d.total, changed + skipped + errors.children.length);
						status.textContent = fill(op === 'protect' ? i18n.protect : i18n.unprotect, [changed, skipped, errors.children.length, d.total]);
						if (d.done) { return { changed: changed, skipped: skipped }; }
						return run(op, d.next, changed, skipped);
					});
			}

			buttons.forEach(function (button) {
				button.addEventListener('click', function () {
					var op = button.dataset.ppaccessEeRun;
					if (button.dataset.confirm && !window.confirm(button.dataset.confirm)) { return; }
					buttons.forEach(function (b) { b.disabled = true; });
					errors.textContent = '';
					bar.hidden = false; bar.value = 0;
					status.textContent = i18n.working;
					run(op, 0, 0, 0).then(function () {
						status.textContent += ' ' + i18n.done;
						status.dataset.done = op;
					}).catch(function (e) {
						status.textContent = i18n.stopped.replace('%s', e.message);
					}).finally(function () {
						buttons.forEach(function (b) { b.disabled = false; });
					});
				});
			});
		})();
		PPACCESS_JS,
			array(),
			array(
				'__PPACCESS_I18N__' => array(
					'failed'    => __( 'Request failed', 'paywallproject' ),
					/* translators: 1: PDFs protected now, 2: PDFs already protected, 3: PDFs that failed, 4: total PDFs */
					'protect'   => __( 'Protected %1$d, already done %2$d, failed %3$d of %4$d.', 'paywallproject' ),
					/* translators: 1: PDFs unprotected now, 2: PDFs already unprotected, 3: PDFs that failed, 4: total PDFs */
					'unprotect' => __( 'Unprotected %1$d, already done %2$d, failed %3$d of %4$d.', 'paywallproject' ),
					'working'   => __( 'Working…', 'paywallproject' ),
					'done'      => __( 'Done.', 'paywallproject' ),
					/* translators: %s: error message */
					'stopped'   => __( 'Stopped: %s', 'paywallproject' ),
				),
			)
		);
	}
}
