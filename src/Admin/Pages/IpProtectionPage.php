<?php
/**
 * IP Protection admin page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IP log table uses a trusted prefix-constructed table name.

use PaywallProjectAccess\Restrictions\IpExceptionRepository;
use PaywallProjectAccess\Support\Settings;

/**
 * IP Protection admin page.
 *
 * @package PaywallProjectAccess
 */
final class IpProtectionPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-ip-protection';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'IP Protection';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'IP-based metering — the sole gate for anonymous and free-registered visitors.';

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$this->maybe_render_settings_notice();

		/** @var Settings $settings */
		$settings = $this->container->get( Settings::class );

		global $wpdb;
		$table = $wpdb->prefix . 'ppaccess_ip_blocker';

		// IP settings form.
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card">
			<?php wp_nonce_field( 'ppaccess_save_ip_protection' ); ?>
			<input type="hidden" name="action" value="ppaccess_save_ip_protection">
			<h3><?php esc_html_e( 'IP-based metering', 'paywallproject' ); ?></h3>
			<p class="description"><?php esc_html_e( 'When enabled, the IP meter is the sole gate for anonymous and free-registered visitors. Browser localStorage is not used for metering.', 'paywallproject' ); ?></p>

			<div class="ppaccess-form-row">
				<label for="ip_blocker_enabled"><?php esc_html_e( 'Enable IP metering', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" id="ip_blocker_enabled" name="ip_blocker_enabled" value="1" <?php checked( (int) $settings->get( 'ip_blocker_enabled', 0 ), 1 ); ?>>
						<?php esc_html_e( 'Use IP address as the authoritative meter', 'paywallproject' ); ?>
					</label>
				</div>
			</div>

			<p>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Save settings', 'paywallproject' ); ?></button>
			</p>
		</form>

		<?php
		// IP view log.
		$log_rows   = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ip_text, COUNT(DISTINCT post_id) AS articles, MAX(viewed_at) AS last_seen
				 FROM %i
				 GROUP BY ip_text
				 ORDER BY last_seen DESC
				 LIMIT 200',
				$table
			),
			ARRAY_A
		);
		$total_rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		?>
		<div class="ppaccess-card" style="margin-top:16px">
			<h3><?php esc_html_e( 'IP view log', 'paywallproject' ); ?></h3>
			<p class="description">
				<?php
				printf(
					/* translators: %d: number of entries */
					esc_html__( '%d total entries in the log. Showing the 200 most recent IPs.', 'paywallproject' ),
					(int) $total_rows
				);
				?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:12px">
				<?php wp_nonce_field( 'ppaccess_clear_ip_log' ); ?>
				<input type="hidden" name="action" value="ppaccess_clear_ip_log">
				<button class="ppaccess-button" type="submit"
					onclick="return confirm('Clear all IP view history? This cannot be undone.')"
					style="background:#c0392b;border-color:#c0392b">
					<?php esc_html_e( 'Clear entire IP log', 'paywallproject' ); ?>
				</button>
			</form>

			<?php if ( empty( $log_rows ) ) : ?>
				<p><?php esc_html_e( 'No IP views recorded yet.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat striped" style="margin-top:8px">
					<thead>
						<tr>
							<th><?php esc_html_e( 'IP Address', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Distinct Articles', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Last Seen', 'paywallproject' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $log_rows as $row ) : ?>
							<tr>
								<td><?php echo esc_html( (string) $row['ip_text'] ); ?></td>
								<td><?php echo esc_html( (string) $row['articles'] ); ?></td>
								<td><?php echo esc_html( (string) $row['last_seen'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

		<?php
		// IP exceptions.
		$exception_rows = $this->container->get( IpExceptionRepository::class )->all();
		?>
		<div class="ppaccess-card" style="margin-top:16px">
			<h3><?php esc_html_e( 'IP exceptions', 'paywallproject' ); ?></h3>
			<p class="description"><?php esc_html_e( 'IPs on this list bypass the meter entirely. Supports exact IPv4 addresses and CIDR ranges.', 'paywallproject' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'ppaccess_save_ip_exception' ); ?>
				<input type="hidden" name="action" value="ppaccess_save_ip_exception">
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Group name', 'paywallproject' ); ?></label>
					<div><input type="text" name="group_name" class="regular-text" required></div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'IPv4 / CIDR', 'paywallproject' ); ?></label>
					<div><input type="text" name="cidr" class="regular-text" placeholder="203.0.113.25 or 203.0.113.0/24" required></div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Notes', 'paywallproject' ); ?></label>
					<div><input type="text" name="notes" class="regular-text"></div>
				</div>
				<button class="ppaccess-button" type="submit"><?php esc_html_e( 'Add exception', 'paywallproject' ); ?></button>
			</form>

			<?php if ( ! empty( $exception_rows ) ) : ?>
				<table class="wp-list-table widefat striped" style="margin-top:16px">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Group', 'paywallproject' ); ?></th>
							<th>CIDR</th>
							<th><?php esc_html_e( 'Notes', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'paywallproject' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $exception_rows as $row ) : ?>
							<tr>
								<td><?php echo esc_html( (string) $row['group_name'] ); ?></td>
								<td><?php echo esc_html( (string) $row['cidr'] ); ?></td>
								<td><?php echo esc_html( (string) $row['notes'] ); ?></td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
										<?php wp_nonce_field( 'ppaccess_delete_ip_exception' ); ?>
										<input type="hidden" name="action" value="ppaccess_delete_ip_exception">
										<input type="hidden" name="id" value="<?php echo esc_attr( (string) $row['id'] ); ?>">
										<button class="button" type="submit"
											onclick="return confirm('Delete this IP exception? This cannot be undone.')"
											style="background:#c0392b;border-color:#c0392b;color:white">
											<?php esc_html_e( 'Delete', 'paywallproject' ); ?>
										</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
