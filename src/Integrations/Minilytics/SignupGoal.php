<?php
/**
 * Records new reader accounts as a Minilytics goal.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess\Integrations\Minilytics;

use PaywallProjectAccess\Support\Logger;
use PaywallProjectAccess\Support\Settings;

/**
 * Sends a "signup" goal to the Minilytics goals API when a reader creates an
 * account, so sign-ups count against the article, campaign or referrer that
 * brought them in, as payments do.
 *
 * Only accounts a reader creates on the site count: there must be a visitor
 * cookie in the request. Accounts made in wp-admin, by an import or by a
 * webhook have none and are skipped. Like payments, the goal is sent from a
 * WP-Cron job so a slow analytics server never slows down a sign-up.
 */
final class SignupGoal {

	public const HOOK = 'ppaccess_minilytics_goal';

	public const GOAL = 'signup';

	/**
	 * Seconds to wait before each retry. Its length is the number of retries.
	 *
	 * @var int[]
	 */
	private const BACKOFF = array( 60, 300, 1800 );

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 * @param Logger   $logger   Plugin logger.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Logger $logger
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'ppaccess_subscriber_created', array( $this, 'on_created' ), 20, 2 );
		add_action( self::HOOK, array( $this, 'run' ), 10, 3 );
	}

	/**
	 * Queue the goal for an account created in this request.
	 *
	 * @param int                 $user_id New account.
	 * @param array<string,mixed> $context Where it was created, e.g. source => quick_register.
	 * @return void
	 */
	public function on_created( $user_id, $context = array() ): void {
		$user_id = (int) $user_id;
		$visitor = Tracker::visitor_from_request( $user_id );
		if ( $user_id <= 0 || '' === $visitor ) {
			return;
		}
		$source = is_array( $context ) ? (string) ( $context['source'] ?? '' ) : '';
		$args   = array( $visitor, $source, 0 );
		if ( false === wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::HOOK, $args );
		}
	}

	/**
	 * Send one queued goal.
	 *
	 * @param string $visitor Minilytics visitor ID.
	 * @param string $source  Where the account was created, or ''.
	 * @param int    $attempt Zero-based attempt number.
	 * @return void
	 */
	public function run( $visitor, $source = '', $attempt = 0 ): void {
		$visitor = (string) $visitor;
		$source  = (string) $source;
		$attempt = (int) $attempt;
		$base    = untrailingslashit( trim( (string) $this->settings->get( 'minilytics_url', '' ) ) );
		$api_key = trim( (string) $this->settings->get( 'minilytics_api_key', '' ) );
		if ( '' === $base || '' === $api_key || '' === $visitor ) {
			return;
		}

		$body = array(
			'visitor_id' => $visitor,
			'name'       => self::GOAL,
		);
		if ( '' !== $source ) {
			$body['props'] = array( 'source' => $source );
		}
		$response = wp_remote_post(
			$base . '/api/v1/goals',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return;
		}
		$message = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . $code . ' ' . wp_remote_retrieve_body( $response );
		// 404 means Minilytics never saw this visitor (the script was blocked);
		// like a bad key, waiting won't change it.
		$retry = 0 === $code || 429 === $code || $code >= 500;
		if ( $retry && isset( self::BACKOFF[ $attempt ] ) ) {
			wp_schedule_single_event( time() + self::BACKOFF[ $attempt ], self::HOOK, array( $visitor, $source, $attempt + 1 ) );
			return;
		}
		$this->logger->warning(
			'minilytics.goal_failed',
			array(
				'goal'     => self::GOAL,
				'attempts' => $attempt + 1,
				'message'  => $message,
			)
		);
	}
}
