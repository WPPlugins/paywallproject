<?php
/**
 * Admin page: Group Accounts list and detail.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\Pages;

use PaywallProjectAccess\Domain\GroupAccount;
use PaywallProjectAccess\Groups\GroupBackfill;
use PaywallProjectAccess\Groups\GroupRepository;
use PaywallProjectAccess\Groups\GroupService;
use PaywallProjectAccess\Subscriptions\LevelRepository;
use PaywallProjectAccess\Support\OperationException;

/**
 * Renders the Group Accounts admin list and detail pages.
 *
 * @package PaywallProjectAccess
 */
final class GroupAccountsPage extends BasePage {

	/**
	 * Admin page slug.
	 *
	 * @var string
	 */
	protected string $slug = 'ppaccess-groups';

	/**
	 * Page title.
	 *
	 * @var string
	 */
	protected string $title = 'Group Accounts';

	/**
	 * Intro line under the title.
	 *
	 * @var string
	 */
	protected string $intro = 'Manage subscriber teams and track seat usage across all groups.';

	/**
	 * Sets a dynamic title for the detail view before the shell renders.
	 *
	 * @return void
	 */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$group_id = isset( $_GET['group_id'] ) ? absint( wp_unslash( $_GET['group_id'] ) ) : 0;
		// phpcs:enable

		if ( $group_id > 0 ) {
			$group = GroupAccount::find( $group_id );
			if ( $group ) {
				$this->title = $group->name;
				$this->intro = '';
			}
		}

		parent::render();
	}

	/**
	 * Renders the page content — list or detail depending on query string.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display parameters (view, filter, paging); no state change.
		$group_id = isset( $_GET['group_id'] ) ? absint( wp_unslash( $_GET['group_id'] ) ) : 0;
		// phpcs:enable

		$this->maybe_render_settings_notice();

		if ( $group_id > 0 ) {
			$this->render_detail( $group_id );
		} else {
			$this->render_list();
		}
	}

	/**
	 * Render the full group list.
	 *
	 * @return void
	 */
	/**
	 * Backfill form: give existing subscribers the group they never got.
	 *
	 * Groups are provisioned by events in one subscriber's lifecycle, so turning
	 * "Group accounts" on for a level people are already on leaves them without
	 * one until their next renewal. Preview first — the button that writes is
	 * only offered after a count has been shown.
	 *
	 * @return void
	 */
	private function render_backfill_form(): void {
		/** @var GroupBackfill $backfill */
		$backfill = $this->container->get( GroupBackfill::class );
		$eligible = $backfill->eligible_levels();
		if ( empty( $eligible ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only redisplay of the preview the admin just ran.
		$previewed   = isset( $_GET['backfill_level'] ) ? absint( wp_unslash( $_GET['backfill_level'] ) ) : 0;
		$active_only = ! isset( $_GET['backfill_active'] ) || '1' === sanitize_key( wp_unslash( $_GET['backfill_active'] ) );
		// phpcs:enable

		// The preview result is recomputed here and rendered into the form rather
		// than carried back as an admin notice. A notice is the wrong home for it:
		// it is transient, it is capped by what fits in a redirect URL, and this is
		// a figure someone reads twice before clicking the button that writes.
		$preview = $previewed > 0 ? $backfill->preview( $previewed, $active_only ) : null;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card">
			<?php wp_nonce_field( 'ppaccess_backfill_groups' ); ?>
			<input type="hidden" name="action" value="ppaccess_backfill_groups">
			<h2><?php esc_html_e( 'Backfill Groups', 'paywallproject' ); ?></h2>
			<p class="description" style="margin:0 0 14px">
				<?php esc_html_e( 'Groups are created when someone subscribes, renews, or switches plan. Enabling group accounts on a level people are already on leaves them without a group until their next renewal — this gives it to them now.', 'paywallproject' ); ?>
			</p>

			<div class="ppaccess-form-row">
				<label for="ppaccess_backfill_level"><?php esc_html_e( 'Level', 'paywallproject' ); ?></label>
				<div>
					<select id="ppaccess_backfill_level" name="level_id" required>
						<option value=""><?php esc_html_e( '— Select a level —', 'paywallproject' ); ?></option>
						<?php foreach ( $eligible as $level ) : ?>
							<option value="<?php echo esc_attr( (string) $level->id ); ?>" <?php selected( $previewed, (int) $level->id ); ?>>
								<?php
								printf(
									/* translators: 1: level name, 2: seat count. */
									esc_html__( '%1$s (%2$d seats)', 'paywallproject' ),
									esc_html( $level->name ),
									(int) $level->group_seats
								);
								?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Only levels with group accounts enabled are listed.', 'paywallproject' ); ?></p>
				</div>
			</div>

			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Who', 'paywallproject' ); ?></label>
				<div>
					<label>
						<input type="checkbox" name="active_only" value="1" <?php checked( $active_only ); ?>>
						<?php esc_html_e( 'Only subscribers whose subscription currently grants access', 'paywallproject' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'A group is only usable while its owner has access, since members inherit it. Including lapsed subscribers creates groups nobody can use, whose seats can still be filled.', 'paywallproject' ); ?></p>
				</div>
			</div>

			<?php if ( null !== $preview ) : ?>
				<div style="margin:4px 0 16px;padding:14px 16px;border:1px solid <?php echo esc_attr( $preview['count'] > 0 ? '#bbf7d0' : '#e5e7eb' ); ?>;border-left-width:4px;border-radius:6px;background:<?php echo esc_attr( $preview['count'] > 0 ? '#f0fdf4' : '#f9fafb' ); ?>">
					<?php if ( 0 === $preview['count'] ) : ?>
						<strong><?php esc_html_e( 'Nothing to backfill.', 'paywallproject' ); ?></strong>
						<p style="margin:6px 0 0" class="description"><?php esc_html_e( 'Every subscriber matching this selection already has a group, or is a member of someone else\'s.', 'paywallproject' ); ?></p>
					<?php else : ?>
						<strong>
							<?php
							printf(
								esc_html(
									/* translators: 1: subscriber count, 2: level name, 3: seat count. */
									_n(
										'%1$d subscriber on %2$s would get a group of %3$d seats.',
										'%1$d subscribers on %2$s would each get a group of %3$d seats.',
										$preview['count'],
										'paywallproject'
									)
								),
								(int) $preview['count'],
								esc_html( $preview['level_name'] ),
								(int) $preview['seats']
							);
							?>
						</strong>
						<p style="margin:6px 0 0" class="description"><?php esc_html_e( 'Nothing has been changed yet.', 'paywallproject' ); ?></p>
						<?php if ( ! empty( $preview['sample'] ) ) : ?>
							<p style="margin:8px 0 0;font-size:12px;color:#4b5563;word-break:break-word">
								<?php
								echo esc_html(
									count( $preview['sample'] ) < $preview['count']
										/* translators: %s: comma-separated sample of email addresses. */
										? sprintf( __( 'For example: %s, …', 'paywallproject' ), implode( ', ', $preview['sample'] ) )
										/* translators: %s: comma-separated list of email addresses. */
										: sprintf( __( 'They are: %s', 'paywallproject' ), implode( ', ', $preview['sample'] ) )
								);
								?>
							</p>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<p style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
				<button type="submit" class="ppaccess-button ppaccess-button--secondary"><?php esc_html_e( 'Preview', 'paywallproject' ); ?></button>
				<?php if ( null !== $preview && $preview['count'] > 0 ) : ?>
					<button type="submit" name="commit" value="1" class="ppaccess-button"><?php esc_html_e( 'Backfill groups', 'paywallproject' ); ?></button>
					<span class="description"><?php esc_html_e( 'Existing groups are left alone, so this is safe to run twice.', 'paywallproject' ); ?></span>
				<?php else : ?>
					<span class="description"><?php esc_html_e( 'Preview first — nothing is written until you have seen the count.', 'paywallproject' ); ?></span>
				<?php endif; ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Render the list of group accounts.
	 *
	 * @return void
	 */
	private function render_list(): void {
		$repository = new GroupRepository();
		$groups     = $repository->all();

		/** @var LevelRepository $levels */
		$levels     = $this->container->get( LevelRepository::class );
		$all_levels = $levels->all();
		?>
		<div class="ppaccess-card">
			<h2><?php esc_html_e( 'Setup checklist', 'paywallproject' ); ?></h2>
			<ol style="margin:0;padding-left:20px">
				<li><?php esc_html_e( 'Go to Levels → edit a level → enable "Group Accounts" and set a seat count. Save.', 'paywallproject' ); ?></li>
				<li><?php esc_html_e( 'When a subscriber purchases that level, a group is created automatically and they become the group owner.', 'paywallproject' ); ?></li>
				<li><?php esc_html_e( 'Group owners manage their members from the My Account page ([ppaccess_account] shortcode) — no separate page needed.', 'paywallproject' ); ?></li>
				<li><?php esc_html_e( 'To create a group manually for an existing subscriber, use the form below.', 'paywallproject' ); ?></li>
			</ol>
		</div>

		<?php $this->render_backfill_form(); ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card">
			<?php wp_nonce_field( 'ppaccess_create_group_manual' ); ?>
			<input type="hidden" name="action" value="ppaccess_create_group_manual">
			<h2><?php esc_html_e( 'Create Group Manually', 'paywallproject' ); ?></h2>

			<div class="ppaccess-form-row">
				<label for="ppaccess_group_owner_email"><?php esc_html_e( 'Owner email', 'paywallproject' ); ?></label>
				<div><input type="email" id="ppaccess_group_owner_email" name="owner_email" required class="regular-text" placeholder="subscriber@example.com"></div>
			</div>
			<div class="ppaccess-form-row">
				<label for="ppaccess_group_level"><?php esc_html_e( 'Level (optional)', 'paywallproject' ); ?></label>
				<div>
					<select id="ppaccess_group_level" name="level_id">
						<option value="0"><?php esc_html_e( '— None —', 'paywallproject' ); ?></option>
						<?php foreach ( $all_levels as $gl ) : ?>
							<option value="<?php echo esc_attr( (string) $gl->id ); ?>">
								<?php echo esc_html( $gl->name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="ppaccess_group_seats"><?php esc_html_e( 'Seats', 'paywallproject' ); ?></label>
				<div>
					<input type="number" id="ppaccess_group_seats" name="group_seats" value="5" min="1" class="small-text">
					<p class="description"><?php esc_html_e( 'Number of member seats for this group.', 'paywallproject' ); ?></p>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label for="ppaccess_group_name"><?php esc_html_e( 'Group name', 'paywallproject' ); ?></label>
				<div><input type="text" id="ppaccess_group_name" name="group_name" class="regular-text" placeholder="<?php esc_attr_e( 'Leave blank to use owner\'s name', 'paywallproject' ); ?>"></div>
			</div>

			<p><button type="submit" class="ppaccess-button"><?php esc_html_e( 'Create Group', 'paywallproject' ); ?></button></p>
		</form>

		<div class="ppaccess-card">
			<h2><?php esc_html_e( 'All Groups', 'paywallproject' ); ?></h2>

			<?php if ( empty( $groups ) ) : ?>
				<p><?php esc_html_e( 'No group accounts yet.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Group Name', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Owner', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Level', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Seats Used', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Total Seats', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'paywallproject' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $groups as $group ) : ?>
							<?php
							$owner      = get_user_by( 'id', $group->owner_id );
							$level      = $group->level_id ? $levels->find( $group->level_id ) : null;
							$detail_url = add_query_arg(
								array(
									'page'     => 'ppaccess-groups',
									'group_id' => $group->id,
								),
								admin_url( 'admin.php' )
							);
							?>
							<tr>
								<td><a href="<?php echo esc_url( $detail_url ); ?>"><?php echo esc_html( $group->name ); ?></a></td>
								<td>
									<?php if ( $owner ) : ?>
										<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . $owner->ID ) ); ?>"><?php echo esc_html( $owner->user_email ); ?></a>
									<?php else : ?>
										<?php esc_html_e( '(unknown)', 'paywallproject' ); ?>
									<?php endif; ?>
								</td>
								<td><?php echo $level ? esc_html( $level->name ) : esc_html( (string) $group->level_id ); ?></td>
								<td><?php echo esc_html( (string) $group->used_seats() ); ?></td>
								<td><?php echo esc_html( (string) $group->seats ); ?></td>
								<td><a href="<?php echo esc_url( $detail_url ); ?>"><?php esc_html_e( 'View', 'paywallproject' ); ?></a></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the group detail view.
	 *
	 * @param int $group_id Group post ID.
	 * @return void
	 */
	private function render_detail( int $group_id ): void {
		$group = GroupAccount::find( $group_id );
		if ( ! $group ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Group not found.', 'paywallproject' ) . '</p></div>';
			return;
		}

		/** @var LevelRepository $levels */
		$levels  = $this->container->get( LevelRepository::class );
		$level   = $group->level_id ? $levels->find( $group->level_id ) : null;
		$owner   = get_user_by( 'id', $group->owner_id );
		$members = $group->members();

		$list_url = admin_url( 'admin.php?page=ppaccess-groups' );
		?>
		<p><a href="<?php echo esc_url( $list_url ); ?>">&larr; <?php esc_html_e( 'All Group Accounts', 'paywallproject' ); ?></a></p>

		<div class="ppaccess-card">
			<h2><?php esc_html_e( 'Group details', 'paywallproject' ); ?></h2>

			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Owner', 'paywallproject' ); ?></label>
				<div>
					<?php if ( $owner ) : ?>
						<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . $owner->ID ) ); ?>"><?php echo esc_html( $owner->user_email ); ?></a>
					<?php else : ?>
						<?php esc_html_e( '(unknown)', 'paywallproject' ); ?>
					<?php endif; ?>
				</div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Level', 'paywallproject' ); ?></label>
				<div><?php echo $level ? esc_html( $level->name ) : esc_html( (string) $group->level_id ); ?></div>
			</div>
			<div class="ppaccess-form-row">
				<label><?php esc_html_e( 'Seats', 'paywallproject' ); ?></label>
				<div>
					<?php
					printf(
						/* translators: 1: used, 2: total */
						esc_html__( '%1$d of %2$d used', 'paywallproject' ),
						(int) $group->used_seats(),
						(int) $group->seats
					);
					?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:12px">
						<?php wp_nonce_field( 'ppaccess_update_group_seats' ); ?>
						<input type="hidden" name="action" value="ppaccess_update_group_seats">
						<input type="hidden" name="group_id" value="<?php echo esc_attr( (string) $group_id ); ?>">
						<input type="number" name="seats" value="<?php echo esc_attr( (string) $group->seats ); ?>" min="1" style="width:60px">
						<button type="submit" class="button button-small"><?php esc_html_e( 'Update seats', 'paywallproject' ); ?></button>
					</form>
				</div>
			</div>
		</div>

		<div class="ppaccess-card">
			<h2><?php esc_html_e( 'Members', 'paywallproject' ); ?></h2>

			<?php if ( empty( $members ) ) : ?>
				<p><?php esc_html_e( 'No members yet.', 'paywallproject' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Email', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Name', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Role', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Status', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Added', 'paywallproject' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'paywallproject' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $members as $member ) : ?>
							<?php
							$role     = (string) get_user_meta( $member->ID, GroupAccount::USER_META_ROLE, true );
							$status   = (string) get_user_meta( $member->ID, GroupAccount::USER_META_STATUS, true );
							$added    = (int) get_user_meta( $member->ID, GroupAccount::USER_META_ADDED, true );
							$is_owner = GroupAccount::ROLE_OWNER === $role;
							?>
							<tr>
								<td>
									<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . $member->ID ) ); ?>"><?php echo esc_html( $member->user_email ); ?></a>
								</td>
								<td><?php echo esc_html( trim( $member->first_name . ' ' . $member->last_name ) ); ?></td>
								<td><?php echo esc_html( $role ); ?></td>
								<td><?php echo esc_html( $status ); ?></td>
								<td><?php echo $added ? esc_html( wp_date( get_option( 'date_format' ), $added ) ) : '—'; ?></td>
								<td>
									<?php if ( ! $is_owner ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
											<?php wp_nonce_field( 'ppaccess_admin_remove_member' ); ?>
											<input type="hidden" name="action" value="ppaccess_admin_remove_group_member">
											<input type="hidden" name="group_id" value="<?php echo esc_attr( (string) $group_id ); ?>">
											<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $member->ID ); ?>">
											<button type="submit" class="button button-small button-link-delete" onclick="return confirm('<?php esc_attr_e( 'Remove this member?', 'paywallproject' ); ?>')"><?php esc_html_e( 'Remove', 'paywallproject' ); ?></button>
										</form>
										<?php if ( GroupAccount::MEMBER_STATUS_PENDING === $status ) : ?>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:4px">
												<?php wp_nonce_field( 'ppaccess_admin_resend_invite' ); ?>
												<input type="hidden" name="action" value="ppaccess_admin_resend_group_invite">
												<input type="hidden" name="group_id" value="<?php echo esc_attr( (string) $group_id ); ?>">
												<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $member->ID ); ?>">
												<button type="submit" class="button button-small"><?php esc_html_e( 'Resend invite', 'paywallproject' ); ?></button>
											</form>
										<?php endif; ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

		<?php if ( $group->has_open_seats() ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ppaccess-card">
				<?php wp_nonce_field( 'ppaccess_admin_add_group_member' ); ?>
				<input type="hidden" name="action" value="ppaccess_admin_add_group_member">
				<input type="hidden" name="group_id" value="<?php echo esc_attr( (string) $group_id ); ?>">
				<h2><?php esc_html_e( 'Add Member', 'paywallproject' ); ?></h2>

				<div class="ppaccess-form-row">
					<label for="ppaccess_add_first_name"><?php esc_html_e( 'First name', 'paywallproject' ); ?></label>
					<div><input type="text" id="ppaccess_add_first_name" name="first_name" class="regular-text" required></div>
				</div>
				<div class="ppaccess-form-row">
					<label for="ppaccess_add_last_name"><?php esc_html_e( 'Last name', 'paywallproject' ); ?></label>
					<div><input type="text" id="ppaccess_add_last_name" name="last_name" class="regular-text" required></div>
				</div>
				<div class="ppaccess-form-row">
					<label for="ppaccess_add_email"><?php esc_html_e( 'Email address', 'paywallproject' ); ?></label>
					<div><input type="email" id="ppaccess_add_email" name="email" class="regular-text" required></div>
				</div>
				<div class="ppaccess-form-row">
					<label><?php esc_html_e( 'Invitation email', 'paywallproject' ); ?></label>
					<div>
						<label>
							<input type="checkbox" name="send_invite" value="1" checked>
							<?php esc_html_e( 'Send invitation email', 'paywallproject' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Uncheck if the user already has an account — they will be added as active immediately with no email sent.', 'paywallproject' ); ?></p>
					</div>
				</div>

				<p><button type="submit" class="ppaccess-button"><?php esc_html_e( 'Add Member', 'paywallproject' ); ?></button></p>
			</form>
		<?php else : ?>
			<div class="ppaccess-card">
				<p style="margin:0"><?php esc_html_e( 'All seats are filled. Increase the seat count above to add more members.', 'paywallproject' ); ?></p>
			</div>
		<?php endif; ?>
		<?php
	}
}
