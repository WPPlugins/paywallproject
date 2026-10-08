<?php
/**
 * Backfill group accounts for subscribers already on a group-enabled level.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Groups\GroupBackfill;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Backfill group accounts handler.
 *
 * Two modes on one form. "Preview" reports what would happen and writes
 * nothing; "Backfill" does it. Both run the same query and the same
 * per-subscriber decision, so the number an admin approves is the number they
 * get — the preview cannot flatter the commit.
 */
final class BackfillGroupsHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_backfill_groups';
	}

	/**
	 * Handles the form submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'paywallproject' ), 403 );
		}
		check_admin_referer( 'ppaccess_backfill_groups' );

		$level_id    = isset( $_POST['level_id'] ) ? absint( wp_unslash( $_POST['level_id'] ) ) : 0;
		$active_only = ! empty( $_POST['active_only'] );
		$commit      = ! empty( $_POST['commit'] );

		if ( $level_id < 1 ) {
			$this->redirect_with_notice( 'ppaccess-groups', __( 'Choose a level to backfill.', 'paywallproject' ), 'error' );
		}

		/** @var GroupBackfill $backfill */
		$backfill = $this->container->get( GroupBackfill::class );

		// Preview writes nothing and carries no message: the page recomputes the
		// figures from these two args and renders them into the form itself. A
		// notice would be transient and capped by what fits in a redirect URL,
		// and this is a number someone reads twice before committing to it.
		if ( ! $commit ) {
			$this->redirect_to_page(
				'ppaccess-groups',
				array(
					'backfill_level'  => $level_id,
					'backfill_active' => $active_only ? 1 : 0,
				)
			);
		}

		$result = $backfill->run( $level_id, $active_only );

		if ( $result['failed'] > 0 ) {
			$this->redirect_with_notice(
				'ppaccess-groups',
				sprintf(
					/* translators: 1: number of groups created, 2: number that could not be created. */
					__( 'Created %1$d group(s). %2$d could not be created — check the group list for gaps.', 'paywallproject' ),
					$result['created'],
					$result['failed']
				),
				'error'
			);
		}

		$this->redirect_with_notice(
			'ppaccess-groups',
			sprintf(
				/* translators: %d: number of groups created. */
				_n( 'Created %d group.', 'Created %d groups.', $result['created'], 'paywallproject' ),
				$result['created']
			),
			'success'
		);
	}
}
