<?php
/**
 * Coupons admin page (list + create/edit form).
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\ListTables\CouponsListTable;
use PaywallProjectAccess\Subscriptions\CouponDuration;
use PaywallProjectAccess\Subscriptions\CouponRepository;
use PaywallProjectAccess\Subscriptions\LevelRepository;

/**
 * Coupons admin page (list + create/edit form).
 *
 * @package PaywallProjectAccess
 */
final class CouponsPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-coupons';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Coupons';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Create discount codes, set redemption limits, and scope them to specific levels.';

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

		/** @var CouponRepository $repo */
		$repo = $this->container->get( CouponRepository::class );

		if ( in_array( $action, array( 'edit', 'new' ), true ) ) {
			$row = 'edit' === $action ? $repo->find( $id ) : null;
			$this->render_form( $row );
			return;
		}

		printf(
			'<div class="ppaccess-table-toolbar"><a class="ppaccess-button" href="%1$s">%2$s</a></div>',
			esc_url(
				add_query_arg(
					array(
						'page'   => $this->slug,
						'action' => 'new',
					),
					admin_url( 'admin.php' )
				)
			),
			esc_html__( 'Add coupon', 'paywallproject' )
		);
		$table = new CouponsListTable();
		$table->prepare_items();
		$table->display();
	}

	/**
	 * Renders the coupon create/edit form.
	 *
	 * @param array<string,mixed>|null $row Existing coupon row, or null for new.
	 * @return void
	 */
	private function render_form( ?array $row ): void {
		$is_edit = is_array( $row );
		/** @var LevelRepository $levels_repo */
		$levels_repo  = $this->container->get( LevelRepository::class );
		$level_ids    = $is_edit && ! empty( $row['level_ids'] ) ? (array) json_decode( (string) $row['level_ids'], true ) : array();
		$level_ids    = array_map( 'absint', $level_ids );
		$levels       = $levels_repo->all();
		$cancel_url   = add_query_arg( array( 'page' => $this->slug ), admin_url( 'admin.php' ) );
		$current_type = $is_edit ? (string) $row['type'] : 'percent';
		$duration     = CouponDuration::from_input( $is_edit ? ( $row['duration'] ?? '' ) : '', $is_edit ? ( $row['duration_in_months'] ?? 0 ) : 0 );
		$is_repeating = CouponDuration::REPEATING === $duration['duration'];
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-coupon-form">
			<?php wp_nonce_field( 'ppaccess_save_coupon' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_coupon">
			<?php if ( $is_edit ) : ?>
				<input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
			<?php endif; ?>

			<div class="ppaccess-page-toolbar" style="display:flex;justify-content:flex-end;gap:8px;margin-bottom:16px">
				<a class="button button-secondary" href="<?php echo esc_url( $cancel_url ); ?>"><?php esc_html_e( 'Cancel', 'paywallproject' ); ?></a>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save coupon', 'paywallproject' ); ?></button>
			</div>

			<div class="ppaccess-card" style="padding:24px">
				<h2 style="margin:0 0 18px 0;font-size:16px;font-weight:600"><?php echo $is_edit ? esc_html__( 'Edit coupon', 'paywallproject' ) : esc_html__( 'New coupon', 'paywallproject' ); ?></h2>

				<div class="ppaccess-form-row">
					<label for="code"><?php esc_html_e( 'Code', 'paywallproject' ); ?></label>
					<div>
						<div style="display:flex;gap:8px;align-items:stretch;flex-wrap:wrap">
							<input id="code" name="code" type="text" class="regular-text" required value="<?php echo $is_edit ? esc_attr( (string) $row['code'] ) : ''; ?>" placeholder="<?php esc_attr_e( 'e.g. SUMMER25', 'paywallproject' ); ?>" style="flex:1;min-width:240px" data-ppaccess-coupon-code>
							<button type="button" class="button button-secondary" data-ppaccess-coupon-generate style="display:inline-flex;align-items:center;gap:6px;line-height:1">
								<span class="dashicons dashicons-update" style="font-size:16px;width:16px;height:16px;line-height:1"></span>
								<span><?php esc_html_e( 'Generate', 'paywallproject' ); ?></span>
							</button>
						</div>
						<p class="description"><?php esc_html_e( 'Use letters, numbers, hyphens, or underscores.', 'paywallproject' ); ?></p>
					</div>
				</div>

				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Type', 'paywallproject' ); ?></label>
					<div>
						<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;max-width:520px;align-items:start">
							<div>
								<label for="type" style="display:block;font-weight:500;margin-bottom:4px;font-size:13px"><?php esc_html_e( 'Discount type', 'paywallproject' ); ?></label>
								<select id="type" name="type" data-ppaccess-coupon-type style="width:100%">
									<option value="percent" <?php selected( $current_type, 'percent' ); ?>><?php esc_html_e( 'Percent', 'paywallproject' ); ?></option>
									<option value="fixed" <?php selected( $current_type, 'fixed' ); ?>><?php esc_html_e( 'Fixed amount', 'paywallproject' ); ?></option>
								</select>
							</div>
							<div>
								<label for="value" style="display:block;font-weight:500;margin-bottom:4px;font-size:13px"><?php esc_html_e( 'Value', 'paywallproject' ); ?></label>
								<div style="position:relative">
									<input id="value" name="value" type="number" step="0.01" min="0" required value="<?php echo $is_edit ? esc_attr( (string) $row['value'] ) : ''; ?>" placeholder="<?php echo 'percent' === $current_type ? '25' : '5.00'; ?>" data-ppaccess-coupon-value data-placeholder-percent="25" data-placeholder-fixed="5.00" style="width:100%;padding-right:32px">
									<span data-ppaccess-coupon-suffix style="position:absolute;right:10px;top:50%;transform:translateY(-50%);color:#64748b;font-size:13px;pointer-events:none"><?php echo 'percent' === $current_type ? '%' : '$'; ?></span>
								</div>
							</div>
						</div>
						<p class="description"><?php esc_html_e( 'Choose percent or fixed amount, then enter the discount value.', 'paywallproject' ); ?></p>
					</div>
				</div>

				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Duration', 'paywallproject' ); ?></label>
					<div>
						<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;max-width:520px;align-items:start">
							<div>
								<label for="duration" style="display:block;font-weight:500;margin-bottom:4px;font-size:13px"><?php esc_html_e( 'Applies to', 'paywallproject' ); ?></label>
								<select id="duration" name="duration" data-ppaccess-coupon-duration style="width:100%">
									<option value="<?php echo esc_attr( CouponDuration::ONCE ); ?>" <?php selected( $duration['duration'], CouponDuration::ONCE ); ?>><?php esc_html_e( 'First payment only', 'paywallproject' ); ?></option>
									<option value="<?php echo esc_attr( CouponDuration::REPEATING ); ?>" <?php selected( $duration['duration'], CouponDuration::REPEATING ); ?>><?php esc_html_e( 'A number of months', 'paywallproject' ); ?></option>
									<option value="<?php echo esc_attr( CouponDuration::FOREVER ); ?>" <?php selected( $duration['duration'], CouponDuration::FOREVER ); ?>><?php esc_html_e( 'Every payment', 'paywallproject' ); ?></option>
								</select>
							</div>
							<div data-ppaccess-coupon-months <?php echo $is_repeating ? '' : 'hidden'; ?>>
								<label for="duration_in_months" style="display:block;font-weight:500;margin-bottom:4px;font-size:13px"><?php esc_html_e( 'Months', 'paywallproject' ); ?></label>
								<input id="duration_in_months" name="duration_in_months" type="number" min="1" max="<?php echo (int) CouponDuration::MAX_MONTHS; ?>" step="1" value="<?php echo $is_repeating ? (int) $duration['duration_in_months'] : ''; ?>" placeholder="3" <?php echo $is_repeating ? 'required' : 'disabled'; ?> style="width:100%">
							</div>
						</div>
						<p class="description"><?php esc_html_e( 'How long the discount lasts on recurring levels. One-time purchases are always discounted once. Changing this only affects new redemptions — subscribers who already used the code keep the terms they signed up with.', 'paywallproject' ); ?></p>
					</div>
				</div>

				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Limits', 'paywallproject' ); ?></label>
					<div>
						<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;max-width:520px">
							<div>
								<label for="max_redemptions" style="display:block;font-weight:500;margin-bottom:4px;font-size:13px"><?php esc_html_e( 'Max redemptions', 'paywallproject' ); ?></label>
								<input id="max_redemptions" name="max_redemptions" type="number" min="0" value="<?php echo $is_edit ? esc_attr( (string) $row['max_redemptions'] ) : ''; ?>" placeholder="<?php esc_attr_e( 'e.g. 100', 'paywallproject' ); ?>" style="width:100%">
							</div>
							<div>
								<label for="expires_at" style="display:block;font-weight:500;margin-bottom:4px;font-size:13px"><?php esc_html_e( 'Expires', 'paywallproject' ); ?></label>
								<input id="expires_at" name="expires_at" type="date" value="<?php echo $is_edit && $row['expires_at'] ? esc_attr( wp_date( 'Y-m-d', strtotime( (string) $row['expires_at'] ) ) ) : ''; ?>" style="width:100%">
							</div>
						</div>
						<p class="description"><?php esc_html_e( 'Leave blank for no redemption cap or no expiration.', 'paywallproject' ); ?></p>
					</div>
				</div>

				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Limit to levels', 'paywallproject' ); ?></label>
					<div>
						<?php if ( empty( $levels ) ) : ?>
							<p class="description"><?php esc_html_e( 'No levels yet. Create one on the Levels page first.', 'paywallproject' ); ?></p>
						<?php else : ?>
							<div class="ppaccess-coupon-level-tiles" style="display:flex;flex-direction:column;gap:8px;max-width:520px">
								<?php
								foreach ( $levels as $l ) :
									$is_checked = in_array( (int) $l->id, $level_ids, true );
									?>
									<label class="ppaccess-coupon-level-tile <?php echo $is_checked ? 'is-checked' : ''; ?>" style="display:flex;align-items:center;gap:10px;padding:12px 14px;border:1px solid <?php echo $is_checked ? '#1e2747' : '#dcdcde'; ?>;border-radius:6px;cursor:pointer;background:#fff;transition:border-color .12s,box-shadow .12s">
										<input type="checkbox" name="level_ids[]" value="<?php echo (int) $l->id; ?>" <?php checked( $is_checked ); ?> style="margin:0">
										<span style="font-weight:500"><?php echo esc_html( $l->name ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>
							<p class="description"><?php esc_html_e( 'Leave all levels unchecked to allow this coupon on every level.', 'paywallproject' ); ?></p>
						<?php endif; ?>
					</div>
				</div>

				<div style="display:flex;gap:12px;align-items:center;margin-top:20px;padding-top:20px;border-top:1px solid var(--ppaccess-border)">
					<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save coupon', 'paywallproject' ); ?></button>
					<a href="<?php echo esc_url( $cancel_url ); ?>" style="color:var(--ppaccess-primary);text-decoration:none"><?php esc_html_e( 'Cancel', 'paywallproject' ); ?></a>
				</div>
			</div>
		</form>

		<?php
		\PaywallProjectAccess\Support\InlineAssets::style(
			<<<'PPACCESS_CSS'
			.ppaccess-coupon-level-tile:hover { border-color:#94a3b8 !important; }
			.ppaccess-coupon-level-tile.is-checked { box-shadow:0 0 0 1px #1e2747; background:#f8fafc !important; }
			PPACCESS_CSS
		);
		?>

		<?php
		\PaywallProjectAccess\Support\InlineAssets::script(
			<<<'PPACCESS_JS'
		(function () {
			var typeEl   = document.querySelector('[data-ppaccess-coupon-type]');
			var suffixEl = document.querySelector('[data-ppaccess-coupon-suffix]');
			var valueEl  = document.querySelector('[data-ppaccess-coupon-value]');
			if (typeEl && suffixEl) {
				typeEl.addEventListener('change', function () {
					var isPercent = typeEl.value === 'percent';
					suffixEl.textContent = isPercent ? '%' : '$';
					if (valueEl) {
						valueEl.placeholder = isPercent
							? (valueEl.getAttribute('data-placeholder-percent') || '')
							: (valueEl.getAttribute('data-placeholder-fixed') || '');
					}
				});
			}

			var durationEl = document.querySelector('[data-ppaccess-coupon-duration]');
			var monthsWrap = document.querySelector('[data-ppaccess-coupon-months]');
			if (durationEl && monthsWrap) {
				durationEl.addEventListener('change', function () {
					var repeating = durationEl.value === 'repeating';
					var monthsEl  = monthsWrap.querySelector('input');
					monthsWrap.hidden = !repeating;
					if (monthsEl) {
						monthsEl.disabled = !repeating;
						monthsEl.required = repeating;
						if (repeating) { monthsEl.focus(); }
					}
				});
			}

			var genBtn  = document.querySelector('[data-ppaccess-coupon-generate]');
			var codeEl  = document.querySelector('[data-ppaccess-coupon-code]');
			if (genBtn && codeEl) {
				genBtn.addEventListener('click', function () {
					var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
					var out   = '';
					for (var i = 0; i < 8; i++) {
						out += chars.charAt(Math.floor(Math.random() * chars.length));
					}
					codeEl.value = out;
					codeEl.focus();
				});
			}

			document.querySelectorAll('.ppaccess-coupon-level-tile input[type="checkbox"]').forEach(function (cb) {
				cb.addEventListener('change', function () {
					var tile = cb.closest('.ppaccess-coupon-level-tile');
					if (!tile) { return; }
					tile.classList.toggle('is-checked', cb.checked);
					tile.style.borderColor = cb.checked ? '#1e2747' : '#dcdcde';
				});
			});
		})();
		PPACCESS_JS
		);
		?>
		<?php
	}
}
