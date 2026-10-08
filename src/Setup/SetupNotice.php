<?php
/**
 * Telling an administrator what setup is still outstanding.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Setup;

use PaywallProjectAccess\Support\Capabilities;

/**
 * Surfaces outstanding setup on PaywallProject's own admin screens.
 *
 * Deliberately not shown across the whole of wp-admin. A plugin that follows
 * someone onto every screen to tell them about itself is one they learn to
 * ignore, and an ignored notice is worse than none — the next one, which
 * matters, is invisible too.
 *
 * @package PaywallProjectAccess
 */
final class SetupNotice {

	/**
	 * User meta recording that this administrator dismissed the notice.
	 *
	 * Per user, not per site: one administrator deciding to live with a gap
	 * should not hide it from the next one who logs in.
	 */
	public const DISMISSED_META = '_ppaccess_setup_notice_dismissed';

	/**
	 * Constructor.
	 *
	 * @param SetupStatus $status Setup status reporter.
	 */
	public function __construct( private readonly SetupStatus $status ) {}

	/**
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_ppaccess_dismiss_setup_notice', array( $this, 'dismiss' ) );
	}

	/**
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		// Only on this plugin's screens, and never on the wizard itself — a
		// banner telling you to go where you already are is noise.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing; no state change.

		if ( ! str_starts_with( $page, 'ppaccess' ) || 'ppaccess-onboarding' === $page ) {
			unset( $screen );
			return;
		}

		$gaps = $this->status->gaps();
		if ( empty( $gaps ) ) {
			return;
		}

		$blocking = array_values( array_filter( $gaps, static fn( array $g ): bool => $g['blocking'] ) );

		// A blocking gap means the site cannot sell today, and is worth an
		// error rather than a suggestion. It is also not dismissible: hiding it
		// would not make the site any more able to take money.
		if ( empty( $blocking ) && $this->is_dismissed() ) {
			return;
		}

		$show  = ! empty( $blocking ) ? $blocking : $gaps;
		$class = ! empty( $blocking ) ? 'notice-error' : 'notice-warning';
		?>
		<div class="notice <?php echo esc_attr( $class ); ?>">
			<p>
				<strong><?php esc_html_e( 'PaywallProject setup', 'paywallproject' ); ?></strong>
				<?php
				echo esc_html(
					! empty( $blocking )
						? __( 'This site cannot take a subscription yet.', 'paywallproject' )
						: __( 'A few things are not set up.', 'paywallproject' )
				);
				?>
			</p>
			<ul style="margin:.4em 0 .8em 1.4em;list-style:disc">
				<?php foreach ( $show as $gap ) : ?>
					<li>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-onboarding&step=' . (int) $gap['step'] ) ); ?>">
							<?php echo esc_html( $gap['label'] ); ?>
						</a>
						— <span class="description"><?php echo esc_html( $gap['detail'] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
			<p>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=ppaccess-onboarding' ) ); ?>">
					<?php esc_html_e( 'Open setup', 'paywallproject' ); ?>
				</a>
				<?php if ( empty( $blocking ) ) : ?>
					<a class="button-link" style="margin-left:8px" href="<?php echo esc_url( $this->dismiss_url() ); ?>">
						<?php esc_html_e( 'Dismiss', 'paywallproject' ); ?>
					</a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * @return void
	 */
	public function dismiss(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You cannot dismiss this.', 'paywallproject' ) );
		}

		check_admin_referer( 'ppaccess_dismiss_setup_notice' );
		update_user_meta( get_current_user_id(), self::DISMISSED_META, 1 );

		$back = (string) wp_get_referer();
		wp_safe_redirect( '' !== $back ? $back : admin_url( 'admin.php?page=ppaccess' ) );
		exit;
	}

	/**
	 * @return bool
	 */
	private function is_dismissed(): bool {
		return (bool) get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
	}

	/**
	 * @return string
	 */
	private function dismiss_url(): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=ppaccess_dismiss_setup_notice' ),
			'ppaccess_dismiss_setup_notice'
		);
	}
}
