<?php
/**
 * Top-level Restrictions admin page.
 *
 * Sectioned layout (Metering, Article detection, Restriction rules,
 * Counting behavior, Lead-in and bypass) — each in its
 * own card so settings are easier to scan than a single linear form.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\ContentSelector;
use PaywallProjectAccess\Support\Settings;

/**
 * Content restrictions admin page.
 *
 * @package PaywallProjectAccess
 */
final class RestrictionsPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-restrictions';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Content restrictions';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Decide which post types, taxonomies, and visitors hit the paywall.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();
		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );

		$rules        = (array) $settings->get( 'content_restrictions', array() );
		$bypass_roles = (array) $settings->get( 'bypass_restriction_roles', array( 'administrator', 'editor' ) );
		$bypass_cats  = array_map( 'absint', (array) $settings->get( 'bypass_categories', array() ) );
		$bypass_tags  = array_map( 'absint', (array) $settings->get( 'bypass_tags', array() ) );
		$period_value = max( 1, (int) $settings->get( 'meter_period_value', 30 ) );
		$period_unit  = (string) $settings->get( 'meter_period_unit', 'days' );
		$js_post_sel  = ContentSelector::resolve( (string) $settings->get( 'js_post_container', ContentSelector::DEFAULT ) );
		$js_page_sel  = ContentSelector::resolve( (string) $settings->get( 'js_page_container', ContentSelector::DEFAULT ) );
		$row_renderer = new SettingsPage( $this->container );

		/** @var LevelRepository $level_repo */
		$level_repo     = $this->container->get( LevelRepository::class );
		$free_levels    = array_filter( $level_repo->all(), static fn( $l ) => $l->is_free() );
		$lapsed_enabled = (int) $settings->get( 'lapsed_free_access_enabled', 0 );
		$lapsed_level   = (int) $settings->get( 'lapsed_free_access_level', 0 );

		$reset_url = wp_nonce_url(
			add_query_arg( array( 'action' => 'ppaccess_reset_restrictions' ), admin_url( 'admin-post.php' ) ),
			'ppaccess_reset_restrictions'
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-restrictions-form">
			<?php wp_nonce_field( 'ppaccess_save_settings' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_settings">
			<input type="hidden" name="tab" value="restrictions">
			<input type="hidden" name="redirect_to" value="<?php echo esc_attr( $this->slug ); ?>">

			<div class="ppaccess-page-toolbar" style="display:flex;justify-content:flex-end;gap:8px;margin-bottom:16px">
				<a class="button button-secondary" href="<?php echo esc_url( $reset_url ); ?>" onclick="return confirm('<?php esc_attr_e( 'Reset all restriction settings to defaults?', 'paywallproject' ); ?>');"><?php esc_html_e( 'Reset changes', 'paywallproject' ); ?></a>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save changes', 'paywallproject' ); ?></button>
			</div>

			<div class="ppaccess-section-intro" style="background:#f0f6fc;border:1px solid #c5d9ed;border-radius:6px;padding:12px 16px;margin-bottom:16px;display:flex;gap:10px;align-items:flex-start">
				<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2271b1" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;margin-top:1px"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
				<p style="margin:0;font-size:13px;color:#1f2937"><?php esc_html_e( 'Use the settings below to set your content restrictions. You can also set individual post restrictions in the Visibility metabox on each post.', 'paywallproject' ); ?></p>
			</div>

			<?php $this->open_section( __( 'Metering', 'paywallproject' ) ); ?>
				<?php $this->row_label( __( 'Limited article window', 'paywallproject' ) ); ?>
				<div>
					<input name="meter_period_value" type="number" min="1" value="<?php echo esc_attr( (string) $period_value ); ?>" style="width:90px">
					<select name="meter_period_unit">
						<?php
						foreach ( array(
							'hours'  => 'Hour(s)',
							'days'   => 'Day(s)',
							'weeks'  => 'Week(s)',
							'months' => 'Month(s)',
						) as $key => $label ) :
							?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $period_unit, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'How long a viewed-article entry stays counted before the meter forgets it.', 'paywallproject' ); ?></p>
				</div>
			<?php
			$this->close_row();
			$this->close_section();
			?>

			<?php $this->open_section( __( 'Article detection', 'paywallproject' ) ); ?>
				<?php $this->row_label( __( 'Article container selector (posts)', 'paywallproject' ) ); ?>
				<div>
					<input type="text" name="js_post_container" value="<?php echo esc_attr( $js_post_sel ); ?>" class="regular-text">
					<p class="description"><?php esc_html_e( 'CSS selector for the post body. The resolver hides this container until it decides whether to show the article or the paywall.', 'paywallproject' ); ?></p>
				</div>
			<?php $this->close_row(); ?>
				<?php $this->row_label( __( 'Article container selector (pages)', 'paywallproject' ) ); ?>
				<div>
					<input type="text" name="js_page_container" value="<?php echo esc_attr( $js_page_sel ); ?>" class="regular-text">
					<p class="description"><?php esc_html_e( 'CSS selector for page body content. Defaults match most themes.', 'paywallproject' ); ?></p>
				</div>
			<?php
			$this->close_row();
			$this->close_section();
			?>

			<?php $this->open_section( __( 'Restriction rules', 'paywallproject' ) ); ?>
				<div style="grid-column:span 2">
					<div class="ppaccess-restrictions">
						<table class="ppaccess-access-rules-table" data-rules-table data-rules-allow-empty>
							<thead>
								<tr>
									<th style="width:200px"><?php esc_html_e( 'Post type', 'paywallproject' ); ?></th>
									<th><?php esc_html_e( 'Taxonomy', 'paywallproject' ); ?> <span class="ppaccess-muted"><?php esc_html_e( 'category, tag, etc.', 'paywallproject' ); ?></span></th>
									<th style="width:120px"><?php esc_html_e( 'Number allowed', 'paywallproject' ); ?></th>
									<th style="width:40px"></th>
								</tr>
							</thead>
							<tbody data-rules-body>
								<?php
								foreach ( $rules as $i => $rule ) {
									$row_renderer->render_restriction_row( (int) $i, (array) $rule );
								}
								?>
							</tbody>
						</table>
						<template data-rules-template>
							<?php
							$row_renderer->render_restriction_row(
								0,
								array(
									'post_type' => 'post',
									'taxonomy'  => '',
									'term'      => 0,
									'allowed'   => 1,
								),
								true
							);
							?>
						</template>
						<p style="margin-top:12px">
							<button type="button" class="button" data-rules-add><?php esc_html_e( '+ Add restricted content', 'paywallproject' ); ?></button>
						</p>
						<p class="description"><?php esc_html_e( 'When no rules are added, all content is allowed. Add a rule to restrict matching content; Number Allowed is the free article allowance before the paywall appears.', 'paywallproject' ); ?></p>
					</div>
				</div>
			<?php $this->close_section(); ?>

			<?php $this->open_section( __( 'Counting behavior', 'paywallproject' ) ); ?>
				<?php $this->row_label( __( 'Combined restrictions', 'paywallproject' ) ); ?>
				<div>
					<label><input type="checkbox" name="combined_restrictions" value="1" <?php checked( (int) $settings->get( 'combined_restrictions' ), 1 ); ?>> <?php esc_html_e( 'Use a single counter across all restriction rows. When off, each row counts independently.', 'paywallproject' ); ?></label>
				</div>
			<?php $this->close_row(); ?>
			<?php
			$this->close_row();
			$this->close_section();
			?>

			<?php $this->open_section( __( 'Lapsed access', 'paywallproject' ) ); ?>
				<?php $this->row_label( __( 'Free-level fallback', 'paywallproject' ) ); ?>
				<div>
					<label><input type="checkbox" name="lapsed_free_access_enabled" value="1" <?php checked( $lapsed_enabled, 1 ); ?>> <?php esc_html_e( 'Let past-due, canceled, or expired subscribers on a paid level see whatever a free level can access.', 'paywallproject' ); ?></label>
				</div>
				<?php $this->row_label( __( 'Free level to mirror', 'paywallproject' ) ); ?>
				<div>
					<select name="lapsed_free_access_level">
						<option value="0"><?php esc_html_e( '— Select a free level —', 'paywallproject' ); ?></option>
						<?php foreach ( $free_levels as $fl ) : ?>
							<option value="<?php echo (int) $fl->id; ?>" <?php selected( $lapsed_level, (int) $fl->id ); ?>><?php echo esc_html( $fl->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description" style="margin:6px 0 0"><?php esc_html_e( 'Lapsed paid subscribers will see exactly what this level can access. Their status and level are unchanged — this only widens what they can read.', 'paywallproject' ); ?></p>
				</div>
			<?php $this->close_section(); ?>

			<?php $this->open_section( __( 'Lead-in and bypass', 'paywallproject' ) ); ?>
				<?php $this->row_label( __( 'Lead-in word count', 'paywallproject' ) ); ?>
				<div>
					<input type="number" name="lead_in_words" min="0" value="<?php echo esc_attr( (string) (int) $settings->get( 'lead_in_words', 75 ) ); ?>" style="width:90px">
					<p class="description"><?php esc_html_e( 'Number of words shown before the subscribe box. Works regardless of how the content is formatted (single paragraph, many paragraphs, or pasted text).', 'paywallproject' ); ?></p>
				</div>
			<?php $this->close_row(); ?>
				<?php $this->row_label( __( 'Free window (days)', 'paywallproject' ) ); ?>
				<div>
					<input type="number" name="free_window_days" min="0" value="<?php echo esc_attr( (string) (int) $settings->get( 'free_window_days', 0 ) ); ?>" style="width:90px">
					<p class="description"><?php esc_html_e( 'Keep rule-restricted posts free for this many days after their publish date, then gate them normally (paywall or free registration). 0 disables the window. Does not affect posts explicitly set to "Always require" or specific levels — those always gate. Note: if you run a full-page cache, cached copies may stay free past the window until purged.', 'paywallproject' ); ?></p>
				</div>
			<?php $this->close_row(); ?>
				<?php $this->row_label( __( 'Bypass restrictions', 'paywallproject' ) ); ?>
				<div>
					<?php
					if ( ! function_exists( 'wp_roles' ) ) {
						require_once ABSPATH . 'wp-includes/class-wp-roles.php';
					}
					$all_roles = wp_roles()->roles ?? array();
					echo '<div class="ppaccess-check-grid">';
					foreach ( $all_roles as $role_key => $role_obj ) {
						$is_admin = 'administrator' === $role_key;
						$checked  = $is_admin || in_array( $role_key, $bypass_roles, true );
						printf(
							'<label title="%4$s"><input type="checkbox" name="bypass_restriction_roles[]" value="%1$s" %2$s %3$s> %4$s</label>',
							esc_attr( $role_key ),
							$checked ? 'checked' : '',
							$is_admin ? 'disabled' : '',
							esc_html( $role_obj['name'] ?? $role_key )
						);
					}
					echo '</div>';
					if ( ! in_array( 'administrator', $bypass_roles, true ) ) {
						echo '<input type="hidden" name="bypass_restriction_roles[]" value="administrator">';
					}
					?>
					<p class="description"><?php esc_html_e( 'Selected roles always bypass the paywall. Administrator is always included.', 'paywallproject' ); ?></p>
				</div>
			<?php $this->close_row(); ?>
				<?php $this->row_label( __( 'Bypass categories', 'paywallproject' ) ); ?>
				<div>
					<?php
					$all_cats = get_terms(
						array(
							'taxonomy'   => 'category',
							'hide_empty' => false,
							'orderby'    => 'name',
							'order'      => 'ASC',
						)
					);
					if ( ! is_wp_error( $all_cats ) && ! empty( $all_cats ) ) {
						?>
						<input
							type="text"
							class="ppaccess-check-filter"
							placeholder="<?php esc_attr_e( 'Filter categories…', 'paywallproject' ); ?>"
							aria-label="<?php esc_attr_e( 'Filter categories', 'paywallproject' ); ?>"
							oninput="(function(v,g){Array.from(g.querySelectorAll('label')).forEach(function(l){l.hidden=!l.textContent.trim().toLowerCase().includes(v.toLowerCase());})})(this.value,this.nextElementSibling)"
						>
						<div class="ppaccess-check-grid">
							<?php
							foreach ( $all_cats as $cat ) {
								printf(
									'<label title="%3$s"><input type="checkbox" name="bypass_categories[]" value="%1$s" %2$s> %3$s</label>',
									esc_attr( (string) $cat->term_id ),
									in_array( (int) $cat->term_id, $bypass_cats, true ) ? 'checked' : '',
									esc_html( $cat->name )
								);
							}
							?>
						</div>
						<?php
					} else {
						echo '<p class="description">' . esc_html__( 'No categories found.', 'paywallproject' ) . '</p>';
					}
					?>
					<p class="description"><?php esc_html_e( 'Posts in selected categories always bypass the paywall, regardless of restriction rules.', 'paywallproject' ); ?></p>
				</div>
			<?php $this->close_row(); ?>
				<?php $this->row_label( __( 'Bypass tags', 'paywallproject' ) ); ?>
				<div>
					<?php
					$all_tags = get_terms(
						array(
							'taxonomy'   => 'post_tag',
							'hide_empty' => false,
							'orderby'    => 'name',
							'order'      => 'ASC',
						)
					);
					if ( ! is_wp_error( $all_tags ) && ! empty( $all_tags ) ) {
						$tag_limit   = 20;
						$extra_count = max( 0, count( $all_tags ) - $tag_limit );
						?>
						<input
							type="text"
							class="ppaccess-check-filter"
							placeholder="<?php esc_attr_e( 'Filter tags…', 'paywallproject' ); ?>"
							aria-label="<?php esc_attr_e( 'Filter tags', 'paywallproject' ); ?>"
							oninput="ppAccessTagFilter(this)"
						>
						<div class="ppaccess-check-grid" id="ppaccess-tags-grid">
							<?php
							$visible_count = 0;
							foreach ( $all_tags as $i => $tag ) {
								$is_checked = in_array( (int) $tag->term_id, $bypass_tags, true );
								$is_extra   = ! $is_checked && $visible_count >= $tag_limit;
								if ( ! $is_extra ) {
									++$visible_count;
								}
								printf(
									'<label title="%3$s"%4$s><input type="checkbox" name="bypass_tags[]" value="%1$s" %2$s> %3$s</label>',
									esc_attr( (string) $tag->term_id ),
									$is_checked ? 'checked' : '',
									esc_html( $tag->name ),
									$is_extra ? ' data-pp-extra="1" hidden' : ''
								);
							}
							?>
						</div>
						<?php if ( $extra_count > 0 ) : ?>
						<a href="#" id="ppaccess-tags-see-more" onclick="ppAccessTagSeeMore(this);return false;" style="font-size:12px;display:inline-block;margin-bottom:8px">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of hidden tags */
									_n( 'See %d more tag…', 'See %d more tags…', $extra_count, 'paywallproject' ),
									$extra_count
								)
							);
							?>
						</a>
							<?php
							\PaywallProjectAccess\Support\InlineAssets::script(
								<<<'PPACCESS_JS'
						function ppAccessTagFilter(input) {
							var grid    = document.getElementById('ppaccess-tags-grid');
							var seeMore = document.getElementById('ppaccess-tags-see-more');
							var v       = input.value.toLowerCase().trim();
							var labels  = Array.from(grid.querySelectorAll('label'));
							var expanded = grid.dataset.ppExpanded === '1';
							if (v) {
								if (seeMore) seeMore.hidden = true;
								labels.forEach(function(l) { l.hidden = !l.textContent.trim().toLowerCase().includes(v); });
							} else {
								labels.forEach(function(l) { l.hidden = l.dataset.ppExtra === '1' && !expanded; });
								if (seeMore) seeMore.hidden = expanded;
							}
						}
						function ppAccessTagSeeMore(link) {
							var grid = document.getElementById('ppaccess-tags-grid');
							grid.dataset.ppExpanded = '1';
							Array.from(grid.querySelectorAll('label[data-pp-extra]')).forEach(function(l) { l.hidden = false; });
							link.hidden = true;
						}
						PPACCESS_JS
							);
							?>
						<?php endif; ?>
						<?php
					} else {
						echo '<p class="description">' . esc_html__( 'No tags found.', 'paywallproject' ) . '</p>';
					}
					?>
					<p class="description"><?php esc_html_e( 'Posts with selected tags always bypass the paywall, regardless of restriction rules.', 'paywallproject' ); ?></p>
				</div>
			<?php
			$this->close_row();
			$this->close_section();
			?>

			<?php
			$comment_gate_on     = 1 === (int) $settings->get( 'comment_gate_enabled', 0 );
			$comment_gate_levels = implode( ', ', array_map( 'intval', (array) $settings->get( 'comment_gate_levels', array() ) ) );
			$this->open_section( __( 'Comments', 'paywallproject' ) );
			?>
				<?php $this->row_label( __( 'Restrict commenting', 'paywallproject' ) ); ?>
				<div>
					<label><input type="checkbox" name="comment_gate_enabled" value="1" <?php checked( $comment_gate_on ); ?>> <?php esc_html_e( 'Only allow subscribers to post comments', 'paywallproject' ); ?></label>
					<p class="description"><?php esc_html_e( 'Blocks comment submission for non-subscribers on themes using the standard comment form. Site staff (comment moderators) can always comment. Third-party comment systems (Disqus, wpDiscuz, etc.) are not affected.', 'paywallproject' ); ?></p>
				</div>
			<?php $this->close_row(); ?>
				<?php $this->row_label( __( 'Allowed levels', 'paywallproject' ) ); ?>
				<div>
					<input type="text" name="comment_gate_levels" value="<?php echo esc_attr( $comment_gate_levels ); ?>" placeholder="<?php esc_attr_e( 'e.g. 1, 2', 'paywallproject' ); ?>" style="width:220px;max-width:100%">
					<p class="description"><?php esc_html_e( 'Comma-separated level IDs allowed to comment. Leave blank to allow any active subscriber. The prompt shown to everyone else — heading, subhead, button, and styling — is configured under Paywall.', 'paywallproject' ); ?></p>
				</div>
			<?php
			$this->close_row();
			$this->close_section();
			?>

			<div class="ppaccess-page-toolbar" style="display:flex;gap:8px;margin-top:16px">
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save changes', 'paywallproject' ); ?></button>
				<a class="button button-secondary" href="<?php echo esc_url( $reset_url ); ?>" onclick="return confirm('<?php esc_attr_e( 'Reset all restriction settings to defaults?', 'paywallproject' ); ?>');"><?php esc_html_e( 'Reset changes', 'paywallproject' ); ?></a>
			</div>
		</form>
		<?php
	}

	/**
	 * Opens a card section with a title in the left column and form rows in the right.
	 *
	 * @param string $title Section heading.
	 * @return void
	 */
	private function open_section( string $title ): void {
		?>
		<div class="ppaccess-card ppaccess-section" style="margin-bottom:16px">
			<div style="display:grid;grid-template-columns:200px 1fr;gap:24px;align-items:start">
				<h3 style="margin:0;font-size:15px;font-weight:600;color:#1f2937"><?php echo esc_html( $title ); ?></h3>
				<div class="ppaccess-section-body" style="display:grid;grid-template-columns:200px 1fr;gap:14px 16px;align-items:start">
		<?php
	}

	/**
	 * Closes an open card section.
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
	 * Renders the inline label cell for a row inside a section body.
	 *
	 * @param string $label Label text.
	 * @return void
	 */
	private function row_label( string $label ): void {
		echo '<label style="font-size:13px;color:#1f2937;padding-top:6px">' . esc_html( $label ) . '</label>';
	}

	/** Closes the value cell — kept as a no-op marker for readability/consistency. */
	private function close_row(): void {
		// Each row is a label + value pair inside the section grid; no wrapper to close.
	}
}
