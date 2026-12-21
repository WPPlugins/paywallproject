<?php
/**
 * Subscribers admin page.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Admin\ListTables\SubscribersListTable;
use PaywallProjectAccess\Domain\Subscriber;
use PaywallProjectAccess\Subscriptions\LevelRepository;

/**
 * Subscribers admin page.
 *
 * @package PaywallProjectAccess
 */
final class SubscribersPage extends BasePage {

	/**
	 * The page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-subscribers';

	/**
	 * The page title.
	 *
	 * @var string
	 */
	protected string $title = 'Subscribers';

	/**
	 * The page intro text.
	 *
	 * @var string
	 */
	protected string $intro = 'Browse, filter, and manage every reader account in one place.';

	/**
	 * Constructor.
	 *
	 * @param \PaywallProjectAccess\Container $container DI container.
	 */
	public function __construct( \PaywallProjectAccess\Container $container ) {
		parent::__construct( $container );
		// Handle delete actions early, before any HTML output.
		add_action( 'admin_init', array( $this, 'maybe_handle_delete' ) );
	}

	/**
	 * The list table, made when the screen loads.
	 *
	 * @var SubscribersListTable|null
	 */
	private ?SubscribersListTable $table = null;

	/**
	 * Make the list table before the admin header prints, so its columns
	 * reach Screen Options and each admin can hide the ones they don't need.
	 *
	 * @return void
	 */
	public function on_load(): void {
		$this->table = new SubscribersListTable();
	}

	/**
	 * Handle delete actions early, before AdminShell outputs HTML.
	 */
	public function maybe_handle_delete(): void {
		// Runs on every admin_init, so a missing or wrong nonce is a quiet
		// no-op rather than a wp_die(): this is not necessarily our request.
		if ( ! current_user_can( \PaywallProjectAccess\Support\Capabilities::MANAGE ) ) {
			return;
		}
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'bulk-subscribers' ) ) {
			return;
		}

		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : '';
		$ids    = isset( $_REQUEST['user_ids'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_REQUEST['user_ids'] ) ) ) : array();

		if ( 'delete' !== $action || empty( $ids ) ) {
			return;
		}

		// Verify we're on the subscribers page.
		$page = isset( $_REQUEST['page'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['page'] ) ) : '';
		if ( $this->slug !== $page ) {
			return;
		}

		$this->process_delete( $ids );
		// process_delete exits after redirect.
	}

	/**
	 * Renders the page content.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		// Read-only view switch ("new" shows the create form); it changes no
		// data. State-changing bulk actions are nonce-checked in
		// process_bulk_action() and maybe_handle_delete().
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( (string) $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switch.

		// Process bulk actions first (before any output) to allow redirects.
		$table = $this->table ?? new SubscribersListTable();
		$table->process_bulk_action();

		$this->maybe_render_settings_notice();

		$notice = get_transient( 'ppaccess_subscribers_bulk_notice' );
		if ( is_array( $notice ) && ! empty( $notice['message'] ) ) {
			$type    = isset( $notice['type'] ) && 'error' === $notice['type'] ? 'error' : 'success';
			$message = (string) $notice['message'];
			delete_transient( 'ppaccess_subscribers_bulk_notice' );
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $type ),
				esc_html( $message )
			);
		}

		if ( 'new' === $action ) {
			$this->render_create_form();
			return;
		}

		$table->prepare_items();

		\PaywallProjectAccess\Admin\ExportTemplateButtons::render();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $this->slug ) . '">';
		echo '<div class="ppaccess-table-toolbar" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">';
		echo '<a class="ppaccess-button" href="' . esc_url(
			add_query_arg(
				array(
					'page'   => $this->slug,
					'action' => 'new',
				),
				admin_url( 'admin.php' )
			)
		) . '">';
		esc_html_e( 'Create subscriber', 'paywallproject' );
		echo '</a>';
		echo '<div style="display:flex;align-items:center;gap:4px">';
		$table->search_box( __( 'Search subscribers', 'paywallproject' ), 'ppaccess-subscriber' );
		echo '</div>';
		echo '</div>';
		// Scrolls sideways instead of squeezing the columns on a narrow screen.
		echo '<div class="ppaccess-subscribers-scroll">';
		$table->display();
		echo '</div>';
		echo '</form>';
	}

	/**
	 * Renders the create subscriber form.
	 *
	 * @return void
	 */
	private function render_create_form(): void {
		/** @var LevelRepository $levels */
		$levels = $this->container->get( LevelRepository::class );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card">
			<?php wp_nonce_field( 'ppaccess_create_subscriber' ); ?>
			<input type="hidden" name="action" value="ppaccess_create_subscriber">
			<h2><?php esc_html_e( 'Create subscriber', 'paywallproject' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Manually create a subscriber account for check or offline payments.', 'paywallproject' ); ?></p>

			<div class="ppaccess-form-row">
				<label for="email"><?php esc_html_e( 'Email', 'paywallproject' ); ?></label>
				<div>
					<input name="email" type="email" id="email" class="regular-text" required>
					<p class="description"><?php esc_html_e( 'The subscriber will use this email to log in. If a WordPress user with this email already exists but isn’t a subscriber yet, the subscription is added to their existing account.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="first_name"><?php esc_html_e( 'First name', 'paywallproject' ); ?></label>
				<div><input name="first_name" type="text" id="first_name" class="regular-text"></div>
			</div>
			<div class="ppaccess-form-row">
				<label for="last_name"><?php esc_html_e( 'Last name', 'paywallproject' ); ?></label>
				<div><input name="last_name" type="text" id="last_name" class="regular-text"></div>
			</div>
			<div class="ppaccess-form-row">
				<label for="level_id"><?php esc_html_e( 'Level', 'paywallproject' ); ?></label>
				<div>
					<select name="level_id" id="level_id">
						<option value="0">— <?php esc_html_e( 'None', 'paywallproject' ); ?> —</option>
						<?php foreach ( $levels->all() as $l ) : ?>
							<option value="<?php echo (int) $l->id; ?>"><?php echo esc_html( $l->name ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="status"><?php esc_html_e( 'Status', 'paywallproject' ); ?></label>
				<div>
					<select name="status" id="status">
						<option value="<?php echo esc_attr( Subscriber::STATUS_ACTIVE ); ?>" selected><?php esc_html_e( 'Active', 'paywallproject' ); ?></option>
						<option value="<?php echo esc_attr( Subscriber::STATUS_PENDING ); ?>"><?php esc_html_e( 'Pending', 'paywallproject' ); ?></option>
						<option value="<?php echo esc_attr( Subscriber::STATUS_TRIALING ); ?>"><?php esc_html_e( 'Trialing', 'paywallproject' ); ?></option>
						<option value="<?php echo esc_attr( Subscriber::STATUS_CANCELED ); ?>"><?php esc_html_e( 'Canceled', 'paywallproject' ); ?></option>
						<option value="<?php echo esc_attr( Subscriber::STATUS_EXPIRED ); ?>"><?php esc_html_e( 'Expired', 'paywallproject' ); ?></option>
					</select>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="expires"><?php esc_html_e( 'Expires', 'paywallproject' ); ?></label>
				<div>
					<input name="expires" type="date" id="expires">
					<p class="description"><?php esc_html_e( 'Leave empty for never expires.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="payment_method"><?php esc_html_e( 'Payment method', 'paywallproject' ); ?></label>
				<div>
					<select name="payment_method" id="payment_method">
						<option value="manual" selected><?php esc_html_e( 'Manual / Check', 'paywallproject' ); ?></option>
						<option value="stripe"><?php esc_html_e( 'Stripe', 'paywallproject' ); ?></option>
						<option value="free"><?php esc_html_e( 'Free / Complimentary', 'paywallproject' ); ?></option>
					</select>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Welcome email', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="send_welcome_email" value="1">
						<?php esc_html_e( 'Send welcome email with password reset link', 'paywallproject' ); ?>
					</label>
				</div>
			</div>

			<p style="margin-bottom:0">
				<button type="submit" class="ppaccess-button"><?php esc_html_e( 'Create subscriber', 'paywallproject' ); ?></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $this->slug ) ); ?>" class="ppaccess-button ppaccess-button--secondary" style="margin-left:8px"><?php esc_html_e( 'Cancel', 'paywallproject' ); ?></a>
			</p>
		</form>
		<?php
	}

	/**
	 * Remove all subscriber meta from a user without deleting the WP account.
	 * Subscribers with a Stripe subscription ID are skipped.
	 *
	 * @param int[] $ids User IDs to remove subscriber data from.
	 */
	private function process_delete( array $ids ): void {
		if ( ! current_user_can( \PaywallProjectAccess\Support\Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'paywallproject' ) );
		}

		$meta_keys = array(
			Subscriber::META_CUSTOMER_ID,
			Subscriber::META_SUBSCRIPTION,
			Subscriber::META_LEVEL_ID,
			Subscriber::META_STATUS,
			Subscriber::META_EXPIRES,
			Subscriber::META_PAYMENT_GATEWAY,
			Subscriber::META_STATUS_HISTORY,
			Subscriber::META_METER_VIEWS,
			Subscriber::META_PASSWORDLESS_TOKEN,
			Subscriber::META_PASSWORDLESS_EXPIRES,
			\PaywallProjectAccess\Subscriptions\CheckoutResume::META_TOKENS,
			Subscriber::META_DOUBLE_OPT_IN,
			'_ppaccess_address',
			'_ppaccess_shipping_address',
			'_ppaccess_phone',
		);

		$count = 0;
		foreach ( $ids as $user_id ) {
			// Never remove subscribers managed by Stripe.
			$sub_id = (string) get_user_meta( $user_id, Subscriber::META_SUBSCRIPTION, true );
			if ( '' !== $sub_id && str_starts_with( $sub_id, 'sub_' ) ) {
				continue;
			}
			foreach ( $meta_keys as $key ) {
				delete_user_meta( $user_id, $key );
			}
			++$count;
		}

		set_transient(
			'ppaccess_subscribers_bulk_notice',
			array(
				'type'    => 'success',
				'message' => sprintf(
					/* translators: %d: count */
					_n( '%d subscriber removed.', '%d subscribers removed.', $count, 'paywallproject' ),
					$count
				),
			),
			30
		);

		wp_safe_redirect( add_query_arg( array( 'page' => $this->slug ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
