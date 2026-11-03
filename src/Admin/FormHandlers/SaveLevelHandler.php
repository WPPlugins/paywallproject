<?php
/**
 * Save level form handler.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\Subscriptions\LevelService;
use PaywallProjectAccess\Support\ActorContext;
use PaywallProjectAccess\Support\Capabilities;
use PaywallProjectAccess\Support\OperationException;

/**
 * Save level handler.
 */
final class SaveLevelHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_save_level';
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
		check_admin_referer( 'ppaccess_save_level' );
		$post = wp_unslash( $_POST );

		/** @var LevelService $service */
		$service = $this->container->get( LevelService::class );
		try {
			$result = $service->save( $service->sanitize_form( $post ), ActorContext::admin( get_current_user_id(), 'save_level' ) );
		} catch ( OperationException $e ) {
			$this->redirect_with_notice( 'ppaccess-levels', $e->getMessage(), 'error' );
		}
		$saved_id = $result['level']->id;
		// Lets an integration store its own fields from the Levels form once the level exists.
		do_action( 'ppaccess_level_saved', $saved_id, $post );

		if ( $result['group_backfill_waiting'] > 0 ) {
			$this->redirect_with_notice(
				'ppaccess-groups',
				__( 'Level saved. Subscribers already on this level have no group yet — new signups get one automatically, but existing ones will not until they renew.', 'paywallproject' ),
				'success',
				array(
					'backfill_level'  => $saved_id,
					'backfill_active' => 1,
				)
			);
		}

		$this->redirect_with_notice(
			'ppaccess-levels',
			'' !== $result['stripe_note'] ? $result['stripe_note'] : __( 'Level saved.', 'paywallproject' ),
			'' !== $result['stripe_note'] ? 'warning' : 'success',
			array(
				'action' => 'edit',
				'id'     => $saved_id,
			)
		);
	}
}
