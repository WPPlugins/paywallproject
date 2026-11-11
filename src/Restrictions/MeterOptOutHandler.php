<?php
/**
 * Handles the "No thanks, continue reading" button on the paywall.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Restrictions;

use PaywallProjectAccess\Support\Request;
use WP_Post;

/**
 * Handles the "No thanks, continue reading" button on the paywall.
 *
 * The button is a plain form that posts back to the article. That works the
 * same for the inline card, the modal and the card rendered in PHP, and needs
 * no script. This handler checks the reader may still opt out, records the
 * opt-out and redirects to the article, which then opens because
 * RestrictionEngine::maybe_apply_meter_opt_out() finds the opt-out.
 *
 * @package PaywallProjectAccess
 */
final class MeterOptOutHandler {

	/**
	 * Constructor.
	 *
	 * @param RestrictionEngine $engine Restriction engine.
	 */
	public function __construct( private readonly RestrictionEngine $engine ) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_handle' ), 1 );
	}

	/**
	 * Record an opt-out sent from the paywall, then go back to the article.
	 *
	 * @return void
	 */
	public function maybe_handle(): void {
		$post_id = $this->posted_post_id();
		if ( $post_id <= 0 ) {
			return;
		}
		$this->handle( $post_id );
		exit;
	}

	/**
	 * Record the opt-out when it is allowed and redirect to the article.
	 *
	 * Split from maybe_handle() so tests can run it without exiting.
	 *
	 * @param int $post_id Post the reader opted out on.
	 * @return void
	 */
	public function handle( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			wp_safe_redirect( home_url( '/' ) );
			return;
		}
		$back = (string) get_permalink( $post );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This line reads the nonce so it can be verified.
		$nonce = isset( $_POST[ MeterOptOut::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ MeterOptOut::NONCE_FIELD ] ) ) : '';
		$user  = get_current_user_id();
		if ( $user <= 0 || ! wp_verify_nonce( $nonce, MeterOptOut::nonce_action( $post_id ) ) ) {
			wp_safe_redirect( $back );
			return;
		}

		// Decide again rather than trusting the form: the reader may have
		// subscribed, the level may have turned opt-outs off, or the meter may
		// have reset since the paywall was drawn. Reading the decision spends
		// nothing.
		$decision = $this->engine->decide_with_views( $post, array() );
		$level    = $this->engine->meter_opt_out_level( $post, $decision );
		if ( $level ) {
			$this->engine->meter_opt_out()->record( $user, $post_id, $level );
		}
		wp_safe_redirect( $back );
	}

	/**
	 * Post id from an opt-out form submission, or 0 when this request is not one.
	 *
	 * @return int
	 */
	private function posted_post_id(): int {
		if ( 'POST' !== strtoupper( Request::server( 'REQUEST_METHOD' ) ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verifies the nonce before acting.
		return isset( $_POST[ MeterOptOut::FIELD ] ) ? absint( wp_unslash( $_POST[ MeterOptOut::FIELD ] ) ) : 0;
	}
}
