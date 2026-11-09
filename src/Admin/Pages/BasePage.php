<?php
/**
 * Base admin page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\AdminShell;
use PaywallProjectAccess\Container;

/**
 * Abstract base class for admin pages.
 *
 * @package PaywallProjectAccess
 */
abstract class BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = '';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = '';

	/**
	 * Constructor.
	 *
	 * @param Container $container DI container.
	 */
	public function __construct( protected readonly Container $container ) {}

	/**
	 * Renders the full page with shell.
	 *
	 * @return void
	 */
	public function render(): void {
		AdminShell::open( $this->slug, \PaywallProjectAccess\Admin\AdminPageText::translate( $this->title ), \PaywallProjectAccess\Admin\AdminPageText::translate( $this->intro ) );
		$this->render_content();
		AdminShell::close( $this->slug );
	}

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	abstract protected function render_content(): void;

	/**
	 * Outputs an admin notice.
	 *
	 * @param string $message Notice message.
	 * @param string $type    Notice type (success, error, warning, info).
	 * @return void
	 */
	/**
	 * URL of a reader's subscriber record.
	 *
	 * Reports link to people constantly, and the useful destination is always
	 * this plugin's subscriber detail — plan, status, expiry, transactions —
	 * rather than the WordPress user editor, which shows none of that. Kept here
	 * so every report agrees on where a name points.
	 *
	 * @param int $user_id Subscriber user id.
	 * @return string Admin URL.
	 */
	protected function subscriber_url( int $user_id ): string {
		return admin_url( 'admin.php?page=ppaccess-subscriber-detail&user=' . $user_id );
	}

	/**
	 * Render a ranked list as proportional row bars.
	 *
	 * For single-series rankings the bar length already carries the number, so
	 * a table of figures plus a separate bar column says the same thing twice.
	 * Widths are relative to the largest row rather than to a total, because
	 * these lists are truncated to a top ten — scaling against a total nobody
	 * can see would make every bar a sliver.
	 *
	 * @param array<int,array{label:string,value:int,meta?:string}> $items         Rows; label is escaped HTML.
	 * @param string                                                $empty_message Shown when there is nothing to rank.
	 * @return void
	 */
	protected function render_bar_rows( array $items, string $empty_message ): void {
		if ( empty( $items ) ) {
			printf( '<p class="ppaccess-dashboard-empty">%s</p>', esc_html( $empty_message ) );
			return;
		}
		$max = 0;
		foreach ( $items as $item ) {
			$max = max( $max, (int) $item['value'] );
		}
		$max = max( 1, $max );
		?>
		<div class="ppaccess-bar-rows">
			<?php foreach ( $items as $item ) : ?>
				<?php $width = round( ( (int) $item['value'] / $max ) * 100, 2 ); ?>
				<div class="ppaccess-bar-row">
					<span class="ppaccess-bar-fill" style="width:<?php echo esc_attr( (string) $width ); ?>%"></span>
					<span class="ppaccess-bar-label"><?php echo wp_kses_post( (string) $item['label'] ); ?></span>
					<?php if ( ! empty( $item['meta'] ) ) : ?>
						<span class="ppaccess-bar-meta"><?php echo esc_html( (string) $item['meta'] ); ?></span>
					<?php endif; ?>
					<span class="ppaccess-bar-value"><?php echo esc_html( number_format_i18n( (int) $item['value'] ) ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Print an admin notice.
	 *
	 * @param string $message Notice text.
	 * @param string $type    Notice type (success, error, warning, info).
	 * @return void
	 */
	protected function notice( string $message, string $type = 'success' ): void {
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}

	/**
	 * Renders a settings notice from query string parameters if present.
	 *
	 * @return void
	 */
	protected function maybe_render_settings_notice(): void {
		// Standard query args from form handlers.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		if ( isset( $_GET['ppaccess_notice'] ) ) {
			$message = sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_notice'] ) );
			$type    = isset( $_GET['ppaccess_notice_type'] ) ? sanitize_key( wp_unslash( (string) $_GET['ppaccess_notice_type'] ) ) : 'success';
			$this->notice( $message, in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info' );
		}
		// phpcs:enable
	}
}
