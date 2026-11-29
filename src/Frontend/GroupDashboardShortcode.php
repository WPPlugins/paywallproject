<?php
/**
 * Group account dashboard shortcode — shown in My Account for group owners and members.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Frontend;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Support\OperationException;
use PaywallProjectAccess\Support\Settings;

/**
 * Renders the group dashboard section and handles front-end form submissions.
 *
 * @package PaywallProjectAccess
 */
final class GroupDashboardShortcode {

	/**
	 * Constructor.
	 *
	 * @param GroupService $group_service Group service.
	 * @param Settings     $settings      Plugin settings, for the Account page.
	 */
	public function __construct(
		private readonly GroupService $group_service,
		private readonly Settings $settings
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'ppaccess_group_dashboard', array( $this, 'render' ) );
		add_action( 'init', array( $this, 'handle_add_member' ) );
		add_action( 'template_redirect', array( $this, 'handle_remove_member' ) );
		add_action( 'template_redirect', array( $this, 'handle_resend_invitation' ) );
		add_action( 'template_redirect', array( $this, 'handle_accept_invitation' ) );
	}

	/**
	 * Render the group dashboard.
	 *
	 * @return string HTML output.
	 */
	public function render(): string {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Please sign in to view your group account.', 'paywallproject' ) . '</p>';
		}

		$user_id = get_current_user_id();
		$group   = GroupAccount::for_user( $user_id );

		if ( ! $group ) {
			return '<p>' . esc_html__( 'No group account found. If you purchased a group plan, please contact the site administrator.', 'paywallproject' ) . '</p>';
		}

		$role = (string) get_user_meta( $user_id, GroupAccount::USER_META_ROLE, true );

		ob_start();
		try {
			?>
		<div class="ppaccess-group-dashboard">
			<?php if ( isset( $_GET['ppaccess_group_notice'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice text, escaped on output. ?>
				<div class="ppaccess-notice ppaccess-notice--success">
					<p><?php echo esc_html( sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_group_notice'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice after our own redirect. ?></p>
				</div>
			<?php endif; ?>

			<?php if ( GroupAccount::ROLE_OWNER === $role ) : ?>
				<?php $this->render_owner_view( $group ); ?>
			<?php else : ?>
				<?php $this->render_member_view( $group ); ?>
			<?php endif; ?>
		</div>
			<?php
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Render the owner's view of their group.
	 *
	 * @param GroupAccount $group Group.
	 * @return void
	 */
	private function render_owner_view( GroupAccount $group ): void {
		$members    = $group->members();
		$used_seats = count( $members );
		?>
		<h2><?php esc_html_e( 'My Group Account', 'paywallproject' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: 1: used seats, 2: total seats */
				esc_html__( 'Using %1$d of %2$d seats.', 'paywallproject' ),
				(int) $used_seats,
				(int) $group->seats
			);
			?>
		</p>

		<table class="ppaccess-group-member-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Email', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'paywallproject' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $members as $member ) : ?>
					<?php
					$member_role   = (string) get_user_meta( $member->ID, GroupAccount::USER_META_ROLE, true );
					$member_status = (string) get_user_meta( $member->ID, GroupAccount::USER_META_STATUS, true );
					?>
					<tr>
						<td><?php echo esc_html( $member->first_name . ' ' . $member->last_name ); ?></td>
						<td><?php echo esc_html( $member->user_email ); ?></td>
						<td><?php echo esc_html( $member_status ); ?></td>
						<td>
							<?php if ( GroupAccount::ROLE_MEMBER === $member_role ) : ?>
								<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'ppaccess_group_remove', $member->ID ), 'ppaccess_group_remove', 'ppaccess_remove_nonce' ) ); ?>">
									<?php esc_html_e( 'Remove', 'paywallproject' ); ?>
								</a>
							<?php endif; ?>
							<?php if ( GroupAccount::MEMBER_STATUS_PENDING === $member_status ) : ?>
								&nbsp;
								<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'ppaccess_group_resend', $member->ID ), 'ppaccess_group_resend', 'ppaccess_resend_nonce' ) ); ?>">
									<?php esc_html_e( 'Resend Invite', 'paywallproject' ); ?>
								</a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $group->has_open_seats() ) : ?>
			<h3><?php esc_html_e( 'Add a Member', 'paywallproject' ); ?></h3>
			<form class="ppaccess-group-add-member" method="post" action="">
				<?php wp_nonce_field( 'ppaccess_group_add_member', 'ppaccess_group_nonce' ); ?>
				<p>
					<label><?php esc_html_e( 'First name', 'paywallproject' ); ?><br>
					<input type="text" name="ppaccess_first_name" required class="ppaccess-input"></label>
				</p>
				<p>
					<label><?php esc_html_e( 'Last name', 'paywallproject' ); ?><br>
					<input type="text" name="ppaccess_last_name" required class="ppaccess-input"></label>
				</p>
				<p>
					<label><?php esc_html_e( 'Email address', 'paywallproject' ); ?><br>
					<input type="email" name="ppaccess_email" required class="ppaccess-input"></label>
				</p>
				<button type="submit" class="ppaccess-button"><?php esc_html_e( 'Add Member', 'paywallproject' ); ?></button>
			</form>
		<?php else : ?>
			<p><?php esc_html_e( 'All seats are filled. Contact us to add more.', 'paywallproject' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the member's view of the group they belong to.
	 *
	 * @param GroupAccount $group Group.
	 * @return void
	 */
	private function render_member_view( GroupAccount $group ): void {
		$owner = get_user_by( 'id', $group->owner_id );
		?>
		<h2><?php esc_html_e( 'My Group Account', 'paywallproject' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: %s: group name */
				esc_html__( 'You are a member of %s.', 'paywallproject' ),
				'<strong>' . esc_html( $group->name ) . '</strong>'
			);
			?>
		</p>
		<?php if ( $owner ) : ?>
			<p><?php esc_html_e( 'Group owner:', 'paywallproject' ); ?> <?php echo esc_html( $owner->user_email ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Handle the add-member form submission.
	 *
	 * @return void
	 */
	public function handle_add_member(): void {
		if ( ! isset( $_POST['ppaccess_group_nonce'] ) || ! current_user_can( 'read' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['ppaccess_group_nonce'] ) ), 'ppaccess_group_add_member' ) ) {
			wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( __( 'Security check failed. Please try again.', 'paywallproject' ) ) ) );
			exit;
		}

		$owner_id = get_current_user_id();
		$group    = GroupAccount::for_user( $owner_id );
		if ( ! $group ) {
			wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( __( 'Group account not found. Please contact support.', 'paywallproject' ) ) ) );
			exit;
		}

		$email      = isset( $_POST['ppaccess_email'] ) ? sanitize_email( wp_unslash( (string) $_POST['ppaccess_email'] ) ) : '';
		$first_name = isset( $_POST['ppaccess_first_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['ppaccess_first_name'] ) ) : '';
		$last_name  = isset( $_POST['ppaccess_last_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['ppaccess_last_name'] ) ) : '';

		try {
			$this->group_service->add_member( $group, $owner_id, $email, $first_name, $last_name );
			wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( __( 'Member added successfully.', 'paywallproject' ) ) ) );
		} catch ( \Throwable $e ) {
			wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( $e->getMessage() ) ) );
		}
		exit;
	}

	/**
	 * Handle member removal via query arg.
	 *
	 * @return void
	 */
	public function handle_remove_member(): void {
		if ( ! isset( $_GET['ppaccess_remove_nonce'] ) || ! current_user_can( 'read' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_remove_nonce'] ) ), 'ppaccess_group_remove' ) ) {
			wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( __( 'Security check failed. Please try again.', 'paywallproject' ) ), remove_query_arg( array( 'ppaccess_group_remove', 'ppaccess_remove_nonce' ) ) ) );
			exit;
		}

		$owner_id  = get_current_user_id();
		$group     = GroupAccount::for_user( $owner_id );
		$member_id = isset( $_GET['ppaccess_group_remove'] ) ? absint( wp_unslash( $_GET['ppaccess_group_remove'] ) ) : 0;

		if ( ! $group ) {
			return;
		}

		try {
			$this->group_service->remove_member( $group, $owner_id, $member_id );
			wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( __( 'Member removed.', 'paywallproject' ) ), remove_query_arg( array( 'ppaccess_group_remove', 'ppaccess_remove_nonce' ) ) ) );
		} catch ( OperationException $e ) {
			wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( $e->getMessage() ), remove_query_arg( array( 'ppaccess_group_remove', 'ppaccess_remove_nonce' ) ) ) );
		}
		exit;
	}

	/**
	 * Handle invitation resend via query arg.
	 *
	 * @return void
	 */
	public function handle_resend_invitation(): void {
		if ( ! isset( $_GET['ppaccess_resend_nonce'] ) || ! current_user_can( 'read' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_resend_nonce'] ) ), 'ppaccess_group_resend' ) ) {
			wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( __( 'Security check failed. Please try again.', 'paywallproject' ) ), remove_query_arg( array( 'ppaccess_group_resend', 'ppaccess_resend_nonce' ) ) ) );
			exit;
		}

		$owner_id  = get_current_user_id();
		$group     = GroupAccount::for_user( $owner_id );
		$member_id = isset( $_GET['ppaccess_group_resend'] ) ? absint( wp_unslash( $_GET['ppaccess_group_resend'] ) ) : 0;

		// Only the owner resends, as only the owner adds and removes members.
		if ( ! $group || $group->owner_id !== $owner_id || GroupAccount::ROLE_OWNER !== get_user_meta( $owner_id, GroupAccount::USER_META_ROLE, true ) ) {
			return;
		}

		$this->group_service->resend_invitation( $group, $member_id );
		wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( __( 'Invitation resent.', 'paywallproject' ) ), remove_query_arg( array( 'ppaccess_group_resend', 'ppaccess_resend_nonce' ) ) ) );
		exit;
	}

	/**
	 * Handle invitation acceptance via query arg — logs the user in automatically.
	 *
	 * @return void
	 */
	public function handle_accept_invitation(): void {
		// No nonce: this is an emailed link opened by someone who may not be
		// logged in. It is authorised by the single-use invite key, which
		// GroupService::accept_invitation() compares with hash_equals().
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Authorised by the per-user invite key, not a nonce.
		if ( ! isset( $_GET['ppaccess_group_accept'] ) ) {
			return;
		}

		$user_id    = isset( $_GET['user_id'] ) ? absint( wp_unslash( $_GET['user_id'] ) ) : 0;
		$invite_key = sanitize_text_field( wp_unslash( (string) $_GET['ppaccess_group_accept'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $user_id || ! $invite_key ) {
			return;
		}

		$accepted = $this->group_service->accept_invitation( $user_id, $invite_key );

		if ( ! $accepted ) {
			wp_safe_redirect( add_query_arg( 'ppaccess_group_notice', rawurlencode( __( 'Invalid or expired invitation link.', 'paywallproject' ) ), home_url( '/' ) ) );
			exit;
		}

		// Log the user in automatically so they land on a usable account page.
		if ( ! is_user_logged_in() ) {
			\PaywallProjectAccess\Rest\RestController::log_in_user( $user_id );
		}

		// Redirect to the account page if configured, otherwise home.
		$account_page_id = (int) $this->settings->get( 'page_for_account', 0 );
		$redirect        = $account_page_id ? (string) get_permalink( $account_page_id ) : home_url( '/' );
		$redirect        = add_query_arg( 'ppaccess_group_notice', rawurlencode( __( 'You have joined the group. Welcome!', 'paywallproject' ) ), $redirect );

		wp_safe_redirect( $redirect );
		exit;
	}
}
