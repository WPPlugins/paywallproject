<?php
/**
 * Adjust a single subscriber's gift-article allowance.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Admin\FormHandlers;

use PaywallProjectAccess\ArticleGifts\ArticleGiftService;
use PaywallProjectAccess\Support\Capabilities;

/**
 * Grants extra gift articles to a subscriber, or restarts their monthly count.
 *
 * Support ends up needing both: "they used their gifts on the wrong article"
 * (reset) and "give this reader a few more for a one-off reason" (grant).
 */
final class AdjustArticleGiftsHandler extends FormHandler {

	/**
	 * Returns the action name for this handler.
	 *
	 * @return string
	 */
	public function action(): string {
		return 'ppaccess_adjust_article_gifts';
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
		check_admin_referer( 'ppaccess_adjust_article_gifts' );
		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );

		$mode  = sanitize_key( (string) wp_unslash( $_POST['gift_adjust_mode'] ?? '' ) );
		$extra = absint( wp_unslash( $_POST['gift_extra'] ?? 0 ) );

		if ( ! get_user_by( 'id', $user_id ) ) {
			$this->redirect_with_notice( 'ppaccess-subscribers', __( 'Subscriber not found.', 'paywallproject' ), 'error' );
		}

		/** @var ArticleGiftService $gifts */
		$gifts = $this->container->get( ArticleGiftService::class );

		if ( 'reset' === $mode ) {
			$gifts->reset_usage( $user_id );
			$this->redirect_with_notice(
				'ppaccess-subscriber-detail',
				__( 'Gift usage reset. Links already sent still work.', 'paywallproject' ),
				'success',
				array( 'user' => $user_id )
			);
		}

		if ( 'clear_bonus' === $mode ) {
			$gifts->grant_extra( $user_id, 0 );
			$this->redirect_with_notice(
				'ppaccess-subscriber-detail',
				__( 'Extra gifts removed.', 'paywallproject' ),
				'success',
				array( 'user' => $user_id )
			);
		}

		if ( $extra < 1 ) {
			$this->redirect_with_notice(
				'ppaccess-subscriber-detail',
				__( 'Enter how many extra gifts to grant.', 'paywallproject' ),
				'error',
				array( 'user' => $user_id )
			);
		}

		$gifts->grant_extra( $user_id, $extra );
		$this->redirect_with_notice(
			'ppaccess-subscriber-detail',
			sprintf(
				/* translators: %d: number of extra gift articles granted. */
				_n( 'Granted %d extra gift for this month.', 'Granted %d extra gifts for this month.', $extra, 'paywallproject' ),
				$extra
			),
			'success',
			array( 'user' => $user_id )
		);
	}
}
