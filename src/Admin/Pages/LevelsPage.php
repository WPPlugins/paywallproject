<?php
/**
 * Levels page — list, create, edit.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\ArticleGifts\ArticleGiftScope;
use PaywallProjectAccess\Domain\Level;
use PaywallProjectAccess\Emails\EmailService;
use PaywallProjectAccess\Subscriptions\FormFields;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\CurrencyFormatter;
use PaywallProjectAccess\Support\Settings;

/**
 * Subscription levels admin page.
 *
 * @package PaywallProjectAccess
 */
final class LevelsPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-levels';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Subscription levels';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Define the plans readers can subscribe to — pricing, billing intervals, and access rules.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( (string) $_GET['action'] ) ) : '';
		$id     = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		// phpcs:enable

		/** @var LevelRepository $repo */
		$repo = $this->container->get( LevelRepository::class );

		if ( in_array( $action, array( 'edit', 'new' ), true ) ) {
			$level = 'edit' === $action ? $repo->find( $id ) : null;
			$this->render_form( $level );
			return;
		}

		$this->render_list( $repo );
	}

	/**
	 * Renders the levels list.
	 *
	 * @param LevelRepository $repo Level repository.
	 * @return void
	 */
	private function render_list( LevelRepository $repo ): void {
		// The level behind an extra that opens content is managed in Extras.
		$levels = array_values( array_filter( $repo->all(), static fn( Level $level ): bool => ! $level->addon ) );
			/** @var Settings $settings */
			$settings = $this->container->get( Settings::class );
			/** @var CurrencyFormatter $formatter */
			$formatter      = $this->container->get( CurrencyFormatter::class );
			$subscribe_page = (int) $settings->get( 'page_for_subscribe', 0 );
		$base_url           = $subscribe_page ? (string) get_permalink( $subscribe_page ) : '';
		$add_level_url      = add_query_arg(
			array(
				'page'   => $this->slug,
				'action' => 'new',
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="ppaccess-table-toolbar">
			<a class="ppaccess-button" href="<?php echo esc_url( $add_level_url ); ?>">
				<?php esc_html_e( 'Add level', 'paywallproject' ); ?>
			</a>
		</div>
		<?php \PaywallProjectAccess\Gateways\AuthorizeNet\UnsupportedLevels::render_notice( $repo->all(), $settings ); ?>
		<?php if ( '' === $base_url && ! empty( $levels ) ) : ?>
			<div class="notice notice-warning inline" style="margin-bottom:12px">
				<p>
					<?php
					printf(
						/* translators: %s: Settings link. */
						esc_html__( 'Set a Subscribe page in %s to enable direct subscribe links for each level.', 'paywallproject' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=ppaccess-settings&tab=general' ) ) . '">' . esc_html__( 'Settings → General', 'paywallproject' ) . '</a>'
					);
					?>
				</p>
			</div>
		<?php endif; ?>
		<?php if ( empty( $levels ) ) : ?>
			<div class="ppaccess-card ppaccess-empty">
				<h2><?php esc_html_e( 'No levels yet', 'paywallproject' ); ?></h2>
				<p><?php esc_html_e( 'Create your first subscription level to start gating content.', 'paywallproject' ); ?></p>
			</div>
		<?php else : ?>
			<table class="wp-list-table widefat fixed striped ppaccess-levels-table" id="ppaccess-levels-sortable">
				<thead>
					<tr>
						<th class="ppaccess-levels-order-column" style="width:32px"></th>
						<th class="ppaccess-levels-id-column" style="width:64px"><?php esc_html_e( 'ID', 'paywallproject' ); ?></th>
						<th class="ppaccess-levels-name-column"><?php esc_html_e( 'Name', 'paywallproject' ); ?></th>
						<th class="ppaccess-levels-price-column"><?php esc_html_e( 'Price', 'paywallproject' ); ?></th>
						<th class="ppaccess-levels-interval-column"><?php esc_html_e( 'Interval', 'paywallproject' ); ?></th>
						<th class="ppaccess-levels-trial-column"><?php esc_html_e( 'Trial', 'paywallproject' ); ?></th>
						<th class="ppaccess-levels-direct-link-column"><?php esc_html_e( 'Direct link', 'paywallproject' ); ?></th>
						<th class="ppaccess-levels-actions-column"><?php esc_html_e( 'Actions', 'paywallproject' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $levels as $level ) : ?>
						<?php
						$edit_url   = add_query_arg(
							array(
								'page'   => $this->slug,
								'action' => 'edit',
								'id'     => $level->id,
							),
							admin_url( 'admin.php' )
						);
						$direct_url = '' !== $base_url
							? add_query_arg( 'ppaccess_level', (string) $level->slug, $base_url )
							: '';
						?>
						<tr data-level-id="<?php echo (int) $level->id; ?>">
							<td class="ppaccess-drag-handle" style="cursor:grab;text-align:center;color:#999" title="<?php esc_attr_e( 'Drag to reorder', 'paywallproject' ); ?>">&#9776;</td>
							<td class="ppaccess-levels-id-column" style="white-space:nowrap;color:#6b7280"><?php echo (int) $level->id; ?></td>
							<td>
								<strong><a href="<?php echo esc_url( $edit_url ); ?>" class="row-title"><?php echo esc_html( $level->name ); ?></a></strong>
								<?php if ( $level->addon ) : ?>
									<span class="ppaccess-badge ppaccess-badge--addon"><?php esc_html_e( 'Add-on', 'paywallproject' ); ?></span>
								<?php endif; ?>
								<br><span class="ppaccess-muted">/<?php echo esc_html( $level->slug ); ?></span>
							</td>
								<td><?php echo esc_html( $formatter->format( $level->price, $level->currency ) . ' ' . $level->currency ); ?></td>
							<td><?php echo esc_html( $this->format_interval( $level ) ); ?></td>
							<td><?php echo esc_html( $this->format_trial( $level ) ); ?></td>
							<td>
								<?php if ( '' !== $direct_url ) : ?>
									<div class="ppaccess-direct-link-cell">
										<textarea
											readonly
											rows="3"
											class="large-text code"
											onfocus="this.select()"
											data-ppaccess-direct-link
										><?php echo esc_textarea( $direct_url ); ?></textarea>
										<button
											type="button"
											class="button button-small ppaccess-copy-link"
											data-ppaccess-copy-link
											data-copy-label="<?php esc_attr_e( 'Copy link', 'paywallproject' ); ?>"
											data-copied-label="<?php esc_attr_e( 'Copied', 'paywallproject' ); ?>"
											aria-label="<?php esc_attr_e( 'Copy direct subscribe link', 'paywallproject' ); ?>"
										><?php esc_html_e( 'Copy link', 'paywallproject' ); ?></button>
									</div>
								<?php else : ?>
									<span class="ppaccess-muted">—</span>
								<?php endif; ?>
							</td>
							<td>
								<a class="button button-small" href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'paywallproject' ); ?></a>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
									<?php wp_nonce_field( 'ppaccess_delete_level' ); ?>
									<input type="hidden" name="action" value="ppaccess_delete_level">
									<input type="hidden" name="id" value="<?php echo (int) $level->id; ?>">
									<button class="button button-small button-link-delete" type="submit" onclick="return confirm('<?php esc_attr_e( 'Delete this level?', 'paywallproject' ); ?>')"><?php esc_html_e( 'Delete', 'paywallproject' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
		jQuery(function($){
			var $tbody = $('#ppaccess-levels-sortable tbody');
			$tbody.sortable({
				handle: '.ppaccess-drag-handle',
				axis: 'y',
				placeholder: 'ppaccess-sort-placeholder',
				helper: function(e, tr){
					var $originals = tr.children();
					var $helper = tr.clone();
					$helper.children().each(function(i){ $(this).width($originals.eq(i).width()); });
					return $helper;
				},
				update: function(){
					var order = [];
					$tbody.find('tr[data-level-id]').each(function(){
						order.push(parseInt($(this).data('level-id'), 10));
					});
					$.ajax({
						url: __PPACCESS_REST_URL__,
						method: 'POST',
						contentType: 'application/json',
						data: JSON.stringify({ order: order }),
						beforeSend: function(xhr){ xhr.setRequestHeader('X-WP-Nonce', __PPACCESS_NONCE__); }
					}).fail(function(){ alert(__PPACCESS_SAVE_FAILED__); });
				}
			});
			$tbody.disableSelection();
		});
		PPACCESS_JS,
				array( 'jquery', 'jquery-ui-sortable' ),
				array(
					'__PPACCESS_REST_URL__'    => rest_url( 'ppaccess/v1/admin/levels/reorder' ),
					'__PPACCESS_NONCE__'       => wp_create_nonce( 'wp_rest' ),
					'__PPACCESS_SAVE_FAILED__' => __( 'Could not save level order.', 'paywallproject' ),
				)
			);
			?>
			<?php \PaywallProjectAccess\Support\InlineAssets::style( '#ppaccess-levels-sortable .ppaccess-sort-placeholder { height: 40px; background: #f0f4ff; }' ); ?>
		<?php endif; ?>
		<?php
	}

	/**
	 * Renders the level create/edit form.
	 *
	 * @param \PaywallProjectAccess\Domain\Level|null $level Existing level, or null for new.
	 * @return void
	 */
	private function render_form( ?\PaywallProjectAccess\Domain\Level $level ): void {
		$is_edit = $level instanceof \PaywallProjectAccess\Domain\Level;
		/** @var Settings $settings */
		$settings         = $this->container->get( Settings::class );
		$default_currency = CurrencyFormatter::supported_currency_or_default( $settings->get( 'currency', 'USD' ) );
		$current_currency = $is_edit ? CurrencyFormatter::normalize_currency_code( $level->currency ) : $default_currency;
		?>
		<h2 style="margin:0 0 16px;font-size:18px;font-weight:600;color:var(--ppaccess-text)"><?php echo $is_edit ? esc_html__( 'Edit level', 'paywallproject' ) : esc_html__( 'New level', 'paywallproject' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" novalidate>
			<?php wp_nonce_field( 'ppaccess_save_level' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_level">
			<?php if ( $is_edit ) : ?>
				<input type="hidden" name="id" value="<?php echo (int) $level->id; ?>">
			<?php endif; ?>

			<?php $this->open_section( __( 'Basic info', 'paywallproject' ) ); ?>
			<div class="ppaccess-form-row">
				<label for="name"><?php esc_html_e( 'Name', 'paywallproject' ); ?></label>
				<div><input id="name" name="name" type="text" class="regular-text" required value="<?php echo $is_edit ? esc_attr( $level->name ) : ''; ?>"></div>
			</div>
			<div class="ppaccess-form-row">
				<label for="description"><?php esc_html_e( 'Description', 'paywallproject' ); ?></label>
				<div><textarea id="description" name="description" rows="3" class="large-text"><?php echo $is_edit ? esc_textarea( $level->description ) : ''; ?></textarea></div>
			</div>
			<div class="ppaccess-form-row">
				<label for="subscribe_button_label"><?php esc_html_e( 'CTA Button', 'paywallproject' ); ?></label>
				<div>
					<input id="subscribe_button_label" name="subscribe_button_label" type="text" class="regular-text" maxlength="190" value="<?php echo $is_edit ? esc_attr( $level->subscribe_button_label ) : ''; ?>" placeholder="<?php esc_attr_e( 'Subscribe', 'paywallproject' ); ?>">
					<p class="description"><?php esc_html_e( 'Text shown on this level’s button in the subscribe grid. Leave blank to use the default “Subscribe”.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php $this->close_section(); ?>

			<?php $this->open_section( __( 'Pricing', 'paywallproject' ) ); ?>
			<div class="ppaccess-form-row">
				<label for="payment_type"><?php esc_html_e( 'Payment type', 'paywallproject' ); ?></label>
				<div>
					<?php
					if ( $is_edit ) {
						if ( $level->custom_amount_enabled ) {
							$current_type = 'custom_amount';
						} elseif ( $level->price <= 0 && ! $level->recurring ) {
							$current_type = 'free';
						} elseif ( $level->recurring ) {
							$current_type = 'recurring';
						} else {
							$current_type = 'one_time';
						}
					} else {
						$current_type = 'recurring';
					}
					?>
					<select id="payment_type" name="payment_type" data-ppaccess-payment-type>
						<option value="free" <?php selected( $current_type, 'free' ); ?>><?php esc_html_e( 'Free (account required)', 'paywallproject' ); ?></option>
						<option value="one_time" <?php selected( $current_type, 'one_time' ); ?>><?php esc_html_e( 'One-time payment', 'paywallproject' ); ?></option>
						<option value="recurring" <?php selected( $current_type, 'recurring' ); ?>><?php esc_html_e( 'Recurring subscription', 'paywallproject' ); ?></option>
						<option value="custom_amount" <?php selected( $current_type, 'custom_amount' ); ?>><?php esc_html_e( 'Pay what you want', 'paywallproject' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'Free levels skip Stripe — visitors register an account to claim access. Useful for email-gated free tiers.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row" data-ppaccess-priced-row>
				<label for="price"><?php esc_html_e( 'Price', 'paywallproject' ); ?></label>
				<div>
					<input id="price" name="price" type="number" step="0.01" min="0" value="<?php echo $is_edit ? esc_attr( (string) $level->price ) : '0'; ?>">
					<select name="currency">
						<?php foreach ( CurrencyFormatter::currencies() as $code => $data ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $current_currency, $code ); ?>><?php echo esc_html( $code ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>
			<div class="ppaccess-form-row" data-ppaccess-free-only style="display:none">
				<label><?php esc_html_e( 'Access duration', 'paywallproject' ); ?></label>
				<div>
					<?php
					$free_saved_count = $is_edit ? max( 0, (int) $level->interval_count ) : 0;
					$free_length_mode = ( $is_edit && $level->price <= 0 && ! $level->recurring && (int) $level->interval_count > 0 ) ? 'limited' : 'unlimited';
					?>
					<select name="free_access_duration_mode" data-ppaccess-free-length-mode style="vertical-align:middle">
						<option value="unlimited" <?php selected( 'unlimited', $free_length_mode ); ?>><?php esc_html_e( 'Unlimited / Never expires', 'paywallproject' ); ?></option>
						<option value="limited" <?php selected( 'limited', $free_length_mode ); ?>><?php esc_html_e( 'Expires after...', 'paywallproject' ); ?></option>
					</select>
					<input name="free_access_duration_count" type="number" min="1" value="<?php echo esc_attr( (string) max( 1, $free_saved_count ) ); ?>" data-ppaccess-free-length-count style="width:80px;vertical-align:middle;<?php echo 'limited' === $free_length_mode ? '' : 'display:none'; ?>">
					<select name="free_access_duration_unit" data-ppaccess-free-length-unit style="vertical-align:middle;<?php echo 'limited' === $free_length_mode ? '' : 'display:none'; ?>">
						<?php foreach ( array( 'day', 'week', 'month', 'year' ) as $i ) : ?>
							<option value="<?php echo esc_attr( $i ); ?>" <?php selected( $is_edit && $level->interval === $i ); ?>><?php echo esc_html( $i ); ?>(s)</option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'How long access lasts after a free sign-up. Choose Unlimited to rely solely on the meter.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php
			// Only the free sign-up form reads these. A paid checkout already
			// has the buyer choose a password, so they stay hidden on a priced
			// level rather than look like they change it.
			$locks_code = $is_edit && ! empty( \PaywallProjectAccess\Registration\LevelDomainPolicy::domains_for( $level ) );
			?>
			<div class="ppaccess-form-row" data-ppaccess-free-only style="display:none">
				<label><?php esc_html_e( 'Free sign-up', 'paywallproject' ); ?></label>
				<div>
					<label style="display:block">
						<input type="checkbox" name="free_signup_password" id="ppaccess_free_signup_password" value="1" <?php checked( $is_edit && $level->free_signup_password ); ?>>
						<?php esc_html_e( 'Let readers choose their own password', 'paywallproject' ); ?>
					</label>
					<p class="description" style="margin:2px 0 10px 24px"><?php esc_html_e( 'Off: the account gets a random password and the reader signs in later with an emailed sign-in link.', 'paywallproject' ); ?></p>
					<label style="display:block">
						<input type="checkbox" name="free_signup_otp" id="ppaccess_free_signup_otp" value="1" data-saved="<?php echo ( $is_edit && $level->free_signup_otp ) ? '1' : '0'; ?>" <?php checked( $locks_code || ( $is_edit && $level->free_signup_otp ) ); ?> <?php disabled( $locks_code ); ?>>
						<?php esc_html_e( 'Confirm the email with a 6-digit code before creating the account', 'paywallproject' ); ?>
					</label>
					<p class="description" style="margin:2px 0 0 24px"><?php esc_html_e( 'Stops sign-ups with mistyped or made-up addresses. Readers whose email already has an account are asked to sign in instead.', 'paywallproject' ); ?></p>
					<p class="description" id="ppaccess-free-signup-otp-locked" style="margin:6px 0 0 24px" <?php echo $locks_code ? '' : 'hidden'; ?>><?php esc_html_e( 'Always on while this level is limited to email domains (see Access), so nobody can take it by typing the domain.', 'paywallproject' ); ?></p>
					<p class="description" style="margin:10px 0 0"><?php esc_html_e( 'These apply to the sign-up form on this level’s checkout page. The paywall’s “Create a free account” box (Paywall → Free registration box) always confirms the email with a code and does not ask for a password.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row" data-ppaccess-length-row style="display:none">
				<label><?php esc_html_e( 'Subscription length', 'paywallproject' ); ?></label>
				<div>
					<?php
					$saved_count = $is_edit ? max( 0, (int) $level->interval_count ) : 1;
					$length_mode = ( $is_edit && 0 === (int) $level->interval_count ) ? 'unlimited' : 'limited';
					?>
					<select name="access_duration_mode" data-ppaccess-length-mode style="vertical-align:middle">
						<option value="limited" <?php selected( 'limited', $length_mode ); ?>><?php esc_html_e( 'Limited for…', 'paywallproject' ); ?></option>
						<option value="unlimited" <?php selected( 'unlimited', $length_mode ); ?>><?php esc_html_e( 'Unlimited / Forever', 'paywallproject' ); ?></option>
					</select>
					<input name="access_duration_count" type="number" min="1" value="<?php echo esc_attr( (string) max( 1, $saved_count ) ); ?>" data-ppaccess-length-count style="width:80px;vertical-align:middle;<?php echo 'limited' === $length_mode ? '' : 'display:none'; ?>">
					<select name="access_duration_unit" data-ppaccess-length-unit style="vertical-align:middle;<?php echo 'limited' === $length_mode ? '' : 'display:none'; ?>">
						<?php foreach ( array( 'day', 'week', 'month', 'year' ) as $i ) : ?>
							<option value="<?php echo esc_attr( $i ); ?>" <?php selected( $is_edit && $level->interval === $i ); ?>><?php echo esc_html( $i ); ?>(s)</option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'How long access lasts after the one-time payment. Choose Unlimited / Forever for lifetime access.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row" data-ppaccess-custom-only style="display:none">
				<label><?php esc_html_e( 'Custom amount', 'paywallproject' ); ?></label>
				<div>
					<p class="description" style="margin-top:0"><?php esc_html_e( 'The buyer types their own amount at checkout. Choose whether it is charged once or on a recurring schedule.', 'paywallproject' ); ?></p>
					<?php $custom_billing = ( $is_edit && $level->custom_amount_enabled && $level->recurring ) ? 'recurring' : 'one_time'; ?>
					<div style="margin:12px 0 4px">
						<label for="custom_billing" style="display:block;font-weight:500;margin-bottom:4px"><?php esc_html_e( 'Billing', 'paywallproject' ); ?></label>
						<select id="custom_billing" name="custom_billing" data-ppaccess-custom-billing>
							<option value="one_time" <?php selected( 'one_time', $custom_billing ); ?>><?php esc_html_e( 'One-time', 'paywallproject' ); ?></option>
							<option value="recurring" <?php selected( 'recurring', $custom_billing ); ?>><?php esc_html_e( 'Recurring', 'paywallproject' ); ?></option>
						</select>
					</div>
					<div style="display:flex;flex-wrap:wrap;gap:16px;align-items:flex-end;margin-top:14px">
						<label style="display:flex;flex-direction:column;gap:4px;font-weight:500;margin:0">
							<span><?php esc_html_e( 'Minimum', 'paywallproject' ); ?></span>
							<input type="number" step="0.01" min="0" name="custom_amount_min" value="<?php echo $is_edit ? esc_attr( (string) $level->custom_amount_min ) : '0'; ?>" style="width:120px">
						</label>
						<label style="display:flex;flex-direction:column;gap:4px;font-weight:500;margin:0">
							<span><?php esc_html_e( 'Maximum', 'paywallproject' ); ?></span>
							<input type="number" step="0.01" min="0" name="custom_amount_max" value="<?php echo $is_edit ? esc_attr( (string) $level->custom_amount_max ) : '0'; ?>" style="width:120px">
						</label>
						<label style="display:flex;flex-direction:column;gap:4px;font-weight:500;margin:0">
							<span><?php esc_html_e( 'Suggested', 'paywallproject' ); ?></span>
							<input type="number" step="0.01" min="0" name="custom_amount_default" value="<?php echo $is_edit ? esc_attr( (string) $level->custom_amount_default ) : '0'; ?>" style="width:120px">
						</label>
					</div>
					<p class="description" style="margin-top:10px"><?php esc_html_e( 'Leave Maximum at 0 for no upper limit. Suggested pre-fills the checkout field. Charged in your store currency (Settings → General).', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row" data-ppaccess-interval-row>
				<label><?php esc_html_e( 'Billing interval', 'paywallproject' ); ?></label>
				<div>
					<input name="interval_count" type="number" min="1" value="<?php echo $is_edit ? (int) $level->interval_count : 1; ?>" style="width:80px">
					<select name="interval">
						<?php foreach ( array( 'day', 'week', 'month', 'year' ) as $i ) : ?>
							<option value="<?php echo esc_attr( $i ); ?>" <?php selected( $is_edit && $level->interval === $i ); ?>><?php echo esc_html( $i ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'How often the buyer is charged.', 'paywallproject' ); ?></p>
					<?php if ( \PaywallProjectAccess\Gateways\GatewayResolver::is_authorizenet_enabled( $settings ) ) : ?>
						<p class="description"><?php esc_html_e( 'Authorize.net can bill recurring levels every 7 to 365 days or every 1 to 12 months.', 'paywallproject' ); ?></p>
					<?php endif; ?>
				</div>
			</div>
			<div class="ppaccess-form-row" data-ppaccess-recurring-only>
				<label><?php esc_html_e( 'Trial', 'paywallproject' ); ?></label>
				<div>
					<?php
					$trial_type    = $is_edit ? (string) ( $level->trial_type ? $level->trial_type : 'free' ) : 'free';
					$trial_enabled = $is_edit && ( 'none' !== $level->trial_type || $level->trial_days > 0 );
					if ( $is_edit && 'none' === $level->trial_type && $level->trial_days > 0 ) {
						$trial_type = 'free';
					}
					if ( ! in_array( $trial_type, array( 'free', 'paid_delay', 'none' ), true ) ) {
						$trial_type = 'free';
					}
					$tdays = $is_edit ? (int) $level->trial_days : 0;
					?>
					<label>
						<input type="checkbox" name="trial_enabled" value="1" <?php checked( $trial_enabled ); ?> data-ppaccess-trial-toggle>
						<?php esc_html_e( 'Enable trials for this level.', 'paywallproject' ); ?>
						<span class="description">(<?php esc_html_e( 'requires Stripe payment gateway', 'paywallproject' ); ?>)</span>
					</label>
				</div>
			</div>
			<div class="ppaccess-form-row" data-ppaccess-recurring-only data-ppaccess-trial-fields style="<?php echo $trial_enabled ? '' : 'display:none'; ?>">
				<label for="trial_type"><?php esc_html_e( 'Trial type', 'paywallproject' ); ?></label>
				<div>
					<select id="trial_type" name="trial_type" data-ppaccess-trial-type>
						<option value="free" <?php selected( 'free', $trial_type ); ?>><?php esc_html_e( 'Free trial', 'paywallproject' ); ?></option>
						<option value="paid_delay" <?php selected( 'paid_delay', $trial_type ); ?>><?php esc_html_e( 'Paid trial (upfront charge, delayed billing)', 'paywallproject' ); ?></option>
					</select>

					<div data-ppaccess-trial-pane="free" style="margin-top:10px;<?php echo 'free' === $trial_type ? '' : 'display:none'; ?>">
						<label>
							<?php esc_html_e( 'Free for', 'paywallproject' ); ?>
							<input type="number" name="trial_days" min="0" value="<?php echo esc_attr( (string) $tdays ); ?>" style="width:80px">
							<?php esc_html_e( 'days, then start regular billing.', 'paywallproject' ); ?>
						</label>
					</div>

					<div data-ppaccess-trial-pane="paid_delay" style="margin-top:10px;<?php echo 'paid_delay' === $trial_type ? '' : 'display:none'; ?>">
						<p style="margin:0 0 8px;color:#374151"><?php esc_html_e( 'Charge an upfront fee now, then start the regular subscription after a delay. Example: pay $5 today, then $5/mo starting in 3 months.', 'paywallproject' ); ?></p>
						<table style="border-collapse:collapse">
							<tr>
								<td style="padding:4px 10px 4px 0;white-space:nowrap"><label><?php esc_html_e( 'Upfront charge', 'paywallproject' ); ?></label></td>
								<td style="padding:4px 0">
									<input type="number" name="trial_amount" step="0.01" min="0" value="<?php echo esc_attr( (string) ( $is_edit ? $level->trial_amount : 0 ) ); ?>" style="width:100px">
									<span class="description"><?php esc_html_e( '(in the level currency, charged immediately)', 'paywallproject' ); ?></span>
								</td>
							</tr>
							<tr>
								<td style="padding:4px 10px 4px 0;white-space:nowrap"><label><?php esc_html_e( 'Delay before billing starts', 'paywallproject' ); ?></label></td>
								<td style="padding:4px 0">
									<input type="number" name="trial_period_count" min="1" value="<?php echo esc_attr( (string) ( $is_edit ? max( 1, $level->trial_period_count ) : 1 ) ); ?>" style="width:80px">
									<select name="trial_period_unit">
										<?php foreach ( array( 'day', 'week', 'month', 'year' ) as $u ) : ?>
											<option value="<?php echo esc_attr( $u ); ?>" <?php selected( $is_edit ? $level->trial_period_unit : 'month', $u ); ?>><?php echo esc_html( $u ); ?>(s)</option>
										<?php endforeach; ?>
									</select>
									<span class="description"><?php esc_html_e( 'after this period the regular subscription begins.', 'paywallproject' ); ?></span>
								</td>
							</tr>
						</table>
					</div>
				</div>
			</div>
			<?php
			$site_mode       = \PaywallProjectAccess\Subscriptions\PlanChangeBilling::mode( $settings );
			$level_mode      = $is_edit ? $level->plan_change_billing : '';
			$site_mode_label = \PaywallProjectAccess\Subscriptions\PlanChangeBilling::FULL_PRICE === $site_mode ? __( 'No proration', 'paywallproject' ) : __( 'Prorate', 'paywallproject' );
			?>
			<div class="ppaccess-form-row" data-ppaccess-recurring-only>
				<label for="plan_change_billing"><?php esc_html_e( 'Plan changes', 'paywallproject' ); ?></label>
				<div>
					<select id="plan_change_billing" name="plan_change_billing">
						<option value="" <?php selected( $level_mode, '' ); ?>>
							<?php
							/* translators: %s: the site-wide setting, "Prorate" or "No proration". */
							echo esc_html( sprintf( __( 'Use site setting (%s)', 'paywallproject' ), $site_mode_label ) );
							?>
						</option>
						<option value="prorate" <?php selected( $level_mode, 'prorate' ); ?>><?php esc_html_e( 'Prorate', 'paywallproject' ); ?></option>
						<option value="full_price" <?php selected( $level_mode, 'full_price' ); ?>><?php esc_html_e( 'No proration', 'paywallproject' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'How a reader moving off this level to another plan is billed. Prorate credits their unused time and charges the difference today. No proration gives no credit, charges the new plan in full and restarts the billing period today. Use it for plans that include something already mailed, like a print edition.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php
			$addon_sale = $is_edit ? $level->addon_sale() : null;
			$sale_local = static fn( ?int $ts ): string => null === $ts ? '' : wp_date( 'Y-m-d\TH:i', $ts );
			?>
			<div class="ppaccess-form-row">
				<label for="addon_sale_price"><?php esc_html_e( 'Add-on sale price', 'paywallproject' ); ?></label>
				<div>
					<input type="number" id="addon_sale_price" name="addon_sale_price" min="0.5" step="0.01" style="width:120px" value="<?php echo esc_attr( $addon_sale && null !== $addon_sale->sale ? number_format( $addon_sale->sale, 2, '.', '' ) : '' ); ?>" placeholder="<?php esc_attr_e( 'None', 'paywallproject' ); ?>">
					<div style="display:flex;gap:16px;flex-wrap:wrap;margin-top:10px">
						<label><?php esc_html_e( 'Starts', 'paywallproject' ); ?><br><input type="datetime-local" name="addon_sale_starts" value="<?php echo esc_attr( $addon_sale ? $sale_local( $addon_sale->starts ) : '' ); ?>"></label>
						<label><?php esc_html_e( 'Ends', 'paywallproject' ); ?><br><input type="datetime-local" name="addon_sale_ends" value="<?php echo esc_attr( $addon_sale ? $sale_local( $addon_sale->ends ) : '' ); ?>"></label>
					</div>
					<p class="description">
						<?php
						printf(
							/* translators: %s: the site's timezone, such as America/New_York. */
							esc_html__( 'Optional. When another level sells this one as an add-on, readers adding it see the regular price crossed out and pay the sale price, for the first payment only on a recurring level. Buying it as a plan is not affected; use a coupon for that. Leave Starts empty to start now and Ends empty to run until you clear it. Times are in %s.', 'paywallproject' ),
							esc_html( wp_timezone_string() )
						);
						?>
					</p>
				</div>
			</div>
			<?php $this->close_section(); ?>

			<?php $this->open_section( __( 'Checkout', 'paywallproject' ) ); ?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Checkout form layout', 'paywallproject' ); ?></label>
				<div>
					<?php $layout = $is_edit ? (string) $level->checkout_form_layout : 'global'; ?>
					<label style="display:block;margin-bottom:6px">
						<input type="radio" name="checkout_form_layout" value="global" <?php checked( $layout, 'global' ); ?>>
						<strong><?php esc_html_e( 'Use global setting', 'paywallproject' ); ?></strong>
					</label>
					<label style="display:block;margin-bottom:6px">
						<input type="radio" name="checkout_form_layout" value="default" <?php checked( $layout, 'default' ); ?>>
						<strong><?php esc_html_e( 'Default', 'paywallproject' ); ?></strong>
					</label>
					<label style="display:block">
						<input type="radio" name="checkout_form_layout" value="stepped" <?php checked( $layout, 'stepped' ); ?>>
						<strong><?php esc_html_e( 'Step by step', 'paywallproject' ); ?></strong>
					</label>
					<p class="description"><?php esc_html_e( 'Controls the subscribe checkout layout for this level. Use global setting inherits Checkout > Form layout.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Checkout page template', 'paywallproject' ); ?></label>
				<div>
					<?php $template = $is_edit ? (string) $level->checkout_page_template : 'global'; ?>
					<label style="display:block;margin-bottom:6px">
						<input type="radio" name="checkout_page_template" value="global" <?php checked( $template, 'global' ); ?>>
						<strong><?php esc_html_e( 'Use global setting', 'paywallproject' ); ?></strong>
					</label>
					<label style="display:block;margin-bottom:6px">
						<input type="radio" name="checkout_page_template" value="default" <?php checked( $template, 'default' ); ?>>
						<strong><?php esc_html_e( 'Default Template', 'paywallproject' ); ?></strong>
					</label>
					<label style="display:block">
						<input type="radio" name="checkout_page_template" value="full_page" <?php checked( $template, 'full_page' ); ?>>
						<strong><?php esc_html_e( 'Full Page Template', 'paywallproject' ); ?></strong>
					</label>
					<label style="display:block;margin-top:6px">
						<input type="radio" name="checkout_page_template" value="standalone" <?php checked( $template, 'standalone' ); ?>>
						<strong><?php esc_html_e( 'Standalone Template', 'paywallproject' ); ?></strong>
					</label>
					<label style="display:block;margin-top:6px">
						<input type="radio" name="checkout_page_template" value="standalone_full" <?php checked( $template, 'standalone_full' ); ?>>
						<strong><?php esc_html_e( 'Standalone Full Width Template', 'paywallproject' ); ?></strong>
					</label>
					<p class="description"><?php esc_html_e( 'Controls the subscribe page content area for this level. Use global setting inherits Checkout > Page template.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Subscribe form fields', 'paywallproject' ); ?></label>
				<div>
					<?php $this->render_form_fields_matrix( $is_edit ? (array) $level->form_fields : FormFields::defaults() ); ?>
					<p class="description"><?php esc_html_e( 'Choose which fields show up on the subscribe form for this level. Email is always required and not listed here.', 'paywallproject' ); ?></p>
					<?php $this->render_shipping_presets( $is_edit ? (array) $level->form_fields : array() ); ?>
					<?php $this->render_address_order( $is_edit ? (array) $level->form_fields : array() ); ?>
				</div>
			</div>
			<div data-ppaccess-surcharge-section style="display:none">
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Enable surcharge', 'paywallproject' ); ?></label>
					<div>
						<label>
							<input type="checkbox" name="surcharge_enabled" value="1" <?php checked( $is_edit && $level->surcharge_enabled ); ?>>
							<?php esc_html_e( 'Add a shipping surcharge for out-of-area subscribers', 'paywallproject' ); ?>
						</label>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label for="ppaccess_surcharge_amount"><?php esc_html_e( 'Surcharge amount', 'paywallproject' ); ?></label>
					<div>
						<input type="number" id="ppaccess_surcharge_amount" name="surcharge_amount" min="0" step="0.01" value="<?php echo esc_attr( $is_edit ? number_format( $level->surcharge_amount_cents / 100, 2, '.', '' ) : '0.00' ); ?>" style="width:100px">
						<p class="description"><?php esc_html_e( 'Per billing period, in the same currency as the level.', 'paywallproject' ); ?></p>
					</div>
				</div>
				<div class="ppaccess-form-row">
					<label for="ppaccess_surcharge_postal_codes"><?php esc_html_e( 'Local postal codes', 'paywallproject' ); ?></label>
					<div>
						<textarea id="ppaccess_surcharge_postal_codes" name="surcharge_postal_codes" rows="6" style="width:260px;font-family:monospace"><?php echo esc_textarea( $is_edit ? implode( "\n", $level->surcharge_postal_codes ) : '' ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One postal code per line. Subscribers with a shipping postal code on this list will not be charged the surcharge. Leave blank to charge all subscribers.', 'paywallproject' ); ?></p>
					</div>
				</div>
			</div>
			<?php
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
			(function () {
				var section = document.querySelector('[data-ppaccess-surcharge-section]');
				if (!section) { return; }
				var paymentTypeSelect = document.querySelector('[data-ppaccess-payment-type]');
				function update() {
					var isRecurring = paymentTypeSelect && paymentTypeSelect.value === 'recurring';
					var checked = document.querySelector('input[name="form_fields[shipping]"]:checked');
					var shippingVisible = checked && checked.value !== 'hidden';
					section.style.display = (isRecurring && shippingVisible) ? '' : 'none';
				}
				document.querySelectorAll('input[name="form_fields[shipping]"]').forEach(function (r) {
					r.addEventListener('change', update);
				});
				if (paymentTypeSelect) { paymentTypeSelect.addEventListener('change', update); }
				update();
			}());
			PPACCESS_JS
			);
			?>
			<?php $this->close_section(); ?>

			<?php $this->open_section( __( 'Access', 'paywallproject' ) ); ?>
			<?php $this->render_access_fields( $is_edit ? $level : null, $is_edit && $level->addon ); ?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Hide from subscribe page', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="hidden_from_subscribe" value="1" <?php checked( $is_edit && $level->hidden_from_subscribe ); ?>>
						<?php esc_html_e( 'Exclude this level from the [ppaccess_subscribe] shortcode level grid', 'paywallproject' ); ?>
					</label>
				</div>
			</div>
			<?php
			// A level made add-on-only by an earlier build keeps its flag.
			if ( $is_edit && $level->addon ) :
				?>
				<input type="hidden" name="addon" value="1">
			<?php endif; ?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Disable direct sign-up link', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="disable_direct_signup" value="1" <?php checked( $is_edit && $level->disable_direct_signup ); ?>>
						<?php esc_html_e( 'Prevent this level from being loaded via the ?ppaccess_level= URL parameter', 'paywallproject' ); ?>
					</label>
				</div>
			</div>
			<?php $has_domains = $is_edit && ! empty( (array) $level->free_email_domains ); ?>
			<div class="ppaccess-form-row">
				<label for="free_email_domains"><?php esc_html_e( 'Free for these email domains', 'paywallproject' ); ?></label>
				<div>
					<textarea id="free_email_domains" name="free_email_domains" rows="4" class="large-text" placeholder="university.edu&#10;cityhall.gov"><?php echo esc_textarea( $is_edit ? implode( "\n", (array) $level->free_email_domains ) : '' ); ?></textarea>
					<p class="description">
						<?php esc_html_e( 'One domain per line. Anyone signing up with an address at these domains gets this level at no charge, including subdomains. They must confirm the address by emailed code first.', 'paywallproject' ); ?>
					</p>
					<p class="description">
						<?php esc_html_e( 'Applies to new accounts only. Existing subscribers keep whatever they have, and nobody paying is switched over or cancelled.', 'paywallproject' ); ?>
					</p>

					<?php
					// Nested inside the domains field, and hidden until there
					// are domains, because it has no meaning without them: the
					// notice is only ever shown on a level these domains
					// restrict. As its own row it read like an unrelated
					// setting that applied to every sign-up form.
					?>
					<div id="ppaccess-domain-notice" class="ppaccess-subfield" style="margin-top:16px;padding-left:12px;border-left:3px solid #dcdcde" <?php echo $has_domains ? '' : 'hidden'; ?>>
						<label for="domain_notice" style="display:block;font-weight:600;margin-bottom:4px">
							<?php esc_html_e( 'What readers at those domains are told', 'paywallproject' ); ?>
						</label>
						<textarea id="domain_notice" name="domain_notice" rows="3" class="large-text" placeholder="<?php echo esc_attr( \PaywallProjectAccess\Registration\LevelDomainPolicy::notice_for( new \PaywallProjectAccess\Domain\Level( id: 0, slug: '', name: '' ) ) ); ?>"><?php echo esc_textarea( $is_edit ? (string) $level->domain_notice : '' ); ?></textarea>
						<p class="description">
							<?php esc_html_e( 'Appears above the sign-up form for this level. Leave blank to use the wording in the box, which cannot name the organization — yours can: "Free for Meeker School District staff. Enter your district email and we will send a code to confirm it."', 'paywallproject' ); ?>
						</p>
					</div>
				</div>
			</div>
			<?php
			$postal_mode   = $is_edit ? \PaywallProjectAccess\Subscriptions\PostalCodePolicy::sanitize_mode( $level->postal_codes_mode ) : \PaywallProjectAccess\Subscriptions\PostalCodePolicy::ANY;
			$postal_others = array_filter(
				$this->container->get( LevelRepository::class )->all(),
				static fn( $other ) => ! $is_edit || $other->id !== $level->id
			);
			?>
			<div class="ppaccess-form-row">
				<label for="postal_codes_mode"><?php esc_html_e( 'Postal code eligibility', 'paywallproject' ); ?></label>
				<div>
					<select id="postal_codes_mode" name="postal_codes_mode">
						<option value="any" <?php selected( $postal_mode, 'any' ); ?>><?php esc_html_e( 'Any postal code', 'paywallproject' ); ?></option>
						<option value="only" <?php selected( $postal_mode, 'only' ); ?>><?php esc_html_e( 'Only these postal codes', 'paywallproject' ); ?></option>
						<option value="except" <?php selected( $postal_mode, 'except' ); ?>><?php esc_html_e( 'All postal codes except these', 'paywallproject' ); ?></option>
					</select>
					<p class="description">
						<?php esc_html_e( 'Limit who can take this level by the postal code of their delivery address, for example a print plan that is free in your town and paid everywhere else. Turning this on makes the shipping address required.', 'paywallproject' ); ?>
					</p>
					<div id="ppaccess-postal-fields" class="ppaccess-subfield" style="margin-top:16px;padding-left:12px;border-left:3px solid #dcdcde" <?php echo 'any' === $postal_mode ? 'hidden' : ''; ?>>
						<label for="postal_codes" style="display:block;font-weight:600;margin-bottom:4px"><?php esc_html_e( 'Postal codes', 'paywallproject' ); ?></label>
						<textarea id="postal_codes" name="postal_codes" rows="4" style="width:260px;font-family:monospace" placeholder="10580"><?php echo esc_textarea( $is_edit ? implode( "\n", (array) $level->postal_codes ) : '' ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One per line. A US ZIP also matches its ZIP+4 (10580 matches 10580-1234).', 'paywallproject' ); ?></p>

						<label for="postal_codes_alt_level" style="display:block;font-weight:600;margin:16px 0 4px"><?php esc_html_e( 'Send other readers to', 'paywallproject' ); ?></label>
						<select id="postal_codes_alt_level" name="postal_codes_alt_level">
							<option value="0"><?php esc_html_e( '— No other plan —', 'paywallproject' ); ?></option>
							<?php foreach ( $postal_others as $other ) : ?>
								<option value="<?php echo esc_attr( (string) $other->id ); ?>" <?php selected( $is_edit ? (int) $level->postal_codes_alt_level : 0, $other->id ); ?>><?php echo esc_html( $other->name . ' (' . $other->slug . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'A reader whose postal code this level refuses gets a link to this plan instead.', 'paywallproject' ); ?></p>

						<label for="postal_codes_notice" style="display:block;font-weight:600;margin:16px 0 4px"><?php esc_html_e( 'What readers are told', 'paywallproject' ); ?></label>
						<textarea id="postal_codes_notice" name="postal_codes_notice" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'Free print delivery for addresses in our town.', 'paywallproject' ); ?>"><?php echo esc_textarea( $is_edit ? (string) $level->postal_codes_notice : '' ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Appears above the sign-up form. Leave blank to list the postal codes.', 'paywallproject' ); ?></p>
					</div>
				</div>
			</div>
			<?php
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
			(function () {
				var domains = document.getElementById('free_email_domains');
				var notice  = document.getElementById('ppaccess-domain-notice');
				if (!domains || !notice) { return; }
				// Appears as soon as there is a domain to explain, and goes away
				// again when the last one is deleted.
				var sync = function () { notice.hidden = '' === domains.value.trim(); };
				domains.addEventListener('input', sync);
				sync();
			}());
			(function () {
				var mode   = document.getElementById('postal_codes_mode');
				var fields = document.getElementById('ppaccess-postal-fields');
				if (!mode || !fields) { return; }
				var sync = function () { fields.hidden = 'any' === mode.value; };
				mode.addEventListener('change', sync);
				sync();
			}());
			(function () {
				// A level limited to email domains always confirms the address
				// by code, so the free sign-up checkbox shows that and cannot be
				// unticked; removing the last domain gives back what was saved.
				var domains = document.getElementById('free_email_domains');
				var code    = document.getElementById('ppaccess_free_signup_otp');
				var note    = document.getElementById('ppaccess-free-signup-otp-locked');
				if (!domains || !code) { return; }
				var chosen = code.getAttribute('data-saved') === '1';
				code.addEventListener('change', function () { if (!code.disabled) { chosen = code.checked; } });
				var sync = function () {
					var locked = '' !== domains.value.trim();
					code.disabled = locked;
					code.checked  = locked || chosen;
					if (note) { note.hidden = !locked; }
				};
				domains.addEventListener('input', sync);
				sync();
			}());
			PPACCESS_JS
			);
			?>
			<?php $this->close_section(); ?>

			<?php $this->render_checkout_addons( $is_edit ? $level : null ); ?>

			<?php $this->open_section( __( 'Group accounts', 'paywallproject' ) ); ?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Enable group accounts', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="group_accounts" id="ppaccess_group_accounts" value="1" <?php checked( $is_edit && $level->group_accounts ); ?>>
						<?php esc_html_e( 'Allow subscribers on this level to purchase seats for a group', 'paywallproject' ); ?>
					</label>
				</div>
			</div>
			<div class="ppaccess-form-row" id="ppaccess-group-seats-row" style="<?php echo ( $is_edit && $level->group_accounts ) ? '' : 'display:none'; ?>">
				<label for="ppaccess_group_seats"><?php esc_html_e( 'Number of seats', 'paywallproject' ); ?></label>
				<div>
					<input type="number" id="ppaccess_group_seats" name="group_seats" min="1" step="1" value="<?php echo esc_attr( (string) ( $is_edit ? $level->group_seats : 5 ) ); ?>" style="width:80px">
					<p class="description"><?php esc_html_e( 'How many members (including the owner) the group can have.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
			(function () {
				var cb = document.getElementById('ppaccess_group_accounts');
				var row = document.getElementById('ppaccess-group-seats-row');
				if (!cb || !row) { return; }
				cb.addEventListener('change', function () {
					row.style.display = cb.checked ? '' : 'none';
				});
			}());
			PPACCESS_JS
			);
			?>
			<?php $this->close_section(); ?>

			<?php $this->open_section( __( 'Gift articles', 'paywallproject' ) ); ?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Enable gift articles', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="article_gifts" id="ppaccess_article_gifts" value="1" <?php checked( $is_edit && $level->article_gifts ); ?>>
						<?php esc_html_e( 'Let subscribers on this level share single articles with non-subscribers', 'paywallproject' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Each gift creates its own link that unlocks one article for one reader, once.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row" id="ppaccess-article-gifts-quota-row" style="<?php echo ( $is_edit && $level->article_gifts ) ? '' : 'display:none'; ?>">
				<label for="ppaccess_article_gifts_quota"><?php esc_html_e( 'Gifts per month', 'paywallproject' ); ?></label>
				<div>
					<input type="number" id="ppaccess_article_gifts_quota" name="article_gifts_quota" min="0" step="1" value="<?php echo esc_attr( (string) ( $is_edit ? $level->article_gifts_quota : 10 ) ); ?>" style="width:80px">
					<p class="description"><?php esc_html_e( 'How many articles a subscriber can gift each calendar month. Sharing one article with a group means spending one gift per person, so set this to the total reach you are comfortable giving away.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php $this->render_gift_scope_row( $is_edit ? $level : null ); ?>
			<?php
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
			(function () {
				var cb = document.getElementById('ppaccess_article_gifts');
				var rows = [
					document.getElementById('ppaccess-article-gifts-quota-row'),
					document.getElementById('ppaccess-article-gifts-scope-row')
				].filter(Boolean);
				if (!cb || !rows.length) { return; }
				cb.addEventListener('change', function () {
					rows.forEach(function (row) { row.style.display = cb.checked ? '' : 'none'; });
				});
			}());
			PPACCESS_JS
			);
			?>
			<?php $this->close_section(); ?>

			<?php
			$opt_out_on = $is_edit && $level->meter_opt_out;
			// Until a level turns the opt-out on, offer a one-day pause as the
			// default; once it is on, show what was saved (0 = every article).
			$opt_out_days     = $opt_out_on ? (int) $level->meter_opt_out_days : \PaywallProjectAccess\Restrictions\MeterOptOut::DEFAULT_DAYS;
			$opt_out_remember = $opt_out_days > 0;
			?>
			<?php $this->open_section( __( 'Never lock readers out', 'paywallproject' ) ); ?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Let readers continue', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="meter_opt_out" id="ppaccess_meter_opt_out" value="1" <?php checked( $opt_out_on ); ?>>
						<?php esc_html_e( 'Let readers on this level always keep reading', 'paywallproject' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'When a signed-in reader on this level runs out of articles, or their subscription is canceled, expired, or past due, the paywall still asks them to upgrade or renew, but also offers a link to keep reading. For donation-funded sites that ask for support but can\'t require it.', 'paywallproject' ); ?></p>
					<p class="description"><?php esc_html_e( 'Visitors who aren\'t signed in still have to sign up, and posts that need a particular level stay closed.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row" id="ppaccess-meter-opt-out-label-row" style="<?php echo $opt_out_on ? '' : 'display:none'; ?>">
				<label for="ppaccess_meter_opt_out_label"><?php esc_html_e( 'Link text', 'paywallproject' ); ?></label>
				<div>
					<input type="text" id="ppaccess_meter_opt_out_label" name="meter_opt_out_label" class="regular-text" maxlength="190" value="<?php echo esc_attr( $is_edit ? $level->meter_opt_out_label : '' ); ?>" placeholder="<?php esc_attr_e( 'No thanks, continue reading', 'paywallproject' ); ?>">
				</div>
			</div>
			<div class="ppaccess-form-row" id="ppaccess-meter-opt-out-remember-row" style="<?php echo $opt_out_on ? '' : 'display:none'; ?>">
				<label><?php esc_html_e( 'Asking again', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="meter_opt_out_remember" id="ppaccess_meter_opt_out_remember" value="1" <?php checked( $opt_out_remember ); ?>>
						<?php
						printf(
							/* translators: %s: number input for days. */
							esc_html__( 'After a reader continues, don\'t ask again for %s day(s)', 'paywallproject' ),
							'<input type="number" id="ppaccess_meter_opt_out_days" name="meter_opt_out_days" min="1" max="' . esc_attr( (string) \PaywallProjectAccess\Restrictions\MeterOptOut::MAX_DAYS ) . '" step="1" value="' . esc_attr( (string) ( $opt_out_remember ? $opt_out_days : \PaywallProjectAccess\Restrictions\MeterOptOut::DEFAULT_DAYS ) ) . '" style="width:70px" aria-label="' . esc_attr__( 'Days', 'paywallproject' ) . '">'
						);
						?>
					</label>
					<p class="description"><?php esc_html_e( 'While this lasts, every article opens without the upgrade prompt. Turn it off to ask on every article past the limit, with one click to continue each time.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
			(function () {
				var cb = document.getElementById('ppaccess_meter_opt_out');
				var rows = [
					document.getElementById('ppaccess-meter-opt-out-label-row'),
					document.getElementById('ppaccess-meter-opt-out-remember-row')
				].filter(Boolean);
				if (!cb || !rows.length) { return; }
				cb.addEventListener('change', function () {
					rows.forEach(function (row) { row.style.display = cb.checked ? '' : 'none'; });
				});
			}());
			PPACCESS_JS
			);
			?>
			<?php $this->close_section(); ?>

			<?php $this->open_section( __( 'Terms of service', 'paywallproject' ) ); ?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Enable TOS banner', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="tos_enabled" id="ppaccess_tos_enabled" value="1" <?php checked( $is_edit && $level->tos_enabled ); ?>>
						<?php esc_html_e( 'Show terms banner and require agreement before checkout', 'paywallproject' ); ?>
					</label>
				</div>
			</div>
			<div class="ppaccess-form-row" id="ppaccess-tos-text-row" style="<?php echo ( $is_edit && $level->tos_enabled ) ? '' : 'display:none'; ?>">
				<label for="ppaccess_tos_text"><?php esc_html_e( 'Banner content', 'paywallproject' ); ?></label>
				<div>
					<textarea id="ppaccess_tos_text" name="tos_text" rows="8" style="width:100%"><?php echo esc_textarea( $is_edit ? $level->tos_text : 'By completing this purchase, you agree to our Terms of Service. All subscription payments are final and non‑refundable.' ); ?></textarea>
					<p class="description"><?php esc_html_e( 'HTML is allowed (links, bold, etc.). This text appears in the yellow banner. The checkbox label is fixed.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<?php
			\PaywallProjectAccess\Support\InlineAssets::script(
				<<<'PPACCESS_JS'
			(function () {
				var cb = document.getElementById('ppaccess_tos_enabled');
				var row = document.getElementById('ppaccess-tos-text-row');
				if (!cb || !row) { return; }
				cb.addEventListener('change', function () {
					row.style.display = cb.checked ? '' : 'none';
				});
			}());
			PPACCESS_JS
			);
			?>
			<?php $this->close_section(); ?>

			<?php if ( $is_edit ) : ?>
				<?php
				/** @var EmailService $emails */
				$emails         = $this->container->get( EmailService::class );
				$welcome_custom = $emails->has_level_override( (int) $level->id, 'new_subscriber' );
				$welcome_url    = add_query_arg(
					array(
						'page'     => 'ppaccess-emails',
						'template' => 'new_subscriber',
						'level_id' => (int) $level->id,
					),
					admin_url( 'admin.php' )
				);
				?>
				<?php $this->open_section( __( 'Emails', 'paywallproject' ) ); ?>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Welcome email', 'paywallproject' ); ?></label>
					<div>
						<?php if ( $welcome_custom ) : ?>
							<span style="display:inline-flex;align-items:center;gap:6px;color:#15803d;font-weight:600">
								<span class="dashicons dashicons-yes-alt" style="font-size:16px;width:16px;height:16px;line-height:1"></span>
								<?php esc_html_e( 'Custom version active for this level', 'paywallproject' ); ?>
							</span>
						<?php else : ?>
							<span style="color:#6b7280"><?php esc_html_e( 'Using the default welcome email', 'paywallproject' ); ?></span>
						<?php endif; ?>
						<p class="description" style="margin-top:8px">
							<a href="<?php echo esc_url( $welcome_url ); ?>"><?php esc_html_e( 'Manage this level’s welcome email →', 'paywallproject' ); ?></a>
						</p>
					</div>
				</div>
				<?php $this->close_section(); ?>
			<?php endif; ?>

			<?php
			// Neutral extension seam: optional payment integrations can add their
			// own level fields without coupling the core level entity to a gateway.
			do_action( 'ppaccess_level_form_fields', $level, $is_edit );
			?>

			<p>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save level', 'paywallproject' ); ?></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-levels' ) ); ?>"><?php esc_html_e( 'Cancel', 'paywallproject' ); ?></a>
			</p>
		</form>
		<?php
	}

	/**
	 * Opens a two-column section card: title on the left, form rows on the right.
	 *
	 * @param string $title Section heading.
	 * @return void
	 */
	private function open_section( string $title ): void {
		?>
		<div class="ppaccess-card ppaccess-section">
			<div style="display:grid;grid-template-columns:200px 1fr;gap:24px;align-items:start">
				<h3 style="margin:0;font-size:15px;font-weight:600;color:#1f2937;padding-top:12px"><?php echo esc_html( $title ); ?></h3>
				<div>
		<?php
	}

	/**
	 * Closes an open section card.
	 *
	 * @return void
	 */
	private function close_section(): void {
		?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the "which articles can be gifted" row: a scope choice and a
	 * searchable category checklist.
	 *
	 * @param \PaywallProjectAccess\Domain\Level|null $level Level being edited, or null for a new one.
	 * @return void
	 */
	private function render_gift_scope_row( ?\PaywallProjectAccess\Domain\Level $level ): void {
		$scope    = $level ? ArticleGiftScope::sanitize_scope( $level->article_gifts_scope ) : ArticleGiftScope::ALL;
		$selected = $level ? array_map( 'intval', $level->article_gifts_terms ) : array();
		$terms    = get_terms(
			array(
				'taxonomy'   => ArticleGiftScope::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		$terms    = is_array( $terms ) ? $terms : array();
		$choices  = array(
			ArticleGiftScope::ALL    => __( 'All articles', 'paywallproject' ),
			ArticleGiftScope::ONLY   => __( 'Only these categories', 'paywallproject' ),
			ArticleGiftScope::EXCEPT => __( 'All except these categories', 'paywallproject' ),
		);
		?>
		<div class="ppaccess-form-row" id="ppaccess-article-gifts-scope-row" style="<?php echo ( $level && $level->article_gifts ) ? '' : 'display:none'; ?>">
			<label><?php esc_html_e( 'Articles that can be gifted', 'paywallproject' ); ?></label>
			<div>
				<?php foreach ( $choices as $value => $label ) : ?>
					<label style="display:block">
						<input type="radio" name="article_gifts_scope" value="<?php echo esc_attr( $value ); ?>" <?php checked( $scope, $value ); ?>>
						<?php echo esc_html( $label ); ?>
					</label>
				<?php endforeach; ?>
				<div class="ppaccess-subfield ppaccess-term-picker" id="ppaccess-article-gifts-terms" <?php echo ArticleGiftScope::ALL === $scope ? 'hidden' : ''; ?>>
					<?php if ( array() === $terms ) : ?>
						<p class="description"><?php esc_html_e( 'This site has no categories yet.', 'paywallproject' ); ?></p>
					<?php else : ?>
						<input type="search" class="ppaccess-term-picker-search" data-ppaccess-term-search placeholder="<?php esc_attr_e( 'Search categories', 'paywallproject' ); ?>" aria-label="<?php esc_attr_e( 'Search categories', 'paywallproject' ); ?>">
						<div class="ppaccess-term-picker-list" role="group" aria-label="<?php esc_attr_e( 'Categories', 'paywallproject' ); ?>">
							<?php foreach ( self::terms_in_tree_order( $terms ) as $row ) : ?>
								<label data-ppaccess-term="<?php echo esc_attr( strtolower( $row['term']->name ) ); ?>" style="padding-left:<?php echo (int) ( min( $row['depth'], 10 ) * 18 ); ?>px">
									<input type="checkbox" name="article_gifts_terms[]" value="<?php echo esc_attr( (string) $row['term']->term_id ); ?>" <?php checked( in_array( (int) $row['term']->term_id, $selected, true ) ); ?>>
									<?php echo esc_html( $row['term']->name ); ?>
								</label>
							<?php endforeach; ?>
						</div>
						<p class="ppaccess-term-picker-error" data-ppaccess-term-error hidden><?php esc_html_e( 'Choose at least one category, or choose All articles.', 'paywallproject' ); ?></p>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'Subcategories are included: picking a category covers every category under it.', 'paywallproject' ); ?></p>
					<p class="description"><?php esc_html_e( 'With "Only these categories", a post can be gifted if any of its categories is picked. Posts with no category cannot be gifted. With "All except these categories", a post in any picked category cannot be gifted, even if its other categories are not picked. Posts with no category, and post types without categories, can be gifted.', 'paywallproject' ); ?></p>
					<p class="description"><?php esc_html_e( 'Gift links already sent keep working until they expire.', 'paywallproject' ); ?></p>
				</div>
			</div>
		</div>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
			var row = document.getElementById('ppaccess-article-gifts-scope-row');
			var picker = document.getElementById('ppaccess-article-gifts-terms');
			if (!row || !picker) { return; }
			var radios = row.querySelectorAll('input[name="article_gifts_scope"]');
			var search = picker.querySelector('[data-ppaccess-term-search]');
			var error = picker.querySelector('[data-ppaccess-term-error]');
			var scope = function () {
				var picked = row.querySelector('input[name="article_gifts_scope"]:checked');
				return picked ? picked.value : 'all';
			};
			var sync = function () {
				picker.hidden = 'all' === scope();
				if (error) { error.hidden = true; }
			};
			Array.prototype.forEach.call(radios, function (radio) { radio.addEventListener('change', sync); });
			picker.addEventListener('change', function (e) {
				if (error && e.target.matches('input[name="article_gifts_terms[]"]')) { error.hidden = true; }
			});
			if (search) {
				search.addEventListener('input', function () {
					var needle = search.value.trim().toLowerCase();
					picker.querySelectorAll('[data-ppaccess-term]').forEach(function (label) {
						label.hidden = '' !== needle && -1 === label.getAttribute('data-ppaccess-term').indexOf(needle);
					});
				});
				// Enter in the search box would otherwise submit the whole level form.
				search.addEventListener('keydown', function (e) {
					if ('Enter' === e.key) { e.preventDefault(); }
				});
			}
			// "Only" with nothing ticked would let this level gift nothing. The
			// server refuses it too, but stopping here keeps the rest of the form.
			var form = row.closest('form');
			var gifts = document.getElementById('ppaccess_article_gifts');
			if (form) {
				form.addEventListener('submit', function (e) {
					if (!gifts || !gifts.checked || 'only' !== scope()) { return; }
					if (picker.querySelector('input[name="article_gifts_terms[]"]:checked')) { return; }
					e.preventDefault();
					if (error) { error.hidden = false; }
					picker.scrollIntoView({ block: 'center' });
				});
			}
		}());
		PPACCESS_JS
		);
	}

	/**
	 * Order terms parent-first, each followed by its children, with their depth.
	 *
	 * @param array<int,\WP_Term> $terms Terms of one taxonomy, in display order.
	 * @return list<array{term:\WP_Term,depth:int}>
	 */
	private static function terms_in_tree_order( array $terms ): array {
		$ids      = array();
		$children = array();
		foreach ( $terms as $term ) {
			$ids[ (int) $term->term_id ] = true;
		}
		foreach ( $terms as $term ) {
			// A term whose parent is not in the list is shown at the top level.
			$parent                = isset( $ids[ (int) $term->parent ] ) ? (int) $term->parent : 0;
			$children[ $parent ][] = $term;
		}
		$out  = array();
		$seen = array();
		$walk = static function ( int $parent_id, int $depth ) use ( &$walk, &$out, &$seen, $children ): void {
			foreach ( $children[ $parent_id ] ?? array() as $term ) {
				$id = (int) $term->term_id;
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$out[]       = array(
					'term'  => $term,
					'depth' => $depth,
				);
				$walk( $id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		// Terms in a corrupt parent loop never hang off the top level. List
		// them anyway, so a picked one is not dropped on the next save.
		foreach ( $terms as $term ) {
			if ( ! isset( $seen[ (int) $term->term_id ] ) ) {
				$seen[ (int) $term->term_id ] = true;
				$out[]                        = array(
					'term'  => $term,
					'depth' => 0,
				);
				$walk( (int) $term->term_id, 1 );
			}
		}
		return $out;
	}

	/**
	 * Renders the choice of how a level that asks for both a billing and a
	 * shipping address lays them out. Shown only while both are asked for.
	 *
	 * @param array<string,mixed> $current Current form fields.
	 * @return void
	 */
	private function render_address_order( array $current ): void {
		$order   = FormFields::address_order( $current );
		$choices = array(
			FormFields::ADDRESSES_SEPARATE       => __( 'Ask for each address separately', 'paywallproject' ),
			FormFields::ADDRESSES_SHIPPING_FIRST => __( 'Shipping address first, with a "Billing address is the same" box', 'paywallproject' ),
			FormFields::ADDRESSES_BILLING_FIRST  => __( 'Billing address first, with a "Shipping address is the same" box', 'paywallproject' ),
		);
		?>
		<div id="ppaccess-address-order" style="margin-top:14px;padding:12px 14px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:4px;max-width:560px">
			<p style="margin:0 0 10px;font-weight:600"><?php esc_html_e( 'Billing and shipping addresses', 'paywallproject' ); ?></p>
			<?php foreach ( $choices as $value => $label ) : ?>
				<label style="display:block;margin-bottom:6px">
					<input type="radio" name="form_fields[<?php echo esc_attr( FormFields::ADDRESS_ORDER ); ?>]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $order, $value ); ?>>
					<?php echo esc_html( $label ); ?>
				</label>
			<?php endforeach; ?>
			<p style="margin:4px 0 0;color:#6b7280;font-size:13px"><?php esc_html_e( 'With a box, the second address stays hidden and is filled in from the first while the box is ticked. Readers can untick it to enter a different one.', 'paywallproject' ); ?></p>
		</div>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
			var box = document.getElementById('ppaccess-address-order');
			if (!box) { return; }
			function shown(name) {
				var checked = document.querySelector('input[name="form_fields[' + name + ']"]:checked');
				return checked && checked.value !== 'hidden';
			}
			function update() { box.style.display = (shown('address') && shown('shipping')) ? '' : 'none'; }
			document.querySelectorAll('input[name="form_fields[address]"], input[name="form_fields[shipping]"]').forEach(function (r) {
				r.addEventListener('change', update);
			});
			update();
		}());
		PPACCESS_JS
		);
	}

	/**
	 * Renders the shipping presets section.
	 *
	 * @param array<string,mixed> $current Current settings array.
	 * @return void
	 */
	private function render_shipping_presets( array $current ): void {
		$default_state   = sanitize_text_field( (string) ( $current['shipping_default_state'] ?? '' ) );
		$default_country = sanitize_text_field( (string) ( $current['shipping_default_country'] ?? '' ) );
		?>
		<div id="ppaccess-shipping-presets" style="margin-top:14px;padding:12px 14px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:4px;max-width:560px">
			<p style="margin:0 0 10px;font-weight:600"><?php esc_html_e( 'Shipping address presets', 'paywallproject' ); ?></p>
			<p style="margin:0 0 10px;color:#6b7280;font-size:13px"><?php esc_html_e( 'Pre-populate the state and country fields for subscribers on this level. Leave blank to let the subscriber choose freely.', 'paywallproject' ); ?></p>
			<table style="border-collapse:collapse">
				<tr>
					<td style="padding:4px 10px 4px 0;white-space:nowrap"><label for="ppaccess_shipping_default_state"><?php esc_html_e( 'Default state / province', 'paywallproject' ); ?></label></td>
					<td style="padding:4px 0">
						<select id="ppaccess_shipping_default_state" name="form_fields[shipping_default_state]" style="min-width:220px">
							<option value=""><?php esc_html_e( '— Subscriber chooses —', 'paywallproject' ); ?></option>
							<optgroup label="<?php esc_attr_e( 'United States', 'paywallproject' ); ?>">
							<?php foreach ( $this->us_states() as $code => $label ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $default_state, $code ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
							</optgroup>
						</select>
						<input type="text" name="form_fields[shipping_default_state_custom]" value="<?php echo esc_attr( ! array_key_exists( $default_state, $this->us_states() ) ? $default_state : '' ); ?>" placeholder="<?php esc_attr_e( 'Custom (e.g. Ontario)', 'paywallproject' ); ?>" style="margin-top:4px;width:220px;display:block" id="ppaccess_shipping_default_state_custom">
						<p style="margin:2px 0 0;font-size:12px;color:#6b7280"><?php esc_html_e( 'Use the dropdown for US states or type a custom state/province.', 'paywallproject' ); ?></p>
					</td>
				</tr>
				<tr>
					<td style="padding:4px 10px 4px 0;white-space:nowrap"><label for="ppaccess_shipping_default_country"><?php esc_html_e( 'Default country', 'paywallproject' ); ?></label></td>
					<td style="padding:4px 0">
						<select id="ppaccess_shipping_default_country" name="form_fields[shipping_default_country]" style="min-width:220px">
							<option value=""><?php esc_html_e( '— Subscriber chooses —', 'paywallproject' ); ?></option>
							<?php foreach ( $this->countries() as $code => $label ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $default_country, $code ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
			</table>
		</div>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
			var presets = document.getElementById('ppaccess-shipping-presets');
			if (!presets) { return; }
			function update() {
				var checked = document.querySelector('input[name="form_fields[shipping]"]:checked');
				presets.style.display = (checked && checked.value !== 'hidden') ? '' : 'none';
			}
			document.querySelectorAll('input[name="form_fields[shipping]"]').forEach(function (r) {
				r.addEventListener('change', update);
			});
			update();
		}());
		PPACCESS_JS
		);
		?>
		<?php
	}

	/**
	 * Returns all 50 US states + DC as code => label.
	 *
	 * @return array<string,string>
	 */
	private function us_states(): array {
		return array(
			'AL' => 'Alabama',
			'AK' => 'Alaska',
			'AZ' => 'Arizona',
			'AR' => 'Arkansas',
			'CA' => 'California',
			'CO' => 'Colorado',
			'CT' => 'Connecticut',
			'DE' => 'Delaware',
			'DC' => 'District of Columbia',
			'FL' => 'Florida',
			'GA' => 'Georgia',
			'HI' => 'Hawaii',
			'ID' => 'Idaho',
			'IL' => 'Illinois',
			'IN' => 'Indiana',
			'IA' => 'Iowa',
			'KS' => 'Kansas',
			'KY' => 'Kentucky',
			'LA' => 'Louisiana',
			'ME' => 'Maine',
			'MD' => 'Maryland',
			'MA' => 'Massachusetts',
			'MI' => 'Michigan',
			'MN' => 'Minnesota',
			'MS' => 'Mississippi',
			'MO' => 'Missouri',
			'MT' => 'Montana',
			'NE' => 'Nebraska',
			'NV' => 'Nevada',
			'NH' => 'New Hampshire',
			'NJ' => 'New Jersey',
			'NM' => 'New Mexico',
			'NY' => 'New York',
			'NC' => 'North Carolina',
			'ND' => 'North Dakota',
			'OH' => 'Ohio',
			'OK' => 'Oklahoma',
			'OR' => 'Oregon',
			'PA' => 'Pennsylvania',
			'RI' => 'Rhode Island',
			'SC' => 'South Carolina',
			'SD' => 'South Dakota',
			'TN' => 'Tennessee',
			'TX' => 'Texas',
			'UT' => 'Utah',
			'VT' => 'Vermont',
			'VA' => 'Virginia',
			'WA' => 'Washington',
			'WV' => 'West Virginia',
			'WI' => 'Wisconsin',
			'WY' => 'Wyoming',
			'AS' => 'American Samoa',
			'GU' => 'Guam',
			'MP' => 'Northern Mariana Islands',
			'PR' => 'Puerto Rico',
			'VI' => 'U.S. Virgin Islands',
		);
	}

	/**
	 * Returns all ISO 3166-1 alpha-2 countries as code => label.
	 *
	 * @return array<string,string>
	 */
	private function countries(): array {
		return array(
			'AF' => 'Afghanistan',
			'AL' => 'Albania',
			'DZ' => 'Algeria',
			'AD' => 'Andorra',
			'AO' => 'Angola',
			'AG' => 'Antigua and Barbuda',
			'AR' => 'Argentina',
			'AM' => 'Armenia',
			'AU' => 'Australia',
			'AT' => 'Austria',
			'AZ' => 'Azerbaijan',
			'BS' => 'Bahamas',
			'BH' => 'Bahrain',
			'BD' => 'Bangladesh',
			'BB' => 'Barbados',
			'BY' => 'Belarus',
			'BE' => 'Belgium',
			'BZ' => 'Belize',
			'BJ' => 'Benin',
			'BT' => 'Bhutan',
			'BO' => 'Bolivia',
			'BA' => 'Bosnia and Herzegovina',
			'BW' => 'Botswana',
			'BR' => 'Brazil',
			'BN' => 'Brunei',
			'BG' => 'Bulgaria',
			'BF' => 'Burkina Faso',
			'BI' => 'Burundi',
			'CV' => 'Cabo Verde',
			'KH' => 'Cambodia',
			'CM' => 'Cameroon',
			'CA' => 'Canada',
			'CF' => 'Central African Republic',
			'TD' => 'Chad',
			'CL' => 'Chile',
			'CN' => 'China',
			'CO' => 'Colombia',
			'KM' => 'Comoros',
			'CG' => 'Congo',
			'CR' => 'Costa Rica',
			'HR' => 'Croatia',
			'CU' => 'Cuba',
			'CY' => 'Cyprus',
			'CZ' => 'Czech Republic',
			'DK' => 'Denmark',
			'DJ' => 'Djibouti',
			'DM' => 'Dominica',
			'DO' => 'Dominican Republic',
			'EC' => 'Ecuador',
			'EG' => 'Egypt',
			'SV' => 'El Salvador',
			'GQ' => 'Equatorial Guinea',
			'ER' => 'Eritrea',
			'EE' => 'Estonia',
			'SZ' => 'Eswatini',
			'ET' => 'Ethiopia',
			'FJ' => 'Fiji',
			'FI' => 'Finland',
			'FR' => 'France',
			'GA' => 'Gabon',
			'GM' => 'Gambia',
			'GE' => 'Georgia',
			'DE' => 'Germany',
			'GH' => 'Ghana',
			'GR' => 'Greece',
			'GD' => 'Grenada',
			'GT' => 'Guatemala',
			'GN' => 'Guinea',
			'GW' => 'Guinea-Bissau',
			'GY' => 'Guyana',
			'HT' => 'Haiti',
			'HN' => 'Honduras',
			'HU' => 'Hungary',
			'IS' => 'Iceland',
			'IN' => 'India',
			'ID' => 'Indonesia',
			'IR' => 'Iran',
			'IQ' => 'Iraq',
			'IE' => 'Ireland',
			'IL' => 'Israel',
			'IT' => 'Italy',
			'JM' => 'Jamaica',
			'JP' => 'Japan',
			'JO' => 'Jordan',
			'KZ' => 'Kazakhstan',
			'KE' => 'Kenya',
			'KI' => 'Kiribati',
			'KW' => 'Kuwait',
			'KG' => 'Kyrgyzstan',
			'LA' => 'Laos',
			'LV' => 'Latvia',
			'LB' => 'Lebanon',
			'LS' => 'Lesotho',
			'LR' => 'Liberia',
			'LY' => 'Libya',
			'LI' => 'Liechtenstein',
			'LT' => 'Lithuania',
			'LU' => 'Luxembourg',
			'MG' => 'Madagascar',
			'MW' => 'Malawi',
			'MY' => 'Malaysia',
			'MV' => 'Maldives',
			'ML' => 'Mali',
			'MT' => 'Malta',
			'MH' => 'Marshall Islands',
			'MR' => 'Mauritania',
			'MU' => 'Mauritius',
			'MX' => 'Mexico',
			'FM' => 'Micronesia',
			'MD' => 'Moldova',
			'MC' => 'Monaco',
			'MN' => 'Mongolia',
			'ME' => 'Montenegro',
			'MA' => 'Morocco',
			'MZ' => 'Mozambique',
			'MM' => 'Myanmar',
			'NA' => 'Namibia',
			'NR' => 'Nauru',
			'NP' => 'Nepal',
			'NL' => 'Netherlands',
			'NZ' => 'New Zealand',
			'NI' => 'Nicaragua',
			'NE' => 'Niger',
			'NG' => 'Nigeria',
			'NO' => 'Norway',
			'OM' => 'Oman',
			'PK' => 'Pakistan',
			'PW' => 'Palau',
			'PA' => 'Panama',
			'PG' => 'Papua New Guinea',
			'PY' => 'Paraguay',
			'PE' => 'Peru',
			'PH' => 'Philippines',
			'PL' => 'Poland',
			'PT' => 'Portugal',
			'QA' => 'Qatar',
			'RO' => 'Romania',
			'RU' => 'Russia',
			'RW' => 'Rwanda',
			'KN' => 'Saint Kitts and Nevis',
			'LC' => 'Saint Lucia',
			'VC' => 'Saint Vincent and the Grenadines',
			'WS' => 'Samoa',
			'SM' => 'San Marino',
			'ST' => 'Sao Tome and Principe',
			'SA' => 'Saudi Arabia',
			'SN' => 'Senegal',
			'RS' => 'Serbia',
			'SC' => 'Seychelles',
			'SL' => 'Sierra Leone',
			'SG' => 'Singapore',
			'SK' => 'Slovakia',
			'SI' => 'Slovenia',
			'SB' => 'Solomon Islands',
			'SO' => 'Somalia',
			'ZA' => 'South Africa',
			'SS' => 'South Sudan',
			'ES' => 'Spain',
			'LK' => 'Sri Lanka',
			'SD' => 'Sudan',
			'SR' => 'Suriname',
			'SE' => 'Sweden',
			'CH' => 'Switzerland',
			'SY' => 'Syria',
			'TW' => 'Taiwan',
			'TJ' => 'Tajikistan',
			'TZ' => 'Tanzania',
			'TH' => 'Thailand',
			'TL' => 'Timor-Leste',
			'TG' => 'Togo',
			'TO' => 'Tonga',
			'TT' => 'Trinidad and Tobago',
			'TN' => 'Tunisia',
			'TR' => 'Turkey',
			'TM' => 'Turkmenistan',
			'TV' => 'Tuvalu',
			'UG' => 'Uganda',
			'UA' => 'Ukraine',
			'AE' => 'United Arab Emirates',
			'GB' => 'United Kingdom',
			'US' => 'United States',
			'UY' => 'Uruguay',
			'UZ' => 'Uzbekistan',
			'VU' => 'Vanuatu',
			'VE' => 'Venezuela',
			'VN' => 'Vietnam',
			'YE' => 'Yemen',
			'ZM' => 'Zambia',
			'ZW' => 'Zimbabwe',
		);
	}

	/**
	 * Renders the form fields visibility matrix.
	 *
	 * @param array<string,mixed> $current Current form fields settings.
	 * @return void
	 */
	private function render_form_fields_matrix( array $current ): void {
		$current = FormFields::sanitize( $current );
		$options = array(
			FormFields::HIDDEN   => __( 'Hide', 'paywallproject' ),
			FormFields::OPTIONAL => __( 'Optional', 'paywallproject' ),
			FormFields::REQUIRED => __( 'Required', 'paywallproject' ),
		);
		?>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::style(
			<<<'PPACCESS_CSS'
		.ppaccess-field-rows { max-width: 480px; }
		.ppaccess-field-row { display: flex; align-items: center; justify-content: space-between; padding: 7px 0; border-bottom: 1px solid #f0f0f0; }
		.ppaccess-field-row:last-child { border-bottom: none; }
		.ppaccess-seg { display: inline-flex; border: 1px solid #c3c4c7; border-radius: 5px; overflow: hidden; }
		.ppaccess-seg input[type="radio"] { position: absolute; opacity: 0; width: 0; height: 0; pointer-events: none; }
		.ppaccess-seg label { padding: 4px 13px; font-size: 12px; font-weight: 500; cursor: pointer; background: #fff; color: #50575e; line-height: 1.6; border-right: 1px solid #c3c4c7; white-space: nowrap; }
		.ppaccess-seg label:last-of-type { border-right: none; }
		.ppaccess-seg input:checked + label { background: #2271b1; color: #fff; }
		.ppaccess-seg label:hover { background: #f0f6fc; color: #2271b1; }
		.ppaccess-seg input:checked + label:hover { background: #135e96; color: #fff; }
		PPACCESS_CSS
		);
		?>
		<div class="ppaccess-field-rows">
			<div class="ppaccess-field-row" style="padding-bottom:5px">
				<span style="font-size:11px;font-weight:600;color:#9ca3af;text-transform:uppercase;letter-spacing:.4px"><?php esc_html_e( 'Field', 'paywallproject' ); ?></span>
				<span style="font-size:11px;font-weight:600;color:#9ca3af;text-transform:uppercase;letter-spacing:.4px"><?php esc_html_e( 'Visibility', 'paywallproject' ); ?></span>
			</div>
			<div class="ppaccess-field-row">
				<span style="font-size:13px;color:#9ca3af;font-style:italic"><?php esc_html_e( 'Email', 'paywallproject' ); ?></span>
				<span style="font-size:12px;color:#9ca3af;font-style:italic"><?php esc_html_e( 'Always required', 'paywallproject' ); ?></span>
			</div>
			<?php foreach ( FormFields::catalog() as $key => $meta ) : ?>
				<?php $picked = $current[ $key ] ?? $meta['default']; ?>
				<div class="ppaccess-field-row" data-ppaccess-field-row="<?php echo esc_attr( $key ); ?>">
					<span style="font-size:13px;color:#1d2327">
						<?php echo esc_html( $meta['label'] ); ?>
						<?php if ( in_array( $key, array( 'first_name', 'last_name' ), true ) ) : ?>
							<span class="ppaccess-field-note" style="display:none;font-size:11px;color:#9ca3af;font-style:italic"><?php esc_html_e( 'Required because shipping address is required', 'paywallproject' ); ?></span>
						<?php endif; ?>
					</span>
					<div class="ppaccess-seg">
						<?php
						foreach ( $options as $value => $label ) :
							?>
							<input
								type="radio"
								id="ff_<?php echo esc_attr( $key . '_' . $value ); ?>"
								name="form_fields[<?php echo esc_attr( $key ); ?>]"
								value="<?php echo esc_attr( $value ); ?>"
								<?php checked( $picked, $value ); ?>
							><label for="ff_<?php echo esc_attr( $key . '_' . $value ); ?>"><?php echo esc_html( $label ); ?></label><?php endforeach; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
			// When the shipping address is Required, Stripe demands a customer name,
			// so first and last name are forced to Required and locked.
			var shippingRadios = document.querySelectorAll('input[name="form_fields[shipping]"]');
			if (!shippingRadios.length) { return; }
			var lockedKeys = ['first_name', 'last_name'];

			function shippingRequired() {
				var checked = document.querySelector('input[name="form_fields[shipping]"]:checked');
				return checked && checked.value === 'required';
			}

			function syncLockedFields() {
				var locked = shippingRequired();
				lockedKeys.forEach(function (key) {
					document.querySelectorAll('input[name="form_fields[' + key + ']"]').forEach(function (radio) {
						if (locked) {
							radio.checked = radio.value === 'required';
						}
						radio.disabled = locked;
					});
					var row = document.querySelector('[data-ppaccess-field-row="' + key + '"]');
					if (row) {
						var note = row.querySelector('.ppaccess-field-note');
						if (note) { note.style.display = locked ? 'block' : 'none'; }
					}
				});
			}

			shippingRadios.forEach(function (radio) {
				radio.addEventListener('change', syncLockedFields);
			});
			syncLockedFields();
		})();
		PPACCESS_JS
		);
		?>
		<?php
	}

	/**
	 * "Add-ons at checkout": the other levels and the products a reader
	 * buying this level may add, at checkout and later from My Account.
	 *
	 * @param Level|null $level Level being edited, or null for a new one.
	 * @return void
	 */
	private function render_checkout_addons( ?Level $level ): void {
		$others = array_values(
			array_filter(
				$this->container->get( LevelRepository::class )->all(),
				// A free level is neither sold nor worth including: it costs nothing.
				static fn( Level $other ): bool => ( null === $level || $other->id !== $level->id ) && ( (float) $other->price > 0 || $other->custom_amount_enabled )
			)
		);
		$products = $this->container->get( \PaywallProjectAccess\Extras\ExtraRepository::class )->all( false );
		$extras   = add_query_arg( array( 'page' => 'ppaccess-extras' ), admin_url( 'admin.php' ) );
		$this->open_section( __( 'Add-ons at checkout', 'paywallproject' ) );
		?>
		<div data-ppaccess-checkout-addons>
		<p class="description" style="margin:0 0 8px"><?php esc_html_e( 'What readers buying this level can add, at checkout or later from My Account. Nothing is offered unless it is ticked here.', 'paywallproject' ); ?></p>
		<div class="ppaccess-form-row" data-ppaccess-level-links>
			<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( 'Other levels', 'paywallproject' ); ?></span>
			<div>
				<?php if ( array() === $others ) : ?>
					<p class="description" style="margin-top:0"><?php esc_html_e( 'No other levels yet.', 'paywallproject' ); ?></p>
				<?php else : ?>
					<input type="hidden" name="level_links_sent" value="1">
					<div class="ppaccess-field-rows ppaccess-level-links">
						<?php
						foreach ( $others as $other ) :
							$sellable = ! $other->addon && (float) $other->price > 0 && ! $other->custom_amount_enabled;
							$link     = null !== $level && in_array( $other->id, $level->include_levels, true )
								? 'include'
								: ( null !== $level && $sellable && in_array( $other->id, $level->offer_levels, true ) ? 'offer' : 'none' );
							$choices  = array(
								'none'    => __( 'Not offered', 'paywallproject' ),
								'offer'   => __( 'Sell as add-on', 'paywallproject' ),
								'include' => __( 'Include free', 'paywallproject' ),
							);
							// Same markup as the form fields' Visibility switch above.
							// A level that can't be sold keeps "Sell as add-on", greyed out.
							$no_sale = __( 'Pay-what-you-want and add-on-only levels can’t be sold as an add-on.', 'paywallproject' );
							?>
							<div class="ppaccess-field-row ppaccess-level-link" data-level-id="<?php echo (int) $other->id; ?>">
								<span class="ppaccess-level-link-name"><?php echo esc_html( $other->name ); ?> <span class="ppaccess-level-link-price"><?php echo esc_html( $this->price_summary( $other ) ); ?></span></span>
								<div class="ppaccess-seg" role="radiogroup" aria-label="<?php echo esc_attr( $other->name ); ?>">
									<?php
									foreach ( $choices as $value => $label ) :
										$off = 'offer' === $value && ! $sellable;
										$id  = 'll_' . (int) $other->id . '_' . $value;
										?>
										<input type="radio" id="<?php echo esc_attr( $id ); ?>" name="level_links[<?php echo (int) $other->id; ?>]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $link, $value ); ?><?php disabled( $off ); ?>><label for="<?php echo esc_attr( $id ); ?>"<?php echo $off ? ' title="' . esc_attr( $no_sale ) . '"' : ''; ?>><?php echo esc_html( $label ); ?></label>
									<?php endforeach; ?>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'Sell as add-on: readers on this level can buy it as its own subscription, at its own price. Include free: readers on this level get what it opens at no extra cost, and anyone paying for it as an add-on stops when they move to this level.', 'paywallproject' ); ?></p>
			</div>
		</div>
		<div class="ppaccess-form-row" data-ppaccess-offer-extras>
			<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( 'Products', 'paywallproject' ); ?></span>
			<div>
				<?php if ( array() === $products ) : ?>
					<p class="description" style="margin-top:0">
						<?php
						printf(
							/* translators: %s: link to the Extras screen. */
							esc_html__( 'No products yet. Add them on %s.', 'paywallproject' ),
							'<a href="' . esc_url( $extras ) . '">' . esc_html__( 'Products', 'paywallproject' ) . '</a>'
						);
						?>
					</p>
				<?php else : ?>
					<div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px 18px;max-width:560px">
						<?php foreach ( $products as $product ) : ?>
							<label><input type="checkbox" name="offer_extras[]" value="<?php echo (int) $product->id; ?>" <?php checked( null !== $level && in_array( $product->id, $level->offer_extras, true ) ); ?>> <?php echo esc_html( $product->name ); ?></label>
						<?php endforeach; ?>
					</div>
					<p class="description">
						<?php
						printf(
							/* translators: %s: link to the Extras screen. */
							esc_html__( 'Products are set up on %s.', 'paywallproject' ),
							'<a href="' . esc_url( $extras ) . '">' . esc_html__( 'Products', 'paywallproject' ) . '</a>'
						);
						?>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php $account_only = null !== $level && $level->addons_account_only; ?>
		<div class="ppaccess-form-row">
			<span class="ppaccess-form-row-label" style="font-weight:600"><?php esc_html_e( 'Where to offer them', 'paywallproject' ); ?></span>
			<div>
				<label style="display:block;margin-bottom:4px"><input type="radio" name="addons_offer_at" value="checkout" <?php checked( ! $account_only ); ?>> <?php esc_html_e( 'At checkout and in My Account', 'paywallproject' ); ?></label>
				<label style="display:block"><input type="radio" name="addons_offer_at" value="account" <?php checked( $account_only ); ?>> <?php esc_html_e( 'In My Account only', 'paywallproject' ); ?></label>
				<p class="description"><?php esc_html_e( 'My Account only keeps checkout short: readers subscribe first and add these later from their account.', 'paywallproject' ); ?></p>
			</div>
		</div>
		</div>
		<?php
		$this->close_section();
	}

	/**
	 * "$8.00 / month" for a level, for the add-on lists.
	 *
	 * @param Level $level Level.
	 * @return string
	 */
	private function price_summary( Level $level ): string {
		$price = $this->container->get( CurrencyFormatter::class )->format( (float) $level->price, (string) $level->currency );
		if ( ! $level->recurring ) {
			return $price;
		}
		$count = max( 1, (int) $level->interval_count );
		return 1 === $count
			/* translators: 1: price, 2: billing unit such as "month". */
			? sprintf( __( '%1$s / %2$s', 'paywallproject' ), $price, \PaywallProjectAccess\Support\IntervalLabels::unit( (string) $level->interval ) )
			/* translators: 1: price, 2: number of units, 3: billing unit such as "months". */
			: sprintf( __( '%1$s every %2$d %3$s', 'paywallproject' ), $price, $count, \PaywallProjectAccess\Support\IntervalLabels::unit( (string) $level->interval, $count ) );
	}

	/**
	 * The access rules the level form starts with. A plan with none starts
	 * with one open rule on posts. An add-on starts with none, so it opens
	 * only what the admin gives it.
	 *
	 * @param \PaywallProjectAccess\Domain\Level|null $level The level being edited, or null for a new one.
	 * @return array<int,array<string,mixed>>
	 */
	public static function default_access_rules( ?\PaywallProjectAccess\Domain\Level $level ): array {
		if ( $level && ! empty( $level->access_rules ) ) {
			return (array) $level->access_rules;
		}
		if ( $level && $level->addon ) {
			return array();
		}
		return array(
			array(
				'allowed'   => -1,
				'post_type' => 'post',
				'taxonomy'  => '',
				'term'      => 0,
			),
		);
	}

	/**
	 * The "Post types granted" and "Access options" rows. Levels and extras
	 * that open content use the same fields, posted as post_types[] and
	 * access_rules[].
	 *
	 * @param Level|null $level       Level being edited, or null for a new one.
	 * @param bool       $allow_empty Whether no access options is allowed (an extra opens only what it is given).
	 * @return void
	 */
	public function render_access_fields( ?Level $level, bool $allow_empty = false ): void {
		?>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Post types granted', 'paywallproject' ); ?></label>
				<div>
					<?php
					$selected = $level ? $level->post_types : array( 'post' );
					foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $obj ) {
						printf(
							'<label style="display:block"><input type="checkbox" name="post_types[]" value="%1$s" %2$s> %3$s</label>',
							esc_attr( $name ),
							in_array( $name, $selected, true ) ? 'checked' : '',
							esc_html( $obj->labels->singular_name )
						);
					}
					?>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Access options', 'paywallproject' ); ?></label>
				<div class="ppaccess-access-rules">
					<p class="description"><?php esc_html_e( 'Each row grants access to N posts of a given post type, optionally narrowed to a taxonomy term. Choose Unlimited for full access or Limit to… to cap the count. Rules are evaluated top to bottom.', 'paywallproject' ); ?></p>
					<table class="ppaccess-access-rules-table" data-rules-table <?php echo $allow_empty ? 'data-rules-allow-empty' : ''; ?>>
						<thead>
							<tr>
								<th style="width:280px"><?php esc_html_e( 'Number allowed', 'paywallproject' ); ?></th>
								<th style="width:160px"><?php esc_html_e( 'Post type', 'paywallproject' ); ?></th>
								<th><?php esc_html_e( 'Taxonomy term', 'paywallproject' ); ?></th>
								<th style="width:40px"></th>
							</tr>
						</thead>
						<tbody data-rules-body>
							<?php
							$prefilled = ! $level || empty( $level->access_rules );
							foreach ( ( $level || ! $allow_empty ) ? self::default_access_rules( $level ) : array() as $idx => $rule ) {
								$this->render_rule_row( (int) $idx, (array) $rule, false, $prefilled );
							}
							?>
						</tbody>
					</table>
					<p>
						<button type="button" class="button" data-rules-add><?php esc_html_e( '+ Add access option', 'paywallproject' ); ?></button>
					</p>
					<template data-rules-template>
						<?php
						$this->render_rule_row(
							0,
							array(
								'allowed'   => -1,
								'post_type' => 'post',
								'taxonomy'  => '',
								'term'      => 0,
							),
							true
						);
						?>
					</template>
				</div>
			</div>
		<?php
	}

	/**
	 * Renders a single restriction rule row.
	 *
	 * @param int                 $index        Row index.
	 * @param array<string,mixed> $rule         Rule data.
	 * @param bool                $is_template  Whether this is a JS template row.
	 * @param bool                $is_prefilled Whether the row is a default the admin has not touched, which goes when the level becomes an add-on.
	 * @return void
	 */
	private function render_rule_row( int $index, array $rule, bool $is_template = false, bool $is_prefilled = false ): void {
		$allowed   = isset( $rule['allowed'] ) ? (int) $rule['allowed'] : -1;
		$post_type = isset( $rule['post_type'] ) ? (string) $rule['post_type'] : 'post';
		$taxonomy  = isset( $rule['taxonomy'] ) ? (string) $rule['taxonomy'] : '';
		$term      = isset( $rule['term'] ) ? (int) $rule['term'] : 0;
		$idx       = $is_template ? '__INDEX__' : (string) $index;

		// Split the legacy single int into a "mode + count" pair the UI can render.
		$mode  = -1 === $allowed ? 'unlimited' : 'limit';
		$count = $allowed > 0 ? $allowed : ( 0 === $allowed ? 0 : 1 );
		?>
		<tr data-rules-row <?php echo $is_prefilled ? 'data-rules-prefilled' : ''; ?>>
			<td>
				<div style="display:flex;gap:6px;align-items:center;flex-wrap:nowrap">
					<select data-allowed-mode style="flex:0 0 130px;min-width:130px">
						<option value="unlimited" <?php selected( 'unlimited', $mode ); ?>><?php esc_html_e( 'Unlimited', 'paywallproject' ); ?></option>
						<option value="limit" <?php selected( 'limit', $mode ); ?>><?php esc_html_e( 'Limit to…', 'paywallproject' ); ?></option>
					</select>
					<input type="number" data-allowed-count min="0" value="<?php echo esc_attr( (string) $count ); ?>" style="flex:0 0 80px;width:80px;<?php echo 'limit' === $mode ? '' : 'display:none'; ?>" aria-label="<?php esc_attr_e( 'Number of posts allowed', 'paywallproject' ); ?>">
					<input type="hidden" name="access_rules[<?php echo esc_attr( $idx ); ?>][allowed]" value="<?php echo esc_attr( (string) $allowed ); ?>" data-allowed-value>
				</div>
			</td>
			<td>
				<select name="access_rules[<?php echo esc_attr( $idx ); ?>][post_type]" data-rule-post-type>
					<?php foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $obj ) : ?>
						<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $post_type === $name ); ?>><?php echo esc_html( $obj->labels->singular_name ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
			<td>
				<select name="access_rules[<?php echo esc_attr( $idx ); ?>][term]" data-rule-term>
					<option value="0"><?php esc_html_e( 'Any', 'paywallproject' ); ?></option>
					<?php
					$taxonomies = get_object_taxonomies( $post_type, 'objects' );
					foreach ( $taxonomies as $tax_name => $tax_obj ) {
						if ( ! $tax_obj->public ) {
							continue;
						}
						echo '<optgroup label="' . esc_attr( $tax_obj->labels->name ) . '" data-tax="' . esc_attr( $tax_name ) . '">';
						$terms = get_terms(
							array(
								'taxonomy'   => $tax_name,
								'hide_empty' => false,
								'number'     => 200,
							)
						);
						if ( is_array( $terms ) ) {
							foreach ( $terms as $t ) {
								if ( ! $t instanceof \WP_Term ) {
									continue;
								}
								$is_selected = ( $taxonomy === $tax_name && $term === $t->term_id );
								printf(
									'<option value="%1$d" data-tax="%2$s" %3$s>%4$s</option>',
									(int) $t->term_id,
									esc_attr( $tax_name ),
									$is_selected ? 'selected' : '',
									esc_html( $t->name )
								);
							}
						}
						echo '</optgroup>';
					}
					?>
				</select>
				<input type="hidden" name="access_rules[<?php echo esc_attr( $idx ); ?>][taxonomy]" value="<?php echo esc_attr( $taxonomy ); ?>" data-rule-taxonomy>
			</td>
			<td>
				<button type="button" class="button-link button-link-delete ppaccess-link-delete" data-rules-remove aria-label="<?php esc_attr_e( 'Remove access option', 'paywallproject' ); ?>">×</button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Returns a human-readable interval label for a level.
	 *
	 * @param \PaywallProjectAccess\Domain\Level $level Level object.
	 * @return string
	 */
	private function format_interval( \PaywallProjectAccess\Domain\Level $level ): string {
		if ( $level->price <= 0 && ! $level->recurring ) {
			return __( 'Free', 'paywallproject' );
		}
		if ( $level->recurring ) {
			$count = max( 1, (int) $level->interval_count );
			return sprintf( '%d %s', $count, $level->interval . ( $count > 1 ? 's' : '' ) );
		}
		if ( (int) $level->interval_count <= 0 ) {
			return __( 'Lifetime', 'paywallproject' );
		}
		return sprintf( '%d %s', (int) $level->interval_count, $level->interval . ( $level->interval_count > 1 ? 's' : '' ) );
	}

	/**
	 * Returns a human-readable trial label for a level.
	 *
	 * @param \PaywallProjectAccess\Domain\Level $level Level object.
	 * @return string
	 */
	private function format_trial( \PaywallProjectAccess\Domain\Level $level ): string {
		$type = (string) ( $level->trial_type ?? 'none' );
		if ( 'free' === $type && (int) $level->trial_days > 0 ) {
			return sprintf( /* translators: %d: number of free trial days */ __( '%d days free', 'paywallproject' ), (int) $level->trial_days );
		}
		if ( 'paid_delay' === $type && (int) $level->trial_period_count > 0 ) {
			/** @var \PaywallProjectAccess\Support\CurrencyFormatter $fmt */
			$fmt = $this->container->get( \PaywallProjectAccess\Support\CurrencyFormatter::class );
			return sprintf(
				/* translators: 1: upfront amount, 2: delay count, 3: delay unit */
				__( '%1$s upfront, billing in %2$d %3$s(s)', 'paywallproject' ),
				$fmt->format( $level->trial_amount, $level->currency ),
				(int) $level->trial_period_count,
				$level->trial_period_unit
			);
		}
		if ( (int) $level->trial_days > 0 ) {
			return sprintf( /* translators: %d: number of free trial days */ __( '%d days free', 'paywallproject' ), (int) $level->trial_days );
		}
		return '—';
	}
}
